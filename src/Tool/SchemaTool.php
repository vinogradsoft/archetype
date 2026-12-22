<?php
declare(strict_types=1);

namespace Archetype\Tool;

use Archetype\Schema\SchemaCompatibilityChecker;
use Archetype\Schema\SchemaDiffer;
use Archetype\Schema\SchemaSqlGenerator;
use Archetype\Schema\TableChanges;

/** @phpstan-import-type SqlDiff from SchemaSqlGenerator */
final class SchemaTool
{
    public function __construct(private readonly string $repoRoot = '')
    {
    }

    public function execute(SchemaOptions $options): SchemaResult
    {
        if (!in_array($options->action, ['export', 'diff', 'apply', 'plan', 'status'], true)) {
            throw new ToolException('Unknown command: ' . $options->action);
        }

        $hasMapping = $options->fromMapping !== [] || $options->toMapping !== [];
        if ($hasMapping && !in_array($options->action, ['diff', 'plan'], true)) {
            throw new ToolException('Mapping input is supported only for diff and plan. For apply, use snapshot or db inputs (--from/--to).');
        }
        $driver = DatabaseConnector::driverFromOption($options->db);

        if ($options->action === 'status') {
            return $this->status($options, $driver);
        }
        if ($options->action === 'export') {
            return $this->export($options, $driver);
        }
        if ($options->action === 'plan' && $options->verifyChain !== null) {
            return $this->verifyChain($options, $options->verifyChain, $hasMapping);
        }
        if ($options->action === 'diff' && !$options->sql) {
            return $this->structuralDiff($options, $driver);
        }
        if ($options->action === 'apply') {
            $preflight = $this->preflight($options, $driver);
            return (new SchemaApply($this->repoRoot))->run($preflight);
        }

        [$sql] = $this->generate($options, $driver);
        SchemaPreflight::assertSql($options, $sql);
        if ($options->action === 'plan') {
            return $this->plan($options, $sql);
        }
        return new SchemaResult(
            action: 'diff',
            sqlDiff: $sql,
            json: $options->json,
            pretty: $options->pretty,
            showRollback: $options->showRollback
        );
    }

    private function status(SchemaOptions $options, ?string $driver): SchemaResult
    {
        [$client, $driver] = (new DatabaseConnector())->connect($driver);
        try {
            $payload = SchemaMigrationHistory::inspect($client, $driver, $options->schema)->status($options->statusLimit);
        } catch (\RuntimeException $failure) {
            throw ToolException::database($failure);
        }

        return new SchemaResult(
            action: 'status',
            json: $options->json,
            pretty: $options->pretty,
            status: $payload
        );
    }

    private function export(SchemaOptions $options, ?string $driver): SchemaResult
    {
        $out = $options->out;
        if ($out === null || $out === '') {
            throw new ToolException('Missing --out for export');
        }
        SchemaFiles::checkOutput($out);
        $snapshot = (new SchemaSnapshots())->database($driver, $options->schema);
        SchemaFiles::writeJson($out, $snapshot, $options->pretty, 'schema snapshot');

        return new SchemaResult(
            action: 'export',
            outPath: $out,
            json: $options->json,
            pretty: $options->pretty
        );
    }

    private function verifyChain(SchemaOptions $options, string $source, bool $hasMapping): SchemaResult
    {
        if ($hasMapping) {
            throw new ToolException('Cannot combine --verify-chain with mapping input');
        }
        if ($options->verify) {
            throw new ToolException('Cannot combine --verify-chain with --verify');
        }
        $info = SchemaPlanChain::verify($source);
        return new SchemaResult(
            action: 'plan',
            json: $options->json,
            pretty: $options->pretty,
            planInfo: $info
        );
    }

    private function structuralDiff(SchemaOptions $options, ?string $driver): SchemaResult
    {
        [$from, $to] = (new SchemaSnapshots())->load($options, $driver);
        try {
            $diff = (new SchemaDiffer())->diff($from, $to, $driver);
        } catch (\InvalidArgumentException | \RuntimeException $error) {
            throw new ToolException($error->getMessage(), ToolException::EXIT_INVALID_INPUT, $error);
        }
        $compatibility = (new SchemaCompatibilityChecker())->analyze($diff['details']);
        $error = SchemaPreflight::compatibilityError($options, $compatibility);
        if ($error !== null) {
            throw $error;
        }
        return new SchemaResult(
            action: 'diff',
            diff: $diff,
            compatibility: $compatibility,
            json: $options->json,
            pretty: $options->pretty
        );
    }

    /** @return array{SqlDiff, array<string, TableChanges>} */
    private function generate(SchemaOptions $options, ?string $driver): array
    {
        [$from, $to] = (new SchemaSnapshots())->load($options, $driver);
        try {
            return (new SchemaSqlGenerator())->generateWithChanges($from, $to, $driver, $options->schema);
        } catch (\InvalidArgumentException | \RuntimeException $error) {
            throw new ToolException($error->getMessage(), ToolException::EXIT_INVALID_INPUT, $error);
        }
    }

    private function preflight(SchemaOptions $options, ?string $driver): SchemaPreflight
    {
        [$sql, $tables] = $this->generate($options, $driver);
        $diff = (new SchemaDiffer())->describe($tables);
        return new SchemaPreflight($options, $sql, $diff['details']);
    }

    /** @param SqlDiff $sql */
    private function plan(SchemaOptions $options, array $sql): SchemaResult
    {
        $plan = SchemaPlan::generate($sql, $options);
        $path = $options->out;
        $info = ['mode' => 'generate', 'verified' => false];
        if ($path === null || $path === '') {
            if ($options->verify) {
                throw new ToolException('Missing --out for plan --verify');
            }
            if (!$options->json) {
                throw new ToolException('Missing --out for plan (or use --json)');
            }
        } elseif ($options->verify) {
            $plan = $plan->verify($path);
            $info = [
                'mode' => 'verify',
                'verified' => true,
                'expectedId' => $plan->id,
                'expectedChecksum' => $plan->checksum,
            ];
        } else {
            SchemaFiles::writeJson($path, $plan->document, $options->pretty, 'migration plan');
        }
        return new SchemaResult(
            action: 'plan',
            outPath: $path,
            sqlDiff: $sql,
            plan: $plan->document,
            json: $options->json,
            pretty: $options->pretty,
            planInfo: $info,
        );
    }
}
