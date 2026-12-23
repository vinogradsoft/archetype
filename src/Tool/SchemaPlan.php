<?php
declare(strict_types=1);

namespace Archetype\Tool;

use Archetype\Schema\SchemaCompatibilityChecker;
use Archetype\Schema\SchemaOperation;
use Archetype\Schema\SchemaSqlGenerator;
use Archetype\Util\LocalPath;

/**
 * @internal A generated or validated v2 plan. Only a plan's chain identity includes prev.
 * @phpstan-import-type SqlDiff from SchemaSqlGenerator
 * @phpstan-import-type Direction from SchemaSqlGenerator
 * @phpstan-import-type Assessment from SchemaOperation
 * @phpstan-import-type Step from SchemaManualSteps
 * @phpstan-import-type Compatibility from SchemaCompatibilityChecker
 * @phpstan-import-type RollbackPolicy from SchemaSqlGenerator
 * @phpstan-type DirectionContent array{
 *     statements:list<string>,operations:list<string>,affectedTables:list<string>,compatibility:Compatibility,manual:list<array<string,mixed>>
 * }
 * @phpstan-type Content array{
 *     driver:string,schema:string,up:DirectionContent,down:DirectionContent,rollbackPolicy:RollbackPolicy
 * }
 */
final readonly class SchemaPlan
{
    private const int VERSION = 2;

    /**
     * @param array<string,mixed> $document
     * @param Content $content
     * @param array{up:list<Step>,down:list<Step>} $steps
     */
    private function __construct(
        public array $document,
        public string $id,
        public string $checksum,
        public ?string $prev,
        private array $content,
        private array $steps,
    ) {
    }

    /** @param SqlDiff $sql */
    public static function generate(array $sql, SchemaOptions $options): self
    {
        $prev = self::previous($options->prev);
        $content = self::fromDiff($sql);
        $checksum = self::checksum($content, $prev);
        $id = self::id($checksum);
        $steps = [
            'up' => SchemaManualSteps::build('up', $sql['up']['manual']),
            'down' => SchemaManualSteps::build('down', $sql['down']['manual']),
        ];
        $document = [
            'version' => self::VERSION,
            'kind' => 'schema-migration-plan',
            'migration' => [
                'id' => $id,
                'title' => null,
                'prev' => $prev,
                'checksum' => $checksum,
                'driver' => $sql['driver'],
                'schema' => $sql['schema'],
                'source' => [
                    'from' => $options->from,
                    'to' => $options->to,
                    'fromMapping' => $options->fromMapping,
                    'toMapping' => $options->toMapping,
                ],
                'up' => $sql['up'] + ['manualSteps' => $steps['up']],
                'down' => $sql['down'] + ['manualSteps' => $steps['down']],
                'rollbackPolicy' => $sql['rollbackPolicy'],
                'generatedAt' => gmdate(DATE_ATOM),
                'metadata' => ['tool' => 'archetype', 'command' => 'schema plan'],
            ],
        ];
        return new self($document, $id, $checksum, $prev, $content, $steps);
    }

    public static function load(string $path): self
    {
        $json = SchemaFiles::readJson($path, 'plan');
        $plan = json_decode($json, true);
        if (!is_array($plan)) {
            throw new ToolException('Invalid plan JSON: ' . $path, ToolException::EXIT_INVALID_INPUT);
        }
        if (($plan['version'] ?? null) !== self::VERSION) {
            throw new ToolException(
                'Invalid plan version: expected ' . self::VERSION . '. Regenerate the plan chain and review up and down separately.',
                ToolException::EXIT_INVALID_INPUT
            );
        }
        if (($plan['kind'] ?? null) !== 'schema-migration-plan') {
            throw new ToolException('Invalid plan kind: expected schema-migration-plan');
        }
        $migration = $plan['migration'] ?? null;
        if (!is_array($migration)) {
            throw new ToolException('Invalid plan: missing migration section');
        }
        $checksum = $migration['checksum'] ?? null;
        $id = $migration['id'] ?? null;
        if (!is_string($checksum) || preg_match('/^[a-f0-9]{40}$/D', $checksum) !== 1) {
            throw new ToolException('Invalid plan checksum: expected sha1');
        }
        if (!is_string($id) || preg_match('/^m_[a-f0-9]{12}$/D', $id) !== 1) {
            throw new ToolException('Invalid plan id format: expected m_<12 hex>');
        }
        $prev = self::previous($migration['prev'] ?? null);
        $driver = $migration['driver'] ?? null;
        $schema = $migration['schema'] ?? null;
        if (!in_array($driver, ['pgsql', 'mysql'], true)) {
            throw new ToolException('Invalid plan: migration.driver must be pgsql or mysql');
        }
        if (!is_string($schema)) {
            throw new ToolException('Invalid plan: migration.schema must be a string');
        }
        [$up, $upSteps] = self::readDirection($migration['up'] ?? null, 'up', $driver);
        [$down, $downSteps] = self::readDirection($migration['down'] ?? null, 'down', $driver);
        $rollback = SchemaSqlGenerator::rollbackPolicy($up, $down);
        $saved = $migration['rollbackPolicy'] ?? null;
        if (($saved['mode'] ?? null) !== $rollback['mode']) {
            throw new ToolException('Invalid rollbackPolicy.mode: expected ' . $rollback['mode']);
        }
        if (self::canonical($saved) !== self::canonical($rollback)) {
            throw new ToolException('Invalid rollbackPolicy: does not match migration directions');
        }
        $content = self::content($driver, $schema, $up, $down, $rollback);
        $expectedChecksum = self::checksum($content, $prev);
        if ($expectedChecksum !== $checksum) {
            throw new ToolException("Plan checksum mismatch: expected {$expectedChecksum}, got {$checksum}");
        }
        $expectedId = self::id($checksum);
        if ($expectedId !== $id) {
            throw new ToolException("Plan id mismatch: expected {$expectedId}, got {$id}");
        }
        return new self($plan, $id, $checksum, $prev, $content, ['up' => $upSteps, 'down' => $downSteps]);
    }

    public function verify(string $path): self
    {
        if (!LocalPath::isLocal($path) || !is_file($path)) {
            throw new ToolException('Plan file not found for verify: ' . $path);
        }
        $existing = self::load($path);
        if ($existing->id !== $this->id || $existing->checksum !== $this->checksum) {
            throw new ToolException(sprintf(
                'Plan mismatch for %s: expected id=%s checksum=%s, got id=%s checksum=%s',
                $path, $this->id, $this->checksum, $existing->id, $existing->checksum
            ));
        }
        return $existing;
    }

    /**
     * @param SqlDiff $sql
     * @param 'up'|'down' $direction
     * @return list<string>
     */
    public function pendingSteps(array $sql, string $direction): array
    {
        foreach (['driver', 'schema'] as $field) {
            if ($this->content[$field] !== $sql[$field]) {
                throw new ToolException(
                    "Manual approval plan {$field} mismatch; regenerate plan for current target",
                    ToolException::EXIT_APPROVAL_BLOCK
                );
            }
        }
        if ($this->content !== self::fromDiff($sql)) {
            throw new ToolException(
                'Manual approval plan does not match current schema diff; regenerate plan and approve again',
                ToolException::EXIT_APPROVAL_BLOCK
            );
        }
        return SchemaManualSteps::pending($this->steps[$direction]);
    }

    private static function previous(mixed $prev): ?string
    {
        if ($prev === null) {
            return null;
        }
        if (!is_string($prev)) {
            throw new ToolException('Invalid plan prev: expected string|null');
        }
        if (preg_match('/^m_[a-f0-9]{12}$/D', $prev) !== 1) {
            throw new ToolException('Invalid plan prev format: expected m_<12 hex>');
        }
        return $prev;
    }

    private static function id(string $checksum): string
    {
        return 'm_' . substr($checksum, 0, 12);
    }

    /**
     * @param SqlDiff $sql
     * @return Content
     */
    private static function fromDiff(array $sql): array
    {
        return self::content($sql['driver'], $sql['schema'], $sql['up'], $sql['down'], $sql['rollbackPolicy']);
    }

    /**
     * Only derived assessments and the editable checklist are outside the checksum.
     * @param Direction $up
     * @param Direction $down
     * @param RollbackPolicy $rollback
     * @return Content
     */
    private static function content(string $driver, string $schema, array $up, array $down, array $rollback): array
    {
        return [
            'driver' => $driver,
            'schema' => $schema,
            'up' => self::directionContent($up),
            'down' => self::directionContent($down),
            'rollbackPolicy' => $rollback,
        ];
    }

    /**
     * @param Direction $direction
     * @return DirectionContent
     */
    private static function directionContent(array $direction): array
    {
        return [
            'statements' => $direction['statements'],
            'operations' => array_column($direction['risk']['steps'], 'operation'),
            'affectedTables' => $direction['affectedTables'],
            'compatibility' => self::canonical($direction['compatibility']),
            'manual' => self::canonical($direction['manual']),
        ];
    }

    /** @param Content $content */
    private static function checksum(array $content, ?string $prev): string
    {
        $payload = ['version' => self::VERSION, 'prev' => $prev] + $content;
        $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($json === false) {
            throw new ToolException('Failed to build migration plan checksum');
        }
        return sha1($json);
    }

    private static function canonical(mixed $value): mixed
    {
        if (is_array($value)) {
            if (!array_is_list($value)) {
                ksort($value, SORT_STRING);
            }
            foreach ($value as $key => $item) {
                $value[$key] = self::canonical($item);
            }
        }
        return $value;
    }

    /** @return list<string> */
    private static function strings(mixed $values, string $path): array
    {
        if (!is_array($values) || !array_is_list($values)) {
            throw new ToolException("Invalid plan: {$path} must be list");
        }
        foreach ($values as $value) {
            if (!is_string($value)) {
                throw new ToolException("Invalid plan: {$path} must contain only strings");
            }
        }
        return $values;
    }

    /**
     * @param 'up'|'down' $direction
     * @return array{Direction,list<Step>}
     */
    private static function readDirection(mixed $data, string $direction, string $driver): array
    {
        $path = "migration.{$direction}";
        if (!is_array($data)) {
            throw new ToolException("Invalid plan: missing {$path}");
        }
        $statements = self::strings($data['statements'] ?? null, "{$path}.statements");
        $affected = self::strings($data['affectedTables'] ?? null, "{$path}.affectedTables");
        $manual = self::manual($data['manual'] ?? null, "{$path}.manual");
        $steps = $data['manualSteps'] ?? null;
        SchemaManualSteps::validate($direction, $steps, $manual);
        return [[
            ...self::readAssessment($data, $direction, $driver, $statements),
            'affectedTables' => $affected,
            'compatibility' => self::compatibility($data['compatibility'] ?? null, "{$path}.compatibility"),
            'manual' => $manual,
        ], $steps];
    }

    /** @return Compatibility */
    private static function compatibility(mixed $data, string $path): array
    {
        foreach (['breaking' => 'breaking', 'warnings' => 'warning'] as $key => $level) {
            $entries = $data[$key] ?? null;
            if (!is_array($entries) || !array_is_list($entries)) {
                throw new ToolException("Invalid plan: {$path}.{$key} must be a list");
            }
            foreach ($entries as $entry) {
                if (!is_array($entry) || ($entry['level'] ?? null) !== $level || !is_string($entry['rule'] ?? null)
                    || !is_string($entry['message'] ?? null) || !is_array($entry['detail'] ?? null)) {
                    throw new ToolException("Invalid plan: invalid entry in {$path}.{$key}");
                }
            }
        }
        return ['breaking' => $data['breaking'], 'warnings' => $data['warnings']];
    }

    /** @return list<array<string,mixed>> */
    private static function manual(mixed $zones, string $path): array
    {
        if (!is_array($zones) || !array_is_list($zones)) {
            throw new ToolException("Invalid plan: {$path} must be array of manual zones");
        }
        foreach ($zones as $zone) {
            if (!is_array($zone) || !is_string($zone['type'] ?? null) || $zone['type'] === '') {
                throw new ToolException("Invalid plan: {$path} entries must have a type");
            }
            foreach (['table', 'column', 'message'] as $field) {
                if (array_key_exists($field, $zone) && !is_string($zone[$field])) {
                    throw new ToolException("Invalid plan: {$path}[].{$field} must be a string");
                }
            }
            foreach (['added', 'dropped'] as $field) {
                if (array_key_exists($field, $zone)) {
                    self::strings($zone[$field], "{$path}[].{$field}");
                }
            }
        }
        return $zones;
    }

    /**
     * @param array<string,mixed> $data
     * @param list<string> $statements
     * @return Assessment
     */
    private static function readAssessment(array $data, string $direction, string $driver, array $statements): array
    {
        $risk = $data['risk'] ?? null;
        if (!is_array($risk) || !is_array($risk['summary'] ?? null)) {
            throw new ToolException("Invalid risk payload for {$direction}: expected object with summary");
        }
        $steps = $risk['steps'] ?? null;
        if (!is_array($steps) || !array_is_list($steps) || count($steps) !== count($statements)) {
            throw new ToolException("Invalid risk payload for {$direction}: expected one step per statement");
        }
        $operations = [];
        foreach ($statements as $i => $statement) {
            $name = $steps[$i]['operation'] ?? null;
            $operation = is_string($name) ? SchemaOperation::tryFrom($name) : null;
            if ($operation === null) {
                throw new ToolException("Invalid risk payload for {$direction}: unknown operation at step " . ($i + 1));
            }
            $operations[] = [$operation, $statement];
        }
        $expected = SchemaOperation::assess($driver, $operations);
        foreach ($expected['risk']['summary'] as $level => $_) {
            if (!is_int($risk['summary'][$level] ?? null) || $risk['summary'][$level] < 0) {
                throw new ToolException("Invalid risk payload for {$direction}: summary values must be >= 0");
            }
        }
        if ($risk !== $expected['risk'] && self::canonical($risk) !== self::canonical($expected['risk'])) {
            throw new ToolException("Invalid risk payload for {$direction}: assessment does not match migration statements");
        }
        foreach (['idempotent', 'idempotencyWarnings'] as $field) {
            if (($data[$field] ?? null) !== $expected[$field]) {
                throw new ToolException("Invalid plan: migration.{$direction}.{$field} does not match migration statements");
            }
        }
        return $expected;
    }
}
