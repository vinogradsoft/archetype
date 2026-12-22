<?php
declare(strict_types=1);

namespace Archetype\Tool;

use Archetype\Schema\SchemaSqlGenerator;
use Archetype\Util\LocalPath;

/**
 * @internal A generated or validated v1 plan. Only a plan's chain identity includes prev.
 * @phpstan-import-type SqlDiff from SchemaSqlGenerator
 * @phpstan-import-type Step from SchemaManualSteps
 * @phpstan-type Content array{
 *     driver:string,schema:string,up:list<string>,down:list<string>,
 *     manual:list<array<string,mixed>>,rollbackPolicy:array{mode:string,reasons:list<string>}
 * }
 */
final readonly class SchemaPlan
{
    /**
     * @param array<string,mixed> $document
     * @param Content $content
     * @param list<Step> $steps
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
        $steps = SchemaManualSteps::build($sql['manual']);
        $document = [
            'version' => 1,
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
                'statements' => ['up' => $sql['statements'], 'down' => $sql['rollback']],
                'manual' => $sql['manual'],
                'manualSteps' => $steps,
                'rollbackPolicy' => $sql['rollbackPolicy'],
                'risk' => $sql['risk'],
                'idempotent' => $sql['idempotent'],
                'idempotencyWarnings' => $sql['idempotencyWarnings'],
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
        if (($plan['version'] ?? null) !== 1) {
            throw new ToolException('Invalid plan version: expected 1');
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
        $statements = $migration['statements'] ?? null;
        if (!is_array($statements)) {
            throw new ToolException('Invalid plan: missing migration.statements');
        }
        $prev = self::previous($migration['prev'] ?? null);
        $up = self::strings($statements['up'] ?? null, 'migration.statements.up');
        $down = self::strings($statements['down'] ?? null, 'migration.statements.down');
        $manual = self::manual($migration['manual'] ?? null);
        $steps = $migration['manualSteps'] ?? null;
        SchemaManualSteps::validate($steps, $manual);
        $rollback = self::rollbackPolicy($migration['rollbackPolicy'] ?? null);
        $driver = $migration['driver'] ?? null;
        $schema = $migration['schema'] ?? null;
        if (!in_array($driver, ['pgsql', 'mysql'], true)) {
            throw new ToolException('Invalid plan: migration.driver must be pgsql or mysql');
        }
        if (!is_string($schema)) {
            throw new ToolException('Invalid plan: migration.schema must be a string');
        }
        $content = self::content($driver, $schema, $up, $down, $manual, $rollback);
        $expectedChecksum = self::checksum($content, $prev);
        if ($expectedChecksum !== $checksum) {
            throw new ToolException("Plan checksum mismatch: expected {$expectedChecksum}, got {$checksum}");
        }
        $expectedId = self::id($checksum);
        if ($expectedId !== $id) {
            throw new ToolException("Plan id mismatch: expected {$expectedId}, got {$id}");
        }
        self::checkAssessment($migration, $up, $down);
        return new self($plan, $id, $checksum, $prev, $content, $steps);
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

    /** @param SqlDiff $sql */
    public function verifyApproval(array $sql): int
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
        SchemaManualSteps::assertApproved($this->steps);
        return count($this->steps);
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
        return self::content(
            $sql['driver'], $sql['schema'], $sql['statements'], $sql['rollback'], $sql['manual'], $sql['rollbackPolicy']
        );
    }

    /**
     * @param list<string> $up
     * @param list<string> $down
     * @param list<array<string,mixed>> $manual
     * @param array{mode:string,reasons:list<string>} $rollback
     * @return Content
     */
    private static function content(string $driver, string $schema, array $up, array $down, array $manual, array $rollback): array
    {
        return [
            'driver' => $driver,
            'schema' => $schema,
            'up' => $up,
            'down' => $down,
            'manual' => self::canonical($manual),
            'rollbackPolicy' => self::canonical($rollback),
        ];
    }

    /** @param Content $content */
    private static function checksum(array $content, ?string $prev): string
    {
        // The order of these JSON keys is part of the v1 file format.
        $payload = ['driver' => $content['driver'], 'schema' => $content['schema'], 'prev' => $prev] + $content;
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

    /** @return list<array<string,mixed>> */
    private static function manual(mixed $zones): array
    {
        if (!is_array($zones) || !array_is_list($zones)) {
            throw new ToolException('Invalid plan: migration.manual must be array of manual zones');
        }
        foreach ($zones as $zone) {
            if (!is_array($zone) || !is_string($zone['type'] ?? null) || $zone['type'] === '') {
                throw new ToolException('Invalid plan: migration.manual entries must have a type');
            }
            foreach (['table', 'column', 'message'] as $field) {
                if (array_key_exists($field, $zone) && !is_string($zone[$field])) {
                    throw new ToolException("Invalid plan: migration.manual[].{$field} must be a string");
                }
            }
            foreach (['added', 'dropped'] as $field) {
                if (array_key_exists($field, $zone)) {
                    self::strings($zone[$field], "migration.manual[].{$field}");
                }
            }
        }
        return $zones;
    }

    /** @return array{mode:string,reasons:list<string>} */
    private static function rollbackPolicy(mixed $value): array
    {
        if (!is_array($value)) {
            throw new ToolException('Invalid rollbackPolicy: expected object');
        }
        $mode = is_string($value['mode'] ?? null) ? strtolower($value['mode']) : '';
        if (!in_array($mode, ['auto', 'manual-only'], true)) {
            throw new ToolException('Invalid rollbackPolicy.mode: expected auto|manual-only');
        }
        $raw = $value['reasons'] ?? [];
        if (!is_array($raw) || !array_is_list($raw)) {
            throw new ToolException('Invalid rollbackPolicy.reasons: expected list');
        }
        $reasons = [];
        foreach ($raw as $reason) {
            if (!is_string($reason)) {
                throw new ToolException('Invalid rollbackPolicy.reasons: expected list of strings');
            }
            $reason = trim($reason);
            if ($reason !== '') {
                $reasons[] = $reason;
            }
        }
        if ($mode === 'auto' && $reasons !== []) {
            throw new ToolException('Invalid rollbackPolicy: auto mode must not contain reasons');
        }
        if ($mode === 'manual-only' && $reasons === []) {
            throw new ToolException('Invalid rollbackPolicy: manual-only mode requires reasons');
        }
        return ['mode' => $mode, 'reasons' => array_values(array_unique($reasons))];
    }

    /**
     * The assessment is derived from SQL and is deliberately outside the v1 checksum.
     * @param array<string,mixed> $migration
     * @param list<string> $up
     * @param list<string> $down
     */
    private static function checkAssessment(array $migration, array $up, array $down): void
    {
        $expected = (new SchemaSqlGenerator())->assessStatements($up, $down);
        $risk = $migration['risk'] ?? null;
        if (!is_array($risk)) {
            throw new ToolException('Invalid risk payload: expected object');
        }
        foreach ($expected['risk'] as $direction => $assessment) {
            $actual = $risk[$direction] ?? null;
            if (!is_array($actual)) {
                throw new ToolException("Invalid risk payload for {$direction}: expected object");
            }
            $summary = $actual['summary'] ?? null;
            if (!is_array($summary)) {
                throw new ToolException("Invalid risk payload for {$direction}: summary must be object");
            }
            foreach ($assessment['summary'] as $level => $_) {
                if (!is_int($summary[$level] ?? null) || $summary[$level] < 0) {
                    throw new ToolException("Invalid risk payload for {$direction}: summary values must be >= 0");
                }
            }
            if ($actual !== $assessment && self::canonical($actual) !== self::canonical($assessment)) {
                throw new ToolException("Invalid risk payload for {$direction}: assessment does not match migration statements");
            }
        }
        foreach (['idempotent', 'idempotencyWarnings'] as $field) {
            if (($migration[$field] ?? null) !== $expected[$field]) {
                throw new ToolException("Invalid plan: migration.{$field} does not match migration statements");
            }
        }
    }
}
