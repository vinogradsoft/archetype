<?php
declare(strict_types=1);

namespace Archetype\Tool;

use Archetype\Database\ClientRegistry;
use Archetype\Database\Client;
use Archetype\Database\PdoClient;
use Archetype\Database\RetryPolicy;
use Archetype\Codegen\Parser\MapperXmlParser;
use Archetype\Schema\MappingSchemaExtractor;
use Archetype\Schema\SchemaCompatibilityChecker;
use Archetype\Schema\SchemaDiffer;
use Archetype\Schema\SchemaExporter;
use Archetype\Schema\SchemaSqlGenerator;

final class SchemaTool
{
    /** @var list<string> */
    private const array DEFAULT_HOOK_ENV_ALLOWLIST = [
        'PATH',
        'HOME',
        'LANG',
        'LC_ALL',
        'LC_CTYPE',
        'TZ',
        'TMPDIR',
        'TEMP',
        'TMP',
        'SYSTEMROOT',
        'COMSPEC',
    ];

    private const int DEFAULT_MAX_JSON_BYTES = 52_428_800; // 50 MiB
    private const int HOOK_OUTPUT_CAPTURE_BYTES = 65_536; // 64 KiB per stream
    private const int HOOK_OUTPUT_COMPACT_CHARS = 512;
    private const string STRICT_HOOK_SAFE_PATH = '/usr/local/bin:/usr/bin:/bin';
    /** @var list<string> */
    private const array STRICT_HOOK_ENV_DENYLIST = [
        'PATH',
        'IFS',
        'ENV',
        'BASH_ENV',
        'LD_PRELOAD',
        'LD_LIBRARY_PATH',
        'LD_AUDIT',
        'LD_DEBUG',
        'DYLD_INSERT_LIBRARIES',
        'DYLD_LIBRARY_PATH',
        'GCONV_PATH',
        'PHPRC',
        'PHP_INI_SCAN_DIR',
    ];
    /** @var list<string> */
    private const array STRICT_HOOK_INTERPRETER_PATH_ALLOWLIST = [
        '/bin/sh',
        '/usr/bin/sh',
        '/bin/bash',
        '/usr/bin/bash',
        '/bin/dash',
        '/usr/bin/dash',
        '/bin/ash',
        '/usr/bin/ash',
        '/bin/zsh',
        '/usr/bin/zsh',
        '/usr/bin/php',
        '/usr/local/bin/php',
    ];
    /** @var list<string> */
    private const array STRICT_HOOK_ENV_PATH_ALLOWLIST = [
        '/usr/bin/env',
        '/bin/env',
    ];
    /** @var list<string> */
    private const array STRICT_HOOK_ENV_COMMAND_ALLOWLIST = [
        'sh',
        'bash',
        'dash',
        'ash',
        'zsh',
        'php',
    ];

    public function __construct(private readonly string $repoRoot = '')
    {
    }

    public function execute(SchemaOptions $options): SchemaResult
    {
        if ($options->action !== 'export' && $options->action !== 'diff' && $options->action !== 'apply' && $options->action !== 'plan' && $options->action !== 'status') {
            $this->fail('Unknown command: ' . $options->action);
        }

        $exporter = new SchemaExporter();

        if ($options->action === 'status') {
            $client = $this->connectDb($options->db);
            $driver = (string)($client->driverName() ?? '');
            $payload = $this->buildSchemaStatusPayload($client, $driver, $options->schema, $options->statusLimit);

            return new SchemaResult(
                action: 'status',
                json: $options->json,
                pretty: $options->pretty,
                status: $payload
            );
        }

        if ($options->action === 'export') {
            $out = $options->out;
            if ($out === null || $out === '') {
                $this->fail('Missing --out for export');
            }
            $client = $this->connectDb($options->db);
            $snapshot = $exporter->export($client, $options->schema);
            $flags = JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;
            if ($options->pretty) {
                $flags |= JSON_PRETTY_PRINT;
            }
            $json = json_encode($snapshot, $flags);
            if ($json === false) {
                $this->fail('Failed to encode schema snapshot');
            }
            if (file_put_contents($out, $json . PHP_EOL) === false) {
                $this->fail('Failed to write schema snapshot: ' . $out);
            }

            return new SchemaResult(
                action: 'export',
                outPath: $out,
                json: $options->json,
                pretty: $options->pretty
            );
        }

        if ($options->action === 'plan' && $options->verifyChain !== null && $options->verifyChain !== '') {
            if ($options->verify) {
                $this->fail('Cannot combine --verify-chain with --verify');
            }
            $info = $this->verifyPlanChain($options->verifyChain);
            return new SchemaResult(
                action: 'plan',
                json: $options->json,
                pretty: $options->pretty,
                planInfo: $info
            );
        }

        if ($options->from !== null && $options->from !== '' && $options->fromMapping !== null && $options->fromMapping !== '') {
            $this->fail('Cannot combine --from with --from-mapping');
        }
        if ($options->to !== null && $options->to !== '' && $options->toMapping !== null && $options->toMapping !== '') {
            $this->fail('Cannot combine --to with --to-mapping');
        }
        if ($options->action === 'apply' && ($options->fromMapping !== null || $options->toMapping !== null)) {
            $this->fail('Mapping input is supported only for diff and plan. For apply, use snapshot or db inputs (--from/--to).');
        }

        $hasFrom = ($options->from !== null && $options->from !== '') || ($options->fromMapping !== null && $options->fromMapping !== '');
        $hasTo = ($options->to !== null && $options->to !== '') || ($options->toMapping !== null && $options->toMapping !== '');
        if (!$hasFrom || !$hasTo) {
            $this->fail('Missing --from/--from-mapping or --to/--to-mapping for diff/plan/apply');
        }

        $fromSnapshot = ($options->fromMapping !== null && $options->fromMapping !== '')
            ? $this->loadMappingSnapshot($options->fromMapping)
            : $this->loadSnapshot($options->from, $options);
        $toSnapshot = ($options->toMapping !== null && $options->toMapping !== '')
            ? $this->loadMappingSnapshot($options->toMapping)
            : $this->loadSnapshot($options->to, $options);

        if ($options->action === 'plan') {
            $generator = new SchemaSqlGenerator();
            $sql = $generator->generate($fromSnapshot, $toSnapshot);

            if ($options->manualStrict && ($sql['manual'] ?? []) !== []) {
                $first = $sql['manual'][0]['message'] ?? 'manual migration zones detected';
                $count = count($sql['manual']);
                $this->fail("Manual migration zones detected ({$count}): {$first}", ToolException::EXIT_MANUAL_BLOCK);
            }
            if ($options->idempotentStrict && ($sql['idempotent'] ?? false) !== true) {
                $first = $sql['idempotencyWarnings'][0] ?? 'non-idempotent statements detected';
                $count = count($sql['idempotencyWarnings'] ?? []);
                $this->fail("Non-idempotent SQL diff ({$count}): {$first}", ToolException::EXIT_IDEMPOTENCY_BLOCK);
            }

            $plan = $this->buildMigrationPlan($fromSnapshot, $toSnapshot, $sql, $options);
            $this->assertPlanConsistency($plan);
            $outPath = $options->out;
            if ($options->verify && ($outPath === null || $outPath === '')) {
                $this->fail('Missing --out for plan --verify');
            }
            if (($outPath === null || $outPath === '') && !$options->json) {
                $this->fail('Missing --out for plan (or use --json)');
            }
            if ($options->verify) {
                if (!is_file((string)$outPath)) {
                    $this->fail('Plan file not found for verify: ' . (string)$outPath);
                }
                $existingPlan = $this->loadPlan((string)$outPath);
                $this->assertPlanConsistency($existingPlan);
                $expectedId = (string)($plan['migration']['id'] ?? '');
                $expectedChecksum = (string)($plan['migration']['checksum'] ?? '');
                $actualId = (string)($existingPlan['migration']['id'] ?? '');
                $actualChecksum = (string)($existingPlan['migration']['checksum'] ?? '');
                if ($actualId !== $expectedId || $actualChecksum !== $expectedChecksum) {
                    $this->fail(sprintf(
                        'Plan mismatch for %s: expected id=%s checksum=%s, got id=%s checksum=%s',
                        (string)$outPath,
                        $expectedId,
                        $expectedChecksum,
                        $actualId,
                        $actualChecksum
                    ));
                }
                return new SchemaResult(
                    action: 'plan',
                    outPath: $outPath,
                    sqlDiff: $sql,
                    plan: $existingPlan,
                    json: $options->json,
                    pretty: $options->pretty,
                    planInfo: [
                        'mode' => 'verify',
                        'verified' => true,
                        'expectedId' => $expectedId,
                        'expectedChecksum' => $expectedChecksum,
                    ]
                );
            }
            if ($outPath !== null && $outPath !== '') {
                $flags = JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;
                if ($options->pretty) {
                    $flags |= JSON_PRETTY_PRINT;
                }
                $json = json_encode($plan, $flags);
                if ($json === false) {
                    $this->fail('Failed to encode migration plan');
                }
                if (file_put_contents($outPath, $json . PHP_EOL) === false) {
                    $this->fail('Failed to write migration plan: ' . $outPath);
                }
            }

            return new SchemaResult(
                action: 'plan',
                outPath: $outPath,
                sqlDiff: $sql,
                plan: $plan,
                json: $options->json,
                pretty: $options->pretty,
                planInfo: [
                    'mode' => 'generate',
                    'verified' => false,
                ]
            );
        }

        if ($options->sql && $options->action === 'diff') {
            $generator = new SchemaSqlGenerator();
            $sql = $generator->generate($fromSnapshot, $toSnapshot);

            if ($options->manualStrict && ($sql['manual'] ?? []) !== []) {
                $first = $sql['manual'][0]['message'] ?? 'manual migration zones detected';
                $count = count($sql['manual']);
                $this->fail("Manual migration zones detected ({$count}): {$first}", ToolException::EXIT_MANUAL_BLOCK);
            }
            if ($options->idempotentStrict && ($sql['idempotent'] ?? false) !== true) {
                $first = $sql['idempotencyWarnings'][0] ?? 'non-idempotent statements detected';
                $count = count($sql['idempotencyWarnings'] ?? []);
                $this->fail("Non-idempotent SQL diff ({$count}): {$first}", ToolException::EXIT_IDEMPOTENCY_BLOCK);
            }

            return new SchemaResult(
                action: 'diff',
                sqlDiff: $sql,
                json: $options->json,
                pretty: $options->pretty,
                showRollback: $options->showRollback
            );
        }

        if ($options->action === 'apply') {
            $generator = new SchemaSqlGenerator();
            $sql = $generator->generate($fromSnapshot, $toSnapshot);
            $differ = new SchemaDiffer();
            $diff = $differ->diff($fromSnapshot, $toSnapshot);
            $compatibility = (new SchemaCompatibilityChecker())->analyze($diff['details'] ?? []);
            $txScope = $this->normalizeTxScope($options->txScope);
            $this->validateApplyPolicy($options, $txScope);
            $rollbackPolicy = $this->normalizeRollbackPolicy($sql['rollbackPolicy'] ?? null);
            $manual = array_values((array)($sql['manual'] ?? []));
            $manualApproval = [
                'required' => false,
                'verified' => false,
                'planPath' => null,
                'approvedSteps' => 0,
                'totalSteps' => 0,
            ];
            $manualApproved = false;
            $manualApprovalError = null;
            $direction = $options->rollback ? 'down' : 'up';
            $preflightOnly = $options->preflightOnly;

            if (!$preflightOnly && $options->compatStrict && ($compatibility['breaking'] ?? []) !== []) {
                $first = $compatibility['breaking'][0]['message'] ?? 'Breaking compatibility changes detected';
                $count = count($compatibility['breaking']);
                $this->fail("Breaking compatibility changes detected ({$count}): {$first}", ToolException::EXIT_COMPAT_BLOCK);
            }

            if ($options->failOnUnapprovedManual && $manual !== []) {
                if ($preflightOnly) {
                    if ($options->manualApprovalPlan !== null && $options->manualApprovalPlan !== '') {
                        try {
                            $manualApproval = $this->verifyManualApprovalForApply($fromSnapshot, $toSnapshot, $sql, $options);
                            $manualApproved = true;
                        } catch (ToolException $e) {
                            $manualApprovalError = $e->getMessage();
                        }
                    }
                } else {
                    $manualApproval = $this->verifyManualApprovalForApply($fromSnapshot, $toSnapshot, $sql, $options);
                    $manualApproved = true;
                }
            }
            $manualAccessGranted = $options->allowManual || $manualApproved;

            if (!$preflightOnly && $options->manualStrict && $manual !== []) {
                $first = $manual[0]['message'] ?? 'manual migration zones detected';
                $count = count($manual);
                $this->fail("Manual migration zones detected ({$count}): {$first}", ToolException::EXIT_MANUAL_BLOCK);
            }
            if (!$preflightOnly && !$manualAccessGranted && !$options->rollback && $manual !== []) {
                $first = $manual[0]['message'] ?? 'manual migration zones detected';
                $count = count($manual);
                $this->fail(
                    "Manual migration zones require explicit --allow-manual ({$count}): {$first}",
                    ToolException::EXIT_MANUAL_BLOCK
                );
            }
            if (!$preflightOnly && $options->rollback && !$manualAccessGranted && $rollbackPolicy['mode'] === 'manual-only') {
                $this->fail(
                    'Rollback is manual-only: ' . $this->rollbackManualOnlyMessage($rollbackPolicy),
                    ToolException::EXIT_ROLLBACK_BLOCK
                );
            }
            if (!$preflightOnly && $options->idempotentStrict && ($sql['idempotent'] ?? false) !== true) {
                $first = $sql['idempotencyWarnings'][0] ?? 'non-idempotent statements detected';
                $count = count($sql['idempotencyWarnings'] ?? []);
                $this->fail("Non-idempotent SQL diff ({$count}): {$first}", ToolException::EXIT_IDEMPOTENCY_BLOCK);
            }

            $preflight = $this->buildApplyPreflight(
                sql: $sql,
                compatibility: $compatibility,
                rollbackPolicy: $rollbackPolicy,
                options: $options,
                manualAccessGranted: $manualAccessGranted,
                manualApproved: $manualApproved,
                manualApprovalError: $manualApprovalError,
                direction: $direction
            );
            $statements = $options->rollback
                ? (array)($sql['rollback'] ?? [])
                : (array)($sql['statements'] ?? []);
            $executedStatements = count($statements);
            $migrationId = $this->buildMigrationId($direction, $statements);
            $actor = $this->resolveSchemaActor($options);
            $hookPolicy = $this->normalizeHookPolicy($options->hookPolicy);
            $hookAllowedRoots = $this->normalizeHookAllowedRoots($options->hookAllowedRoots, $hookPolicy);
            $preHooks = $this->normalizeHookScripts($options->preHooks, 'pre', $hookPolicy, $hookAllowedRoots);
            $postHooks = $this->normalizeHookScripts($options->postHooks, 'post', $hookPolicy, $hookAllowedRoots);
            $hookEnvAllowlist = $this->normalizeHookEnvAllowlist($options->hookEnvAllowlist, $hookPolicy);
            $hookTimeoutSeconds = $this->normalizeHookTimeoutSeconds($options->hookTimeoutSeconds, $hookPolicy);
            $hookSecurityPolicy = new HookSecurityPolicy($this->repoRoot);
            $hookSignatures = $this->captureHookScriptSignatures(
                array_unique([...$preHooks, ...$postHooks]),
                $hookSecurityPolicy
            );

            $applied = false;
            $skipped = false;
            $historyRecorded = false;
            $retryUsed = 0;
            $attempts = 0;
            $failedStatements = 0;
            $errors = [];
            $txEffective = false;
            $historyStatus = null;
            $historyStartedAt = null;
            $historyFinishedAt = null;
            $historyError = null;
            $historyChecksum = null;
            $historyActor = $actor;
            $hookReport = ['pre' => [], 'post' => []];

            $prePayload = [
                'action' => 'apply',
                'stage' => 'pre',
                'direction' => $direction,
                'mode' => $preflightOnly ? 'preflight' : ($options->dryRun ? 'dry-run' : 'execute'),
                'migrationId' => $migrationId,
                'statementsTotal' => $executedStatements,
                'manualCount' => count($manual),
                'idempotent' => (bool)($sql['idempotent'] ?? false),
                'forced' => $options->force,
            ];
            if ($preHooks !== []) {
                $hookReport['pre'] = $this->runSchemaHooks(
                    hooks: $preHooks,
                    stage: 'pre',
                    payload: $prePayload,
                    hookEnvAllowlist: $hookEnvAllowlist,
                    hookPolicy: $hookPolicy,
                    hookTimeoutSeconds: $hookTimeoutSeconds,
                    hookAllowedRoots: $hookAllowedRoots,
                    hookSignatures: $hookSignatures,
                    hookSecurityPolicy: $hookSecurityPolicy,
                );
            }

            if ($preflightOnly) {
                $skipped = true;
            } elseif (!$options->dryRun && $statements !== []) {
                $driver = (string)($toSnapshot['driver'] ?? $fromSnapshot['driver'] ?? '');
                $db = $options->db;
                if ($db === null || $db === '') {
                    $db = $this->dbAliasFromDriver($driver);
                }
                $client = $this->connectDb($db);
                $execution = $this->executeApply(
                    $client,
                    $statements,
                    $driver,
                    $options->lockTimeoutSeconds,
                    $migrationId,
                    $direction,
                    $migrationId,
                    $actor,
                    $options->force,
                    $options,
                    $txScope
                );
                $applied = $execution['applied'];
                $skipped = $execution['skipped'];
                $historyRecorded = $execution['historyRecorded'];
                $retryUsed = (int)($execution['retryUsed'] ?? 0);
                $attempts = (int)($execution['attempts'] ?? 0);
                $failedStatements = (int)($execution['failedStatements'] ?? 0);
                $errors = (array)($execution['errors'] ?? []);
                $txEffective = (bool)($execution['txEffective'] ?? false);
                $historyStatus = $execution['historyStatus'] ?? null;
                $historyStartedAt = $execution['historyStartedAt'] ?? null;
                $historyFinishedAt = $execution['historyFinishedAt'] ?? null;
                $historyError = $execution['historyError'] ?? null;
                $historyChecksum = $execution['historyChecksum'] ?? null;
                $historyActor = $execution['historyActor'] ?? $historyActor;
            } elseif ($statements === []) {
                $skipped = true;
            }

            $postPayload = [
                'action' => 'apply',
                'stage' => 'post',
                'direction' => $direction,
                'mode' => $preflightOnly ? 'preflight' : ($options->dryRun ? 'dry-run' : 'execute'),
                'migrationId' => $migrationId,
                'statementsTotal' => $executedStatements,
                'manualCount' => count($manual),
                'idempotent' => (bool)($sql['idempotent'] ?? false),
                'forced' => $options->force,
                'applied' => $applied,
                'skipped' => $skipped,
                'historyRecorded' => $historyRecorded,
                'failedStatements' => $failedStatements,
            ];
            if ($postHooks !== []) {
                $hookReport['post'] = $this->runSchemaHooks(
                    hooks: $postHooks,
                    stage: 'post',
                    payload: $postPayload,
                    hookEnvAllowlist: $hookEnvAllowlist,
                    hookPolicy: $hookPolicy,
                    hookTimeoutSeconds: $hookTimeoutSeconds,
                    hookAllowedRoots: $hookAllowedRoots,
                    hookSignatures: $hookSignatures,
                    hookSecurityPolicy: $hookSecurityPolicy,
                );
            }

            $applyInfo = [
                'mode' => $preflightOnly ? 'preflight' : ($options->dryRun ? 'dry-run' : 'execute'),
                'direction' => $direction,
                'migrationId' => $migrationId,
                'statementsTotal' => $executedStatements,
                'manualCount' => count($manual),
                'idempotent' => (bool)($sql['idempotent'] ?? false),
                'applied' => $applied,
                'skipped' => $skipped,
                'forced' => $options->force,
                'historyRecorded' => $historyRecorded,
                'history' => [
                    'status' => $historyStatus,
                    'startedAt' => $historyStartedAt,
                    'finishedAt' => $historyFinishedAt,
                    'error' => $historyError,
                    'checksum' => $historyChecksum,
                    'actor' => $historyActor,
                ],
                'failedStatements' => $failedStatements,
                'errors' => $errors,
                'rollbackPolicy' => $rollbackPolicy,
                'manualApproval' => $manualApproval,
                'preflight' => $preflight,
                'hooks' => $hookReport,
                'policy' => [
                    'txScope' => $txScope,
                    'txEffective' => $txEffective,
                    'stopOnError' => $options->stopOnError,
                    'retryAttempts' => $options->retryAttempts,
                    'retryUsed' => $retryUsed,
                    'attempts' => $attempts,
                    'retryBaseDelayMs' => $options->retryBaseDelayMs,
                    'retryMaxDelayMs' => $options->retryMaxDelayMs,
                    'lockTimeoutSeconds' => $options->lockTimeoutSeconds,
                    'actor' => $actor,
                    'hookPolicy' => $hookPolicy,
                    'hookAllowedRoots' => $hookAllowedRoots,
                    'hookTimeoutSeconds' => $hookTimeoutSeconds,
                ],
            ];
            $reportPath = null;
            if ($options->reportOut !== null && $options->reportOut !== '') {
                $reportPath = $this->writeJsonArtifact(
                    $options->reportOut,
                    [
                        'sqlDiff' => $sql,
                        'apply' => $applyInfo,
                    ],
                    $options->pretty
                );
            }

            return new SchemaResult(
                action: 'apply',
                sqlDiff: $sql,
                json: $options->json,
                pretty: $options->pretty,
                showRollback: $options->showRollback,
                applied: $applied,
                dryRun: $options->dryRun || $preflightOnly,
                direction: $direction,
                executedStatements: $executedStatements,
                skipped: $skipped,
                applyInfo: $applyInfo,
                applyReportPath: $reportPath
            );
        }

        $differ = new SchemaDiffer();
        $diff = $differ->diff($fromSnapshot, $toSnapshot);
        $compatibility = (new SchemaCompatibilityChecker())->analyze($diff['details'] ?? []);

        if ($options->compatStrict && ($compatibility['breaking'] ?? []) !== []) {
            $first = $compatibility['breaking'][0]['message'] ?? 'Breaking compatibility changes detected';
            $count = count($compatibility['breaking']);
            $this->fail("Breaking compatibility changes detected ({$count}): {$first}", ToolException::EXIT_COMPAT_BLOCK);
        }

        return new SchemaResult(
            action: 'diff',
            diff: $diff,
            compatibility: $compatibility,
            json: $options->json,
            pretty: $options->pretty
        );
    }

    /**
     * @param list<string> $statements
     * @return array{
     *   applied:bool,
     *   skipped:bool,
     *   historyRecorded:bool,
     *   historyStatus:string|null,
     *   historyStartedAt:string|null,
     *   historyFinishedAt:string|null,
     *   historyError:string|null,
     *   historyChecksum:string|null,
     *   historyActor:string|null,
     *   retryUsed?:int,
     *   attempts?:int,
     *   failedStatements?:int,
     *   errors?:list<string>,
     *   txEffective?:bool
     * }
     */
    private function executeApply(
        Client $client,
        array $statements,
        string $driver,
        int $lockTimeoutSeconds,
        string $migrationId,
        string $direction,
        string $checksum,
        ?string $actor,
        bool $force,
        SchemaOptions $options,
        string $txScope
    ): array
    {
        $this->ensureSchemaMigrationsTable($client, $driver);
        if (!$force && $this->hasSuccessfulSchemaMigration($client, $migrationId, $direction)) {
            return [
                'applied' => false,
                'skipped' => true,
                'historyRecorded' => false,
                'historyStatus' => 'success',
                'historyStartedAt' => null,
                'historyFinishedAt' => null,
                'historyError' => null,
                'historyChecksum' => $checksum,
                'historyActor' => $actor,
                'retryUsed' => 0,
                'attempts' => 0,
                'failedStatements' => 0,
                'errors' => [],
                'txEffective' => false,
            ];
        }

        $retryPolicy = new RetryPolicy(
            maxRetries: $options->retryAttempts,
            baseDelayMs: $options->retryBaseDelayMs,
            maxDelayMs: $options->retryMaxDelayMs
        );
        $attempt = 0;
        $retryUsed = 0;

        while (true) {
            try {
                $result = $this->executeApplyAttempt(
                    $client,
                    $statements,
                    $driver,
                    $lockTimeoutSeconds,
                    $migrationId,
                    $direction,
                    $checksum,
                    $actor,
                    $options,
                    $txScope
                );
                $result['attempts'] = $attempt + 1;
                $result['retryUsed'] = $retryUsed;
                return $result;
            } catch (\Throwable $e) {
                if ($retryPolicy->shouldRetry($e, $attempt)) {
                    $retryUsed++;
                    $delayMs = $retryPolicy->delayMs($attempt);
                    if ($delayMs > 0) {
                        usleep($delayMs * 1000);
                    }
                    $attempt++;
                    continue;
                }
                $this->fail('Schema apply failed: ' . $e->getMessage(), ToolException::EXIT_DB);
            }
        }
    }

    /**
     * @param list<string> $statements
     * @return array{
     *   applied:bool,
     *   skipped:bool,
     *   historyRecorded:bool,
     *   historyStatus:string|null,
     *   historyStartedAt:string|null,
     *   historyFinishedAt:string|null,
     *   historyError:string|null,
     *   historyChecksum:string|null,
     *   historyActor:string|null,
     *   failedStatements:int,
     *   errors:list<string>,
     *   txEffective:bool
     * }
     */
    private function executeApplyAttempt(
        Client $client,
        array $statements,
        string $driver,
        int $lockTimeoutSeconds,
        string $migrationId,
        string $direction,
        string $checksum,
        ?string $actor,
        SchemaOptions $options,
        string $txScope
    ): array {
        $startedAt = gmdate('Y-m-d H:i:s');
        $this->upsertSchemaMigration(
            $client,
            migrationId: $migrationId,
            direction: $direction,
            statementsCount: count($statements),
            status: 'running',
            checksum: $checksum,
            actor: $actor,
            startedAt: $startedAt,
            finishedAt: null,
            error: null
        );

        $useTransaction = $this->shouldUseTransaction($driver, $txScope);
        $tx = $client->getTransactionManager();
        if ($useTransaction && !$tx->beginTransaction()) {
            $finishedAt = gmdate('Y-m-d H:i:s');
            $this->upsertSchemaMigration(
                $client,
                migrationId: $migrationId,
                direction: $direction,
                statementsCount: count($statements),
                status: 'failed',
                checksum: $checksum,
                actor: $actor,
                startedAt: $startedAt,
                finishedAt: $finishedAt,
                error: 'Failed to begin transaction for schema apply'
            );
            $this->fail('Failed to begin transaction for schema apply', ToolException::EXIT_DB);
        }

        $errors = [];
        $failed = 0;

        try {
            if ($useTransaction && $lockTimeoutSeconds > 0) {
                $ms = max(1, $lockTimeoutSeconds * 1000);
                $client->update("SET LOCAL lock_timeout = '{$ms}ms'");
            }
            foreach ($statements as $index => $statement) {
                try {
                    $client->update($statement);
                } catch (\Throwable $e) {
                    $failed++;
                    $errors[] = sprintf('#%d %s', $index + 1, $e->getMessage());
                    if ($options->stopOnError) {
                        throw $e;
                    }
                }
            }

            $historyStatus = 'success';
            $historyError = null;
            if ($failed === 0) {
                $historyStatus = 'success';
            } else {
                $historyStatus = 'failed';
                $historyError = implode("\n", $errors);
            }

            if ($useTransaction && !$tx->commit()) {
                $finishedAt = gmdate('Y-m-d H:i:s');
                $this->upsertSchemaMigration(
                    $client,
                    migrationId: $migrationId,
                    direction: $direction,
                    statementsCount: count($statements),
                    status: 'failed',
                    checksum: $checksum,
                    actor: $actor,
                    startedAt: $startedAt,
                    finishedAt: $finishedAt,
                    error: 'Failed to commit schema apply transaction'
                );
                $this->fail('Failed to commit schema apply transaction', ToolException::EXIT_DB);
            }

            $finishedAt = gmdate('Y-m-d H:i:s');
            $this->upsertSchemaMigration(
                $client,
                migrationId: $migrationId,
                direction: $direction,
                statementsCount: count($statements),
                status: $historyStatus,
                checksum: $checksum,
                actor: $actor,
                startedAt: $startedAt,
                finishedAt: $finishedAt,
                error: $historyError
            );

            return [
                'applied' => $failed === 0,
                'skipped' => false,
                'historyRecorded' => true,
                'historyStatus' => $historyStatus,
                'historyStartedAt' => $startedAt,
                'historyFinishedAt' => $finishedAt,
                'historyError' => $historyError,
                'historyChecksum' => $checksum,
                'historyActor' => $actor,
                'failedStatements' => $failed,
                'errors' => $errors,
                'txEffective' => $useTransaction,
            ];
        } catch (\Throwable $e) {
            if ($useTransaction && $tx->getLevel() > 0) {
                try {
                    $tx->rollBack();
                } catch (\Throwable) {
                }
            }
            $finishedAt = gmdate('Y-m-d H:i:s');
            $this->upsertSchemaMigration(
                $client,
                migrationId: $migrationId,
                direction: $direction,
                statementsCount: count($statements),
                status: 'failed',
                checksum: $checksum,
                actor: $actor,
                startedAt: $startedAt,
                finishedAt: $finishedAt,
                error: $e->getMessage()
            );
            throw $e;
        }
    }

    private function normalizeTxScope(string $scope): string
    {
        $scope = strtolower(trim($scope));
        if ($scope === '') {
            $scope = 'auto';
        }
        if (!in_array($scope, ['auto', 'all', 'none'], true)) {
            $this->fail('Invalid --tx-scope, expected auto|all|none', ToolException::EXIT_INVALID_INPUT);
        }
        return $scope;
    }

    private function validateApplyPolicy(SchemaOptions $options, string $txScope): void
    {
        if (!$options->stopOnError && $txScope !== 'none') {
            $this->fail('--continue-on-error requires --tx-scope=none', ToolException::EXIT_INVALID_INPUT);
        }
        if (!$options->stopOnError && $options->retryAttempts > 0) {
            $this->fail('--retry requires stop-on-error policy', ToolException::EXIT_INVALID_INPUT);
        }
        if ($options->retryMaxDelayMs > 0 && $options->retryBaseDelayMs > $options->retryMaxDelayMs) {
            $this->fail('--retry-base-ms cannot be greater than --retry-max-ms', ToolException::EXIT_INVALID_INPUT);
        }
    }

    private function shouldUseTransaction(string $driver, string $txScope): bool
    {
        if ($txScope === 'none') {
            return false;
        }
        if ($txScope === 'all') {
            return true;
        }
        return $driver === 'pgsql';
    }

    private function resolveSchemaActor(SchemaOptions $options): ?string
    {
        $actor = trim((string)($options->actor ?? ''));
        if ($actor !== '') {
            return $actor;
        }

        $envActor = trim((string)(getenv('ARCHETYPE_SCHEMA_ACTOR') ?: ''));
        if ($envActor !== '') {
            return $envActor;
        }

        $user = trim((string)(getenv('USER') ?: getenv('USERNAME') ?: ''));
        if ($user !== '') {
            return $user;
        }

        return null;
    }

    /**
     * @param list<string> $hooks
     * @param list<string> $hookAllowedRoots
     * @return list<string>
     */
    private function normalizeHookScripts(array $hooks, string $stage, string $hookPolicy, array $hookAllowedRoots): array
    {
        $normalized = [];
        foreach ($hooks as $raw) {
            $entry = trim($raw);
            if ($entry === '') {
                $this->fail(sprintf('Invalid --%s-hook entry: empty path', $stage), ToolException::EXIT_INVALID_INPUT);
            }
            $path = $this->resolveHookScriptPath($entry);
            if (!is_file($path)) {
                $this->fail(sprintf('Schema %s hook script not found: %s', $stage, $path), ToolException::EXIT_INVALID_INPUT);
            }
            if (!is_executable($path)) {
                $this->fail(
                    sprintf('Schema %s hook script is not executable: %s', $stage, $path),
                    ToolException::EXIT_INVALID_INPUT
                );
            }

            $real = realpath($path);
            if ($real !== false) {
                $path = $real;
            }
            $this->assertHookScriptAllowedByPolicy($path, $stage, $hookPolicy, $hookAllowedRoots);

            $normalized[] = $path;
        }
        return array_values(array_unique($normalized));
    }

    private function normalizeHookPolicy(string $raw): string
    {
        $policy = strtolower(trim($raw));
        if ($policy === '') {
            $policy = 'any';
        }
        if (!in_array($policy, ['any', 'repo', 'repo-strict'], true)) {
            $this->fail(
                "Invalid --hook-policy, expected any|repo|repo-strict (got '{$raw}')",
                ToolException::EXIT_INVALID_INPUT
            );
        }
        return $policy;
    }

    /**
     * @param list<string> $rawAllowRoots
     * @return list<string>
     */
    private function normalizeHookAllowedRoots(array $rawAllowRoots, string $hookPolicy): array
    {
        if ($rawAllowRoots === []) {
            return [];
        }

        $repoRoot = null;
        $repoPrefix = null;
        if ($hookPolicy !== 'any') {
            $repoRootValue = trim($this->repoRoot);
            if ($repoRootValue === '') {
                $this->fail(
                    sprintf("Schema hook policy '%s' requires non-empty repoRoot for --hook-allow-root", $hookPolicy),
                    ToolException::EXIT_INVALID_INPUT
                );
            }
            $repoReal = realpath($repoRootValue);
            if ($repoReal !== false) {
                $repoRootValue = $repoReal;
            }
            $repoRoot = rtrim($repoRootValue, DIRECTORY_SEPARATOR);
            if ($repoRoot === '') {
                $repoRoot = DIRECTORY_SEPARATOR;
            }
            $repoPrefix = $repoRoot . DIRECTORY_SEPARATOR;
        }

        $normalized = [];
        foreach ($rawAllowRoots as $rawRoot) {
            $entry = trim($rawRoot);
            if ($entry === '') {
                $this->fail('Invalid --hook-allow-root entry: empty path', ToolException::EXIT_INVALID_INPUT);
            }

            $path = $this->resolveHookScriptPath($entry);
            $real = realpath($path);
            if ($real === false || !is_dir($real)) {
                $this->fail(
                    sprintf('Invalid --hook-allow-root directory not found: %s', $path),
                    ToolException::EXIT_INVALID_INPUT
                );
            }
            $real = rtrim($real, DIRECTORY_SEPARATOR);
            if ($real === '') {
                $real = DIRECTORY_SEPARATOR;
            }

            if ($repoRoot !== null && $repoPrefix !== null && !$this->isPathWithinRoot($real, $repoRoot)) {
                $this->fail(
                    sprintf(
                        "Schema hook allow-root is outside repoRoot (policy=%s): %s",
                        $hookPolicy,
                        $real
                    ),
                    ToolException::EXIT_INVALID_INPUT
                );
            }

            $normalized[$real] = true;
        }

        return array_keys($normalized);
    }

    private function normalizeHookTimeoutSeconds(int $value, string $hookPolicy): int
    {
        $normalized = max(0, $value);
        if ($hookPolicy === 'repo-strict' && $normalized === 0) {
            $this->fail(
                "Schema hook policy 'repo-strict' requires --hook-timeout > 0",
                ToolException::EXIT_INVALID_INPUT
            );
        }
        return $normalized;
    }

    /**
     * @param list<string> $hookAllowedRoots
     */
    private function assertHookScriptWithinAllowedRoots(
        string $script,
        string $stage,
        string $hookPolicy,
        array $hookAllowedRoots,
        int $exitCode
    ): void {
        if ($hookAllowedRoots === []) {
            return;
        }

        foreach ($hookAllowedRoots as $root) {
            if ($this->isPathWithinRoot($script, $root)) {
                return;
            }
        }

        $this->fail(
            sprintf(
                "Schema %s hook script is outside --hook-allow-root (policy=%s): %s",
                $stage,
                $hookPolicy,
                $script
            ),
            $exitCode
        );
    }

    private function isPathWithinRoot(string $path, string $root): bool
    {
        if ($path === $root) {
            return true;
        }
        if ($root === DIRECTORY_SEPARATOR) {
            return str_starts_with($path, DIRECTORY_SEPARATOR);
        }
        return str_starts_with($path, $root . DIRECTORY_SEPARATOR);
    }

    /**
     * @param list<string> $hookAllowedRoots
     */
    private function assertHookScriptAllowedByPolicy(
        string $script,
        string $stage,
        string $hookPolicy,
        array $hookAllowedRoots = [],
        int $exitCode = ToolException::EXIT_INVALID_INPUT
    ): void
    {
        $this->assertHookScriptWithinAllowedRoots($script, $stage, $hookPolicy, $hookAllowedRoots, $exitCode);

        if ($hookPolicy === 'any') {
            return;
        }

        $repoRoot = trim($this->repoRoot);
        if ($repoRoot === '') {
            $this->fail(
                sprintf("Schema %s hook policy '%s' requires non-empty repoRoot", $stage, $hookPolicy),
                $exitCode
            );
        }
        $repoRootReal = realpath($repoRoot);
        if ($repoRootReal !== false) {
            $repoRoot = $repoRootReal;
        }
        $repoRoot = rtrim($repoRoot, DIRECTORY_SEPARATOR);
        $prefix = $repoRoot . DIRECTORY_SEPARATOR;
        if (!str_starts_with($script, $prefix)) {
            $this->fail(
                sprintf(
                    "Schema %s hook script is outside repoRoot (policy=%s): %s",
                    $stage,
                    $hookPolicy,
                    $script
                ),
                $exitCode
            );
        }

        if ($hookPolicy !== 'repo-strict') {
            return;
        }

        $perms = @fileperms($script);
        if ($perms === false) {
            $this->fail(
                sprintf("Schema %s hook script permissions could not be read: %s", $stage, $script),
                $exitCode
            );
        }
        $mode = $perms & 0o777;
        if (($mode & 0o002) !== 0) {
            $this->fail(
                sprintf("Schema %s hook script must not be world-writable (policy=%s): %s", $stage, $hookPolicy, $script),
                $exitCode
            );
        }

        if (function_exists('posix_geteuid')) {
            $euid = (int)posix_geteuid();
            if ($euid !== 0) {
                $owner = @fileowner($script);
                if ($owner !== false && (int)$owner !== $euid) {
                    $this->fail(
                        sprintf(
                            "Schema %s hook script must be owned by current user (policy=%s): %s",
                            $stage,
                            $hookPolicy,
                            $script
                        ),
                        $exitCode
                    );
                }
            }
        }

        $this->assertHookShebangAllowedForStrictPolicy($script, $stage, $hookPolicy, $exitCode);
    }

    private function assertHookShebangAllowedForStrictPolicy(
        string $script,
        string $stage,
        string $hookPolicy,
        int $exitCode
    ): void {
        $fh = @fopen($script, 'rb');
        if (!is_resource($fh)) {
            $this->fail(
                sprintf("Schema %s hook script shebang could not be read (policy=%s): %s", $stage, $hookPolicy, $script),
                $exitCode
            );
        }
        $line = fgets($fh, 1024);
        fclose($fh);

        if (!is_string($line)) {
            $this->fail(
                sprintf("Schema %s hook script must start with shebang (policy=%s): %s", $stage, $hookPolicy, $script),
                $exitCode
            );
        }
        $line = trim($line);
        if (!str_starts_with($line, '#!')) {
            $this->fail(
                sprintf("Schema %s hook script must start with shebang (policy=%s): %s", $stage, $hookPolicy, $script),
                $exitCode
            );
        }

        $spec = trim(substr($line, 2));
        if ($spec === '') {
            $this->fail(
                sprintf("Schema %s hook script has empty shebang interpreter (policy=%s): %s", $stage, $hookPolicy, $script),
                $exitCode
            );
        }
        $tokens = preg_split('/\s+/', $spec);
        if (!is_array($tokens) || $tokens === [] || !is_string($tokens[0]) || $tokens[0] === '') {
            $this->fail(
                sprintf("Schema %s hook script has invalid shebang interpreter (policy=%s): %s", $stage, $hookPolicy, $script),
                $exitCode
            );
        }

        $interpreter = $tokens[0];
        $normalizedInterpreter = realpath($interpreter) ?: $interpreter;
        if (basename($interpreter) === 'env') {
            if (!in_array($normalizedInterpreter, self::STRICT_HOOK_ENV_PATH_ALLOWLIST, true)) {
                $this->fail(
                    sprintf(
                        "Schema %s hook script env interpreter is not allowed (policy=%s): %s",
                        $stage,
                        $hookPolicy,
                        $script
                    ),
                    $exitCode
                );
            }
            $command = $this->resolveEnvShebangCommand(array_slice($tokens, 1));
            if ($command === null || !in_array($command, self::STRICT_HOOK_ENV_COMMAND_ALLOWLIST, true)) {
                $this->fail(
                    sprintf(
                        "Schema %s hook script interpreter is not allowed (policy=%s): %s",
                        $stage,
                        $hookPolicy,
                        $script
                    ),
                    $exitCode
                );
            }
            return;
        }

        if (!in_array($normalizedInterpreter, self::STRICT_HOOK_INTERPRETER_PATH_ALLOWLIST, true)) {
            $this->fail(
                sprintf(
                    "Schema %s hook script interpreter is not allowed (policy=%s): %s",
                    $stage,
                    $hookPolicy,
                    $script
                ),
                $exitCode
            );
        }
    }

    /**
     * @param list<string> $tokens
     */
    private function resolveEnvShebangCommand(array $tokens): ?string
    {
        if ($tokens === []) {
            return null;
        }

        if (($tokens[0] ?? '') === '-S') {
            $expr = trim((string)($tokens[1] ?? ''));
            if ($expr === '') {
                return null;
            }
            $parts = preg_split('/\s+/', $expr);
            if (!is_array($parts) || $parts === []) {
                return null;
            }
            return $this->extractEnvShebangCommand($parts);
        }

        return $this->extractEnvShebangCommand($tokens);
    }

    /**
     * @param list<string> $tokens
     */
    private function extractEnvShebangCommand(array $tokens): ?string
    {
        foreach ($tokens as $token) {
            $token = trim($token);
            if ($token === '') {
                continue;
            }
            if (str_contains($token, '=')) {
                continue;
            }
            if (str_starts_with($token, '-')) {
                continue;
            }
            return $this->normalizeEnvShebangCommandToken($token);
        }

        return null;
    }

    private function normalizeEnvShebangCommandToken(string $token): ?string
    {
        if (str_contains($token, '/') || str_contains($token, '\\')) {
            return null;
        }
        if (preg_match('/^[A-Za-z0-9._+-]+$/', $token) !== 1) {
            return null;
        }
        return $token;
    }

    /**
     * @param list<string> $rawAllowlist
     * @return list<string>
     */
    private function normalizeHookEnvAllowlist(array $rawAllowlist, string $hookPolicy): array
    {
        $allowed = [];
        foreach (self::DEFAULT_HOOK_ENV_ALLOWLIST as $name) {
            $allowed[$name] = true;
        }

        foreach ($rawAllowlist as $rawName) {
            $name = trim($rawName);
            if ($name === '') {
                continue;
            }
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name) !== 1) {
                $this->fail("Invalid --hook-env variable name: {$name}", ToolException::EXIT_INVALID_INPUT);
            }
            if ($hookPolicy === 'repo-strict' && in_array($name, self::STRICT_HOOK_ENV_DENYLIST, true)) {
                $this->fail(
                    "Schema hook policy 'repo-strict' disallows --hook-env variable: {$name}",
                    ToolException::EXIT_INVALID_INPUT
                );
            }
            $allowed[$name] = true;
        }

        return array_keys($allowed);
    }

    /**
     * @return array<string,mixed>
     */
    private function buildSchemaStatusPayload(
        Client $client,
        string $driver,
        ?string $schema,
        int $limit
    ): array {
        $limit = max(1, min(5000, $limit));
        $columns = $this->schemaMigrationsColumns($client, $driver, $schema);
        $tableExists = $columns !== [];
        if (!$tableExists) {
            return [
                'driver' => $driver,
                'schema' => $schema,
                'tableExists' => false,
                'limit' => $limit,
                'summary' => [
                    'total' => 0,
                    'success' => 0,
                    'failed' => 0,
                    'running' => 0,
                    'other' => 0,
                    'lastAppliedAt' => null,
                ],
                'rows' => [],
            ];
        }

        $expectedColumns = [
            'migration_id',
            'direction',
            'status',
            'statements_count',
            'started_at',
            'finished_at',
            'error',
            'checksum',
            'actor',
            'applied_at',
        ];
        $selectList = [];
        foreach ($expectedColumns as $column) {
            if (in_array($column, $columns, true)) {
                $selectList[] = $column;
                continue;
            }
            $selectList[] = 'NULL AS ' . $column;
        }
        $orderColumn = in_array('id', $columns, true)
            ? 'id'
            : (in_array('applied_at', $columns, true) ? 'applied_at' : 'migration_id');

        $sql = sprintf(
            'SELECT %s FROM schema_migrations ORDER BY %s DESC LIMIT %d',
            implode(', ', $selectList),
            $orderColumn,
            $limit
        );
        $rawRows = $client->select($sql);

        $rows = [];
        $summary = [
            'total' => 0,
            'success' => 0,
            'failed' => 0,
            'running' => 0,
            'other' => 0,
            'lastAppliedAt' => null,
        ];
        foreach ($rawRows as $row) {
            $status = strtolower(trim((string)($row['status'] ?? 'success')));
            if ($status === '') {
                $status = 'success';
            }

            $normalizedRow = [
                'migrationId' => (string)($row['migration_id'] ?? ''),
                'direction' => (string)($row['direction'] ?? ''),
                'status' => $status,
                'statementsCount' => (int)($row['statements_count'] ?? 0),
                'startedAt' => $this->nullableString($row['started_at'] ?? null),
                'finishedAt' => $this->nullableString($row['finished_at'] ?? null),
                'appliedAt' => $this->nullableString($row['applied_at'] ?? null),
                'checksum' => $this->nullableString($row['checksum'] ?? null),
                'actor' => $this->nullableString($row['actor'] ?? null),
                'error' => $this->nullableString($row['error'] ?? null),
            ];
            $rows[] = $normalizedRow;

            $summary['total']++;
            if ($status === 'success') {
                $summary['success']++;
            } elseif ($status === 'failed') {
                $summary['failed']++;
            } elseif ($status === 'running') {
                $summary['running']++;
            } else {
                $summary['other']++;
            }
            if ($summary['lastAppliedAt'] === null && $normalizedRow['appliedAt'] !== null) {
                $summary['lastAppliedAt'] = $normalizedRow['appliedAt'];
            }
        }

        return [
            'driver' => $driver,
            'schema' => $schema,
            'tableExists' => true,
            'limit' => $limit,
            'summary' => $summary,
            'rows' => $rows,
        ];
    }

    private function resolveHookScriptPath(string $path): string
    {
        if ($path !== '' && ($path[0] === '/' || preg_match('/^[A-Za-z]:[\\\\\\/]/', $path) === 1)) {
            return $path;
        }
        $base = $this->repoRoot !== '' ? $this->repoRoot : getcwd();
        if ($base === false || $base === '') {
            return $path;
        }
        return rtrim($base, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . ltrim($path, DIRECTORY_SEPARATOR);
    }

    /**
     * @param list<string> $hooks
     * @param array<string,mixed> $payload
     * @param list<string> $hookEnvAllowlist
     * @param list<string> $hookAllowedRoots
     * @param array<string, array{dev:int,ino:int,hash:string}> $hookSignatures
     * @return list<array{script:string,stage:string,exitCode:int,durationMs:int,stdout:string,stderr:string}>
     */
    private function runSchemaHooks(
        array $hooks,
        string $stage,
        array $payload,
        array $hookEnvAllowlist,
        string $hookPolicy,
        int $hookTimeoutSeconds,
        array $hookAllowedRoots,
        array $hookSignatures,
        HookSecurityPolicy $hookSecurityPolicy,
    ): array
    {
        $results = [];
        foreach ($hooks as $script) {
            $results[] = $this->runSchemaHook(
                $script,
                $stage,
                $payload,
                $hookEnvAllowlist,
                $hookPolicy,
                $hookTimeoutSeconds,
                $hookAllowedRoots,
                $hookSignatures[$script] ?? null,
                $hookSecurityPolicy,
            );
        }
        return $results;
    }

    /**
     * @param array<string,mixed> $payload
     * @param list<string> $hookEnvAllowlist
     * @param list<string> $hookAllowedRoots
     * @param array{dev:int,ino:int,hash:string}|null $hookSignature
     * @return array{script:string,stage:string,exitCode:int,durationMs:int,stdout:string,stderr:string}
     */
    private function runSchemaHook(
        string $script,
        string $stage,
        array $payload,
        array $hookEnvAllowlist,
        string $hookPolicy,
        int $hookTimeoutSeconds,
        array $hookAllowedRoots,
        ?array $hookSignature,
        HookSecurityPolicy $hookSecurityPolicy,
    ): array
    {
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $script = $this->revalidateHookScriptBeforeExecution($script, $stage, $hookPolicy, $hookAllowedRoots, $hookSignature, $hookSecurityPolicy);
        $env = $this->buildSchemaHookEnv($stage, $payload, $hookEnvAllowlist, $hookPolicy);
        $start = microtime(true);
        $process = proc_open([$script], $descriptors, $pipes, null, $env);
        if (!is_resource($process)) {
            $this->fail(sprintf('Failed to start schema %s hook: %s', $stage, $script), ToolException::EXIT_HOOK);
        }

        $jsonPayload = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($jsonPayload === false) {
            $jsonPayload = '{}';
        }
        fwrite($pipes[0], $jsonPayload . "\n");
        fclose($pipes[0]);

        $captured = $this->captureHookOutputPipes(
            $process,
            $pipes,
            self::HOOK_OUTPUT_CAPTURE_BYTES,
            $hookTimeoutSeconds
        );
        $stdout = $captured['stdout'];
        $stderr = $captured['stderr'];

        $exitCode = (int)proc_close($process);
        $durationMs = (int)round((microtime(true) - $start) * 1000);
        $stdoutCompact = $this->compactHookOutput(
            $stdout,
            self::HOOK_OUTPUT_COMPACT_CHARS,
            $captured['stdoutTruncated']
        );
        $stderrCompact = $this->compactHookOutput(
            $stderr,
            self::HOOK_OUTPUT_COMPACT_CHARS,
            $captured['stderrTruncated']
        );

        if ($captured['timedOut']) {
            $details = $stderrCompact !== '' ? $stderrCompact : $stdoutCompact;
            if ($details !== '') {
                $this->fail(sprintf(
                    'Schema %s hook timed out after %ds (%s): %s',
                    $stage,
                    $hookTimeoutSeconds,
                    $script,
                    $details
                ), ToolException::EXIT_HOOK);
            }
            $this->fail(
                sprintf('Schema %s hook timed out after %ds (%s)', $stage, $hookTimeoutSeconds, $script),
                ToolException::EXIT_HOOK
            );
        }

        if ($exitCode !== 0) {
            $details = $stderrCompact !== '' ? $stderrCompact : $stdoutCompact;
            if ($details !== '') {
                $this->fail(sprintf(
                    'Schema %s hook failed (%s, exit=%d): %s',
                    $stage,
                    $script,
                    $exitCode,
                    $details
                ), ToolException::EXIT_HOOK);
            }
            $this->fail(
                sprintf('Schema %s hook failed (%s, exit=%d)', $stage, $script, $exitCode),
                ToolException::EXIT_HOOK
            );
        }

        return [
            'script' => $script,
            'stage' => $stage,
            'exitCode' => $exitCode,
            'durationMs' => $durationMs,
            'stdout' => $stdoutCompact,
            'stderr' => $stderrCompact,
        ];
    }

    /**
     * @param list<string> $hookAllowedRoots
     * @param array{dev:int,ino:int,hash:string}|null $expectedSignature
     */
    private function revalidateHookScriptBeforeExecution(
        string $script,
        string $stage,
        string $hookPolicy,
        array $hookAllowedRoots,
        ?array $expectedSignature,
        HookSecurityPolicy $hookSecurityPolicy,
    ): string
    {
        return $hookSecurityPolicy->revalidateHookScriptBeforeExecution(
            script: $script,
            stage: $stage,
            hookPolicy: $hookPolicy,
            hookAllowedRoots: $hookAllowedRoots,
            expectedSignature: $expectedSignature,
        );
    }

    /**
     * @param list<string> $hooks
     * @return array<string, array{dev:int,ino:int,hash:string}>
     */
    private function captureHookScriptSignatures(array $hooks, HookSecurityPolicy $hookSecurityPolicy): array
    {
        $signatures = [];
        foreach ($hooks as $script) {
            $signatures[$script] = $hookSecurityPolicy->readHookScriptSignature($script, 'validation');
        }
        return $signatures;
    }

    /**
     * @param array<string,mixed> $payload
     * @param list<string> $hookEnvAllowlist
     * @return array<string,string>
     */
    private function buildSchemaHookEnv(
        string $stage,
        array $payload,
        array $hookEnvAllowlist,
        string $hookPolicy
    ): array
    {
        $env = [];
        foreach ($hookEnvAllowlist as $key) {
            $value = getenv($key);
            if ($value === false && isset($_ENV[$key])) {
                $value = $_ENV[$key];
            }
            if ($value === false && isset($_SERVER[$key])) {
                $value = $_SERVER[$key];
            }
            if ($value === false || (!is_scalar($value) && $value !== null)) {
                continue;
            }
            $env[$key] = (string)$value;
        }
        if ($hookPolicy === 'repo-strict' && DIRECTORY_SEPARATOR !== '\\') {
            // Keep /usr/bin/env <allowed> resolution deterministic and block PATH-based interpreter bypass.
            $env['PATH'] = self::STRICT_HOOK_SAFE_PATH;
        }

        $env['ARCHETYPE_SCHEMA_HOOK_STAGE'] = $stage;
        $env['ARCHETYPE_SCHEMA_HOOK_ACTION'] = (string)($payload['action'] ?? '');
        $env['ARCHETYPE_SCHEMA_HOOK_DIRECTION'] = (string)($payload['direction'] ?? '');
        $env['ARCHETYPE_SCHEMA_HOOK_MODE'] = (string)($payload['mode'] ?? '');
        $env['ARCHETYPE_SCHEMA_HOOK_MIGRATION_ID'] = (string)($payload['migrationId'] ?? '');
        $env['ARCHETYPE_SCHEMA_HOOK_STATEMENTS_TOTAL'] = (string)($payload['statementsTotal'] ?? 0);
        $env['ARCHETYPE_SCHEMA_HOOK_MANUAL_COUNT'] = (string)($payload['manualCount'] ?? 0);
        $env['ARCHETYPE_SCHEMA_HOOK_APPLIED'] = isset($payload['applied']) ? ((bool)$payload['applied'] ? '1' : '0') : '';
        $env['ARCHETYPE_SCHEMA_HOOK_SKIPPED'] = isset($payload['skipped']) ? ((bool)$payload['skipped'] ? '1' : '0') : '';
        $env['ARCHETYPE_SCHEMA_HOOK_FAILED_STATEMENTS'] = (string)($payload['failedStatements'] ?? 0);

        return $env;
    }

    /**
     * @param resource $process
     * @param array{0:resource,1:resource,2:resource} $pipes
     * @return array{stdout:string,stderr:string,stdoutTruncated:bool,stderrTruncated:bool,timedOut:bool}
     */
    private function captureHookOutputPipes($process, array $pipes, int $limitBytes, int $timeoutSeconds): array
    {
        $stdout = '';
        $stderr = '';
        $stdoutTruncated = false;
        $stderrTruncated = false;
        $timedOut = false;
        $deadlineAt = $timeoutSeconds > 0 ? (microtime(true) + $timeoutSeconds) : null;

        @stream_set_blocking($pipes[1], false);
        @stream_set_blocking($pipes[2], false);

        while (true) {
            if (!$timedOut && $deadlineAt !== null && microtime(true) >= $deadlineAt) {
                $timedOut = true;
                $this->terminateHookProcess($process);
            }

            $read = [];
            if (!feof($pipes[1])) {
                $read[] = $pipes[1];
            }
            if (!feof($pipes[2])) {
                $read[] = $pipes[2];
            }
            if ($read === []) {
                break;
            }

            $write = null;
            $except = null;
            $waitSeconds = 1;
            $waitMicros = 0;
            if (!$timedOut && $deadlineAt !== null) {
                $remaining = $deadlineAt - microtime(true);
                if ($remaining <= 0.0) {
                    continue;
                }
                $wait = min(1.0, $remaining);
                $waitSeconds = (int)$wait;
                $waitMicros = (int)(($wait - $waitSeconds) * 1_000_000);
            } elseif ($timedOut) {
                $waitSeconds = 0;
                $waitMicros = 200_000;
            }

            $ready = @stream_select($read, $write, $except, $waitSeconds, $waitMicros);
            if ($ready === false) {
                if ($timedOut) {
                    break;
                }
                break;
            }
            if ($ready === 0) {
                if ($timedOut) {
                    $status = @proc_get_status($process);
                    if (!is_array($status) || empty($status['running'])) {
                        break;
                    }
                }
                continue;
            }

            foreach ($read as $stream) {
                $chunk = fread($stream, 8192);
                if (!is_string($chunk) || $chunk === '') {
                    continue;
                }
                if ($stream === $pipes[1]) {
                    $this->appendHookOutputChunk($stdout, $stdoutTruncated, $chunk, $limitBytes);
                    continue;
                }
                $this->appendHookOutputChunk($stderr, $stderrTruncated, $chunk, $limitBytes);
            }
        }

        fclose($pipes[1]);
        fclose($pipes[2]);

        return [
            'stdout' => $stdout,
            'stderr' => $stderr,
            'stdoutTruncated' => $stdoutTruncated,
            'stderrTruncated' => $stderrTruncated,
            'timedOut' => $timedOut,
        ];
    }

    /**
     * @param resource $process
     */
    private function terminateHookProcess($process): void
    {
        @proc_terminate($process);
        usleep(100_000);
        $status = @proc_get_status($process);
        if (!is_array($status) || empty($status['running'])) {
            return;
        }
        @proc_terminate($process, 9);
    }

    private function appendHookOutputChunk(string &$buffer, bool &$truncated, string $chunk, int $limitBytes): void
    {
        if ($limitBytes <= 0) {
            if ($chunk !== '') {
                $truncated = true;
            }
            return;
        }
        $remaining = $limitBytes - strlen($buffer);
        if ($remaining <= 0) {
            $truncated = true;
            return;
        }
        if (strlen($chunk) <= $remaining) {
            $buffer .= $chunk;
            return;
        }

        $buffer .= substr($chunk, 0, $remaining);
        $truncated = true;
    }

    private function compactHookOutput(string $output, int $limit = 512, bool $truncated = false): string
    {
        $output = trim($output);
        if ($output === '') {
            if ($truncated) {
                return '...';
            }
            return '';
        }
        // Keep hook output single-line to avoid log injection when included in ToolException messages.
        $output = str_replace(["\r", "\n", "\0"], ['\\r', '\\n', '\\0'], $output);
        $output = preg_replace('/[\\x01-\\x08\\x0B\\x0C\\x0E-\\x1F\\x7F]/', '', $output) ?? $output;
        if (!$truncated && strlen($output) <= $limit) {
            return $output;
        }
        if (strlen($output) <= $limit) {
            return $output . '...';
        }
        return substr($output, 0, $limit) . '...';
    }

    /**
     * @return list<string>
     */
    private function schemaMigrationsColumns(Client $client, string $driver, ?string $schema): array
    {
        if ($driver === 'pgsql') {
            $rows = $client->select(
                'SELECT column_name
FROM information_schema.columns
WHERE table_schema = COALESCE(:schema_name, current_schema())
  AND table_name = :table_name',
                [
                    'schema_name' => $schema,
                    'table_name' => 'schema_migrations',
                ]
            );
            return $this->extractColumnNames($rows);
        }

        if ($driver === 'mysql') {
            $schemaName = $schema;
            if ($schemaName === null || $schemaName === '') {
                $dbRows = $client->select('SELECT DATABASE() AS db_name');
                $schemaName = (string)($dbRows[0]['db_name'] ?? '');
            }
            if ($schemaName === '') {
                return [];
            }
            $rows = $client->select(
                'SELECT column_name
FROM information_schema.columns
WHERE table_schema = :schema_name
  AND table_name = :table_name',
                [
                    'schema_name' => $schemaName,
                    'table_name' => 'schema_migrations',
                ]
            );
            return $this->extractColumnNames($rows);
        }

        return [];
    }

    /**
     * @param array<int,array<string,mixed>> $rows
     * @return list<string>
     */
    private function extractColumnNames(array $rows): array
    {
        $columns = [];
        foreach ($rows as $row) {
            $name = strtolower(trim((string)($row['column_name'] ?? '')));
            if ($name === '') {
                continue;
            }
            $columns[] = $name;
        }
        $columns = array_values(array_unique($columns));
        sort($columns, SORT_STRING);
        return $columns;
    }

    private function nullableString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $value = trim((string)$value);
        return $value === '' ? null : $value;
    }

    /**
     * @param mixed $value
     * @return array{mode:string,reasons:list<string>}
     */
    private function normalizeRollbackPolicy(mixed $value, bool $strict = false): array
    {
        if ($value === null) {
            return ['mode' => 'auto', 'reasons' => []];
        }
        if (!is_array($value)) {
            if ($strict) {
                $this->fail('Invalid rollbackPolicy: expected object');
            }
            return ['mode' => 'auto', 'reasons' => []];
        }

        $mode = strtolower((string)($value['mode'] ?? ''));
        if (!in_array($mode, ['auto', 'manual-only'], true)) {
            if ($strict) {
                $this->fail('Invalid rollbackPolicy.mode: expected auto|manual-only');
            }
            $mode = 'auto';
        }

        $rawReasons = $value['reasons'] ?? [];
        if (!is_array($rawReasons)) {
            if ($strict) {
                $this->fail('Invalid rollbackPolicy.reasons: expected list');
            }
            $rawReasons = [];
        }

        $reasons = [];
        foreach ($rawReasons as $reason) {
            if (!is_string($reason)) {
                if ($strict) {
                    $this->fail('Invalid rollbackPolicy.reasons: expected list of strings');
                }
                continue;
            }
            $reason = trim($reason);
            if ($reason === '') {
                continue;
            }
            $reasons[] = $reason;
        }
        $reasons = array_values(array_unique($reasons));

        if ($mode === 'auto' && $reasons !== []) {
            if ($strict) {
                $this->fail('Invalid rollbackPolicy: auto mode must not contain reasons');
            }
            return ['mode' => 'manual-only', 'reasons' => $reasons];
        }
        if ($mode === 'manual-only' && $reasons === []) {
            if ($strict) {
                $this->fail('Invalid rollbackPolicy: manual-only mode requires reasons');
            }
            $reasons = ['Rollback requires manual review.'];
        }

        return [
            'mode' => $mode !== '' ? $mode : 'auto',
            'reasons' => $reasons,
        ];
    }

    /**
     * @param mixed $value
     * @return array{
     *   up:array{
     *     overall:string,
     *     summary:array{safe:int,recheck:int,manual:int},
     *     steps:list<array{index:int,direction:string,level:string,reason:string,statement:string}>
     *   },
     *   down:array{
     *     overall:string,
     *     summary:array{safe:int,recheck:int,manual:int},
     *     steps:list<array{index:int,direction:string,level:string,reason:string,statement:string}>
     *   }
     * }
     */
    private function normalizeRiskPayload(mixed $value): array
    {
        if (!is_array($value)) {
            $this->fail('Invalid risk payload: expected object');
        }

        return [
            'up' => $this->normalizeRiskDirection($value['up'] ?? null, 'up'),
            'down' => $this->normalizeRiskDirection($value['down'] ?? null, 'down'),
        ];
    }

    /**
     * @param mixed $value
     * @return array{
     *   overall:string,
     *   summary:array{safe:int,recheck:int,manual:int},
     *   steps:list<array{index:int,direction:string,level:string,reason:string,statement:string}>
     * }
     */
    private function normalizeRiskDirection(mixed $value, string $direction): array
    {
        if (!is_array($value)) {
            $this->fail("Invalid risk payload for {$direction}: expected object");
        }

        $overall = (string)($value['overall'] ?? '');
        if (!in_array($overall, ['safe', 'recheck', 'manual'], true)) {
            $this->fail("Invalid risk payload for {$direction}: overall must be safe|recheck|manual");
        }

        $summaryRaw = $value['summary'] ?? null;
        if (!is_array($summaryRaw)) {
            $this->fail("Invalid risk payload for {$direction}: summary must be object");
        }
        $safe = (int)($summaryRaw['safe'] ?? -1);
        $recheck = (int)($summaryRaw['recheck'] ?? -1);
        $manual = (int)($summaryRaw['manual'] ?? -1);
        if ($safe < 0 || $recheck < 0 || $manual < 0) {
            $this->fail("Invalid risk payload for {$direction}: summary values must be >= 0");
        }

        $stepsRaw = $value['steps'] ?? null;
        if (!is_array($stepsRaw) || !array_is_list($stepsRaw)) {
            $this->fail("Invalid risk payload for {$direction}: steps must be list");
        }

        $steps = [];
        foreach ($stepsRaw as $step) {
            if (!is_array($step)) {
                $this->fail("Invalid risk payload for {$direction}: step must be object");
            }
            $index = (int)($step['index'] ?? 0);
            $stepDirection = (string)($step['direction'] ?? '');
            $level = (string)($step['level'] ?? '');
            $reason = trim((string)($step['reason'] ?? ''));
            $statement = trim((string)($step['statement'] ?? ''));

            if ($index <= 0) {
                $this->fail("Invalid risk payload for {$direction}: step.index must be > 0");
            }
            if ($stepDirection !== $direction) {
                $this->fail("Invalid risk payload for {$direction}: step.direction mismatch");
            }
            if (!in_array($level, ['safe', 'recheck', 'manual'], true)) {
                $this->fail("Invalid risk payload for {$direction}: step.level must be safe|recheck|manual");
            }
            if ($reason === '' || $statement === '') {
                $this->fail("Invalid risk payload for {$direction}: reason/statement are required");
            }

            $steps[] = [
                'index' => $index,
                'direction' => $stepDirection,
                'level' => $level,
                'reason' => $reason,
                'statement' => $statement,
            ];
        }

        if (count($steps) !== ($safe + $recheck + $manual)) {
            $this->fail("Invalid risk payload for {$direction}: summary does not match steps");
        }

        return [
            'overall' => $overall,
            'summary' => [
                'safe' => $safe,
                'recheck' => $recheck,
                'manual' => $manual,
            ],
            'steps' => $steps,
        ];
    }

    /**
     * @param array{mode:string,reasons:list<string>} $rollbackPolicy
     */
    private function rollbackManualOnlyMessage(array $rollbackPolicy): string
    {
        $reasons = $rollbackPolicy['reasons'];
        if ($reasons === []) {
            return 'manual review required (use --allow-manual to override).';
        }
        return implode(' | ', $reasons) . ' (use --allow-manual to override).';
    }

    /**
     * @param array<string,mixed> $sql
     * @param array<string,mixed> $compatibility
     * @param array{mode:string,reasons:list<string>} $rollbackPolicy
     * @return array{
     *   decision:string,
     *   reasons:list<string>,
     *   compatibility:array{breakingCount:int,warningCount:int,strict:bool},
     *   idempotency:array{idempotent:bool,warnings:list<string>,strict:bool},
     *   manualPolicy:array{
     *     manualCount:int,
     *     allowManual:bool,
     *     manualApproved:bool,
     *     strict:bool,
     *     rollbackMode:string
     *   }
     * }
     */
    private function buildApplyPreflight(
        array $sql,
        array $compatibility,
        array $rollbackPolicy,
        SchemaOptions $options,
        bool $manualAccessGranted,
        bool $manualApproved,
        ?string $manualApprovalError,
        string $direction
    ): array {
        $manual = array_values((array)($sql['manual'] ?? []));
        $idempotent = (bool)($sql['idempotent'] ?? false);
        $idempotencyWarnings = array_values(array_map('strval', (array)($sql['idempotencyWarnings'] ?? [])));
        $breaking = array_values((array)($compatibility['breaking'] ?? []));
        $warnings = array_values((array)($compatibility['warnings'] ?? []));

        $reasons = [];
        if ($options->compatStrict && $breaking !== []) {
            $first = $breaking[0]['message'] ?? 'Breaking compatibility changes detected';
            $count = count($breaking);
            $reasons[] = "Breaking compatibility changes detected ({$count}): {$first}";
        }
        if ($options->idempotentStrict && !$idempotent) {
            $first = $idempotencyWarnings[0] ?? 'non-idempotent statements detected';
            $count = count($idempotencyWarnings);
            $reasons[] = "Non-idempotent SQL diff ({$count}): {$first}";
        }
        if ($options->manualStrict && $manual !== []) {
            $first = $manual[0]['message'] ?? 'manual migration zones detected';
            $count = count($manual);
            $reasons[] = "Manual migration zones detected ({$count}): {$first}";
        }
        if ($options->failOnUnapprovedManual && $manual !== [] && !$manualApproved) {
            if ($manualApprovalError !== null && $manualApprovalError !== '') {
                $reasons[] = $manualApprovalError;
            } elseif ($options->manualApprovalPlan === null || $options->manualApprovalPlan === '') {
                $reasons[] = 'Missing --manual-approval-plan for --fail-on-unapproved-manual';
            } else {
                $reasons[] = 'Manual steps are not approved in plan: ' . $options->manualApprovalPlan;
            }
        }
        if ($direction === 'up' && !$manualAccessGranted && $manual !== []) {
            $first = $manual[0]['message'] ?? 'manual migration zones detected';
            $count = count($manual);
            $reasons[] = "Manual migration zones require explicit --allow-manual ({$count}): {$first}";
        }
        if ($direction === 'down' && !$manualAccessGranted && $rollbackPolicy['mode'] === 'manual-only') {
            $reasons[] = 'Rollback is manual-only: ' . $this->rollbackManualOnlyMessage($rollbackPolicy);
        }

        return [
            'decision' => $reasons === [] ? 'apply' : 'block',
            'reasons' => $reasons,
            'compatibility' => [
                'breakingCount' => count($breaking),
                'warningCount' => count($warnings),
                'strict' => $options->compatStrict,
            ],
            'idempotency' => [
                'idempotent' => $idempotent,
                'warnings' => $idempotencyWarnings,
                'strict' => $options->idempotentStrict,
            ],
            'manualPolicy' => [
                'manualCount' => count($manual),
                'allowManual' => $options->allowManual,
                'manualApproved' => $manualApproved,
                'strict' => $options->manualStrict,
                'rollbackMode' => $rollbackPolicy['mode'],
            ],
        ];
    }

    /**
     * @param array<string,mixed> $fromSnapshot
     * @param array<string,mixed> $toSnapshot
     * @param array<string,mixed> $sql
     * @return array{
     *   required:bool,
     *   verified:bool,
     *   planPath:string,
     *   approvedSteps:int,
     *   totalSteps:int
     * }
     */
    private function verifyManualApprovalForApply(
        array $fromSnapshot,
        array $toSnapshot,
        array $sql,
        SchemaOptions $options
    ): array {
        $planPath = $options->manualApprovalPlan;
        if ($planPath === null || trim($planPath) === '') {
            $this->fail(
                'Missing --manual-approval-plan for --fail-on-unapproved-manual',
                ToolException::EXIT_APPROVAL_BLOCK
            );
        }
        if (!is_file($planPath)) {
            $this->fail('Manual approval plan not found: ' . $planPath, ToolException::EXIT_APPROVAL_BLOCK);
        }

        $plan = $this->loadPlan($planPath, ToolException::EXIT_APPROVAL_BLOCK, ToolException::EXIT_APPROVAL_BLOCK);
        $this->assertPlanConsistency($plan);
        $migration = $plan['migration'] ?? null;
        if (!is_array($migration)) {
            $this->fail('Invalid manual approval plan: missing migration section', ToolException::EXIT_APPROVAL_BLOCK);
        }

        $currentPlan = $this->buildMigrationPlan($fromSnapshot, $toSnapshot, $sql, $options);
        $currentMigration = $currentPlan['migration'] ?? null;
        if (!is_array($currentMigration)) {
            $this->fail(
                'Internal error: failed to build current migration plan for approval verification',
                ToolException::EXIT_APPROVAL_BLOCK
            );
        }
        $this->assertManualApprovalMatchesCurrentDiff($migration, $currentMigration);

        $stepsRaw = $migration['manualSteps'] ?? null;
        if (!is_array($stepsRaw) || !array_is_list($stepsRaw) || $stepsRaw === []) {
            $this->fail(
                'Manual approval plan must contain non-empty migration.manualSteps',
                ToolException::EXIT_APPROVAL_BLOCK
            );
        }
        $currentStepsRaw = $currentMigration['manualSteps'] ?? null;
        if (!is_array($currentStepsRaw) || !array_is_list($currentStepsRaw)) {
            $this->fail(
                'Internal error: failed to build current manual steps for approval verification',
                ToolException::EXIT_APPROVAL_BLOCK
            );
        }
        $this->assertManualApprovalStepsCoverCurrentDiff($stepsRaw, $currentStepsRaw);

        $pending = [];
        $approved = 0;
        foreach ($stepsRaw as $step) {
            if (!is_array($step)) {
                $this->fail(
                    'Invalid manual approval plan: migration.manualSteps entries must be objects',
                    ToolException::EXIT_APPROVAL_BLOCK
                );
            }
            $id = (string)($step['id'] ?? 'unknown');
            $status = strtolower((string)($step['status'] ?? 'pending'));
            if (in_array($status, ['approved', 'done'], true)) {
                $approved++;
                continue;
            }
            $pending[] = $id;
        }

        if ($pending !== []) {
            $this->fail('Manual steps are not approved: ' . implode(', ', $pending), ToolException::EXIT_APPROVAL_BLOCK);
        }

        return [
            'required' => true,
            'verified' => true,
            'planPath' => $planPath,
            'approvedSteps' => $approved,
            'totalSteps' => count($stepsRaw),
        ];
    }

    /**
     * @param list<array<string,mixed>> $planSteps
     * @param list<array<string,mixed>> $currentSteps
     */
    private function assertManualApprovalStepsCoverCurrentDiff(array $planSteps, array $currentSteps): void
    {
        $expectedById = [];
        foreach ($currentSteps as $step) {
            if (!is_array($step)) {
                continue;
            }
            $id = $step['id'] ?? null;
            $type = $step['type'] ?? null;
            if (!is_string($id) || $id === '' || !is_string($type) || $type === '') {
                continue;
            }
            $expectedById[$id] = $type;
        }

        $actualById = [];
        foreach ($planSteps as $step) {
            if (!is_array($step)) {
                continue;
            }
            $id = (string)($step['id'] ?? '');
            $type = (string)($step['type'] ?? '');
            if (isset($actualById[$id])) {
                $this->fail(
                    'Manual approval plan must cover all manual steps: duplicate step id ' . $id,
                    ToolException::EXIT_APPROVAL_BLOCK
                );
            }
            $actualById[$id] = $type;
        }

        if (count($expectedById) !== count($actualById)) {
            $this->fail('Manual approval plan must cover all manual steps', ToolException::EXIT_APPROVAL_BLOCK);
        }
        foreach ($expectedById as $id => $type) {
            if (!isset($actualById[$id]) || $actualById[$id] !== $type) {
                $this->fail(
                    'Manual approval plan must cover all manual steps',
                    ToolException::EXIT_APPROVAL_BLOCK
                );
            }
        }
    }

    /**
     * @param array<string,mixed> $planMigration
     * @param array<string,mixed> $currentMigration
     */
    private function assertManualApprovalMatchesCurrentDiff(array $planMigration, array $currentMigration): void
    {
        $planDriver = (string)($planMigration['driver'] ?? '');
        $currentDriver = (string)($currentMigration['driver'] ?? '');
        if ($planDriver !== $currentDriver) {
            $this->fail(
                'Manual approval plan driver mismatch; regenerate plan for current target',
                ToolException::EXIT_APPROVAL_BLOCK
            );
        }

        $planSchema = (string)($planMigration['schema'] ?? '');
        $currentSchema = (string)($currentMigration['schema'] ?? '');
        if ($planSchema !== $currentSchema) {
            $this->fail(
                'Manual approval plan schema mismatch; regenerate plan for current target',
                ToolException::EXIT_APPROVAL_BLOCK
            );
        }

        $planSignature = $this->manualApprovalSignature($planMigration);
        $currentSignature = $this->manualApprovalSignature($currentMigration);
        if ($planSignature !== $currentSignature) {
            $this->fail(
                'Manual approval plan does not match current schema diff; regenerate plan and approve again',
                ToolException::EXIT_APPROVAL_BLOCK
            );
        }
    }

    /**
     * @param array<string,mixed> $migration
     * @return array{up:list<string>,down:list<string>,manual:mixed,rollbackPolicy:mixed}
     */
    private function manualApprovalSignature(array $migration): array
    {
        $statements = $migration['statements'] ?? null;
        if (!is_array($statements)) {
            $this->fail('Invalid migration payload: missing statements');
        }
        $up = $this->requireStringList($statements['up'] ?? null, 'migration.statements.up');
        $down = $this->requireStringList($statements['down'] ?? null, 'migration.statements.down');
        $manual = $migration['manual'] ?? [];
        if (!is_array($manual)) {
            $this->fail('Invalid migration payload: manual must be array');
        }
        $rollbackPolicy = $this->normalizeRollbackPolicy($migration['rollbackPolicy'] ?? null, true);

        return [
            'up' => $up,
            'down' => $down,
            'manual' => $this->canonicalizeValue($manual),
            'rollbackPolicy' => $this->canonicalizeValue($rollbackPolicy),
        ];
    }

    private function ensureSchemaMigrationsTable(Client $client, string $driver): void
    {
        if ($driver === 'pgsql') {
            $client->update('CREATE TABLE IF NOT EXISTS schema_migrations (
    id BIGSERIAL PRIMARY KEY,
    migration_id VARCHAR(64) NOT NULL,
    direction VARCHAR(8) NOT NULL,
    checksum VARCHAR(64) NULL,
    status VARCHAR(16) NOT NULL DEFAULT \'success\',
    statements_count INT NOT NULL,
    started_at TIMESTAMPTZ NULL,
    finished_at TIMESTAMPTZ NULL,
    error TEXT NULL,
    actor VARCHAR(191) NULL,
    applied_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    UNIQUE (migration_id, direction)
)');
            $client->update('ALTER TABLE schema_migrations ADD COLUMN IF NOT EXISTS checksum VARCHAR(64) NULL');
            $client->update('ALTER TABLE schema_migrations ADD COLUMN IF NOT EXISTS status VARCHAR(16) NOT NULL DEFAULT \'success\'');
            $client->update('ALTER TABLE schema_migrations ADD COLUMN IF NOT EXISTS started_at TIMESTAMPTZ NULL');
            $client->update('ALTER TABLE schema_migrations ADD COLUMN IF NOT EXISTS finished_at TIMESTAMPTZ NULL');
            $client->update('ALTER TABLE schema_migrations ADD COLUMN IF NOT EXISTS error TEXT NULL');
            $client->update('ALTER TABLE schema_migrations ADD COLUMN IF NOT EXISTS actor VARCHAR(191) NULL');
            return;
        }

        if ($driver === 'mysql') {
            $client->update('CREATE TABLE IF NOT EXISTS `schema_migrations` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `migration_id` VARCHAR(64) NOT NULL,
    `direction` VARCHAR(8) NOT NULL,
    `checksum` VARCHAR(64) NULL,
    `status` VARCHAR(16) NOT NULL DEFAULT \'success\',
    `statements_count` INT NOT NULL,
    `started_at` TIMESTAMP NULL DEFAULT NULL,
    `finished_at` TIMESTAMP NULL DEFAULT NULL,
    `error` TEXT NULL,
    `actor` VARCHAR(191) NULL,
    `applied_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_schema_migrations_migration_direction` (`migration_id`, `direction`)
) ENGINE=InnoDB');
            $client->update('ALTER TABLE `schema_migrations` ADD COLUMN IF NOT EXISTS `checksum` VARCHAR(64) NULL');
            $client->update('ALTER TABLE `schema_migrations` ADD COLUMN IF NOT EXISTS `status` VARCHAR(16) NOT NULL DEFAULT \'success\'');
            $client->update('ALTER TABLE `schema_migrations` ADD COLUMN IF NOT EXISTS `started_at` TIMESTAMP NULL DEFAULT NULL');
            $client->update('ALTER TABLE `schema_migrations` ADD COLUMN IF NOT EXISTS `finished_at` TIMESTAMP NULL DEFAULT NULL');
            $client->update('ALTER TABLE `schema_migrations` ADD COLUMN IF NOT EXISTS `error` TEXT NULL');
            $client->update('ALTER TABLE `schema_migrations` ADD COLUMN IF NOT EXISTS `actor` VARCHAR(191) NULL');
            return;
        }
    }

    private function hasSuccessfulSchemaMigration(Client $client, string $migrationId, string $direction): bool
    {
        $rows = $client->select(
            'SELECT status FROM schema_migrations WHERE migration_id = :migration_id AND direction = :direction LIMIT 1',
            [
                'migration_id' => $migrationId,
                'direction' => $direction,
            ]
        );
        if ($rows === []) {
            return false;
        }
        $status = strtolower((string)($rows[0]['status'] ?? 'success'));
        return $status === '' || $status === 'success';
    }

    private function schemaMigrationExists(
        Client $client,
        string $migrationId,
        string $direction
    ): bool
    {
        $rows = $client->select(
            'SELECT 1 AS hit FROM schema_migrations WHERE migration_id = :migration_id AND direction = :direction LIMIT 1',
            [
                'migration_id' => $migrationId,
                'direction' => $direction,
            ]
        );
        return $rows !== [];
    }

    private function upsertSchemaMigration(
        Client $client,
        string $migrationId,
        string $direction,
        int $statementsCount,
        string $status,
        ?string $checksum,
        ?string $actor,
        ?string $startedAt,
        ?string $finishedAt,
        ?string $error
    ): void {
        $exists = $this->schemaMigrationExists($client, $migrationId, $direction);
        $appliedAt = gmdate('Y-m-d H:i:s');
        if ($exists) {
            $client->update(
                'UPDATE schema_migrations
SET checksum = :checksum,
    status = :status,
    statements_count = :statements_count,
    started_at = :started_at,
    finished_at = :finished_at,
    error = :error,
    actor = :actor,
    applied_at = CASE WHEN :status_success = 1 THEN :applied_at ELSE applied_at END
WHERE migration_id = :migration_id AND direction = :direction',
                [
                    'migration_id' => $migrationId,
                    'direction' => $direction,
                    'checksum' => $checksum,
                    'status' => $status,
                    'statements_count' => $statementsCount,
                    'started_at' => $startedAt,
                    'finished_at' => $finishedAt,
                    'error' => $error,
                    'actor' => $actor,
                    'status_success' => $status === 'success' ? 1 : 0,
                    'applied_at' => $appliedAt,
                ]
            );
            return;
        }

        $client->insert(
            'INSERT INTO schema_migrations (
    migration_id,
    direction,
    checksum,
    status,
    statements_count,
    started_at,
    finished_at,
    error,
    actor,
    applied_at
) VALUES (
    :migration_id,
    :direction,
    :checksum,
    :status,
    :statements_count,
    :started_at,
    :finished_at,
    :error,
    :actor,
    :applied_at
)',
            [
                'migration_id' => $migrationId,
                'direction' => $direction,
                'checksum' => $checksum,
                'status' => $status,
                'statements_count' => $statementsCount,
                'started_at' => $startedAt,
                'finished_at' => $finishedAt,
                'error' => $error,
                'actor' => $actor,
                'applied_at' => $appliedAt,
            ]
        );
    }

    /**
     * @param list<string> $statements
     */
    private function buildMigrationId(string $direction, array $statements): string
    {
        return sha1($direction . "\n" . implode(";\n", $statements));
    }

    /**
     * @param array<string,mixed> $fromSnapshot
     * @param array<string,mixed> $toSnapshot
     * @param array<string,mixed> $sql
     * @return array<string,mixed>
     */
    private function buildMigrationPlan(array $fromSnapshot, array $toSnapshot, array $sql, SchemaOptions $options): array
    {
        $up = array_values(array_map('strval', (array)($sql['statements'] ?? [])));
        $down = array_values(array_map('strval', (array)($sql['rollback'] ?? [])));
        $manual = array_values((array)($sql['manual'] ?? []));
        $manualSteps = $this->buildManualSteps($manual);
        $rollbackPolicy = $this->normalizeRollbackPolicy($sql['rollbackPolicy'] ?? null);
        $driver = (string)($toSnapshot['driver'] ?? $fromSnapshot['driver'] ?? '');
        $schema = (string)($toSnapshot['schema'] ?? $fromSnapshot['schema'] ?? '');
        $prev = $options->prev;
        $checksum = $this->planChecksum($driver, $schema, $prev, $up, $down, $manual, $rollbackPolicy);

        return [
            'version' => 1,
            'kind' => 'schema-migration-plan',
            'migration' => [
                'id' => 'm_' . substr($checksum, 0, 12),
                'title' => null,
                'prev' => $prev,
                'checksum' => $checksum,
                'driver' => $driver,
                'schema' => $schema,
                'source' => [
                    'from' => $options->from,
                    'to' => $options->to,
                    'fromMapping' => $options->fromMapping,
                    'toMapping' => $options->toMapping,
                ],
                'statements' => [
                    'up' => $up,
                    'down' => $down,
                ],
                'manual' => $manual,
                'manualSteps' => $manualSteps,
                'rollbackPolicy' => $rollbackPolicy,
                'risk' => $this->normalizeRiskPayload($sql['risk'] ?? null),
                'idempotent' => (bool)($sql['idempotent'] ?? false),
                'idempotencyWarnings' => array_values((array)($sql['idempotencyWarnings'] ?? [])),
                'generatedAt' => gmdate(DATE_ATOM),
                'metadata' => [
                    'tool' => 'archetype',
                    'command' => 'schema plan',
                ],
            ],
        ];
    }

    /**
     * @return array<string,mixed>
     */
    private function loadPlan(
        string $path,
        int $invalidCode = ToolException::EXIT_INVALID_INPUT,
        int $ioCode = ToolException::EXIT_IO,
    ): array
    {
        $maxBytes = $this->maxJsonBytes();
        $json = file_get_contents($path, false, null, 0, $maxBytes + 1);
        if ($json === false) {
            $this->fail('Failed to read plan file: ' . $path, $ioCode);
        }
        if (strlen($json) > $maxBytes) {
            $this->fail(
                sprintf(
                    'Plan JSON is too large (> %d bytes): %s (set ARCHETYPE_SCHEMA_MAX_JSON_BYTES to override)',
                    $maxBytes,
                    $path
                ),
                $invalidCode
            );
        }
        $data = json_decode($json, true);
        if (!is_array($data)) {
            $this->fail('Invalid plan JSON: ' . $path, $invalidCode);
        }
        return $data;
    }

    /**
     * @param array<string,mixed> $plan
     */
    private function assertPlanConsistency(array $plan): void
    {
        $version = $plan['version'] ?? null;
        if ($version !== 1) {
            $this->fail('Invalid plan version: expected 1');
        }
        $kind = (string)($plan['kind'] ?? '');
        if ($kind !== 'schema-migration-plan') {
            $this->fail('Invalid plan kind: expected schema-migration-plan');
        }
        $migration = $plan['migration'] ?? null;
        if (!is_array($migration)) {
            $this->fail('Invalid plan: missing migration section');
        }

        $id = (string)($migration['id'] ?? '');
        $checksum = (string)($migration['checksum'] ?? '');
        if (!preg_match('/^[a-f0-9]{40}$/', $checksum)) {
            $this->fail('Invalid plan checksum: expected sha1');
        }
        if (!preg_match('/^m_[a-f0-9]{12}$/', $id)) {
            $this->fail('Invalid plan id format: expected m_<12 hex>');
        }

        $statements = $migration['statements'] ?? null;
        if (!is_array($statements)) {
            $this->fail('Invalid plan: missing migration.statements');
        }
        $prev = $migration['prev'] ?? null;
        if ($prev !== null && !is_string($prev)) {
            $this->fail('Invalid plan prev: expected string|null');
        }
        if (is_string($prev) && !preg_match('/^m_[a-f0-9]{12}$/', $prev)) {
            $this->fail('Invalid plan prev format: expected m_<12 hex>');
        }
        $up = $this->requireStringList($statements['up'] ?? null, 'migration.statements.up');
        $down = $this->requireStringList($statements['down'] ?? null, 'migration.statements.down');
        $manual = $migration['manual'] ?? [];
        if (!is_array($manual)) {
            $this->fail('Invalid plan: migration.manual must be array');
        }
        $this->assertManualSteps($migration['manualSteps'] ?? null, $manual);
        $rollbackPolicy = $this->normalizeRollbackPolicy($migration['rollbackPolicy'] ?? null, true);
        if (array_key_exists('risk', $migration)) {
            $this->normalizeRiskPayload($migration['risk']);
        }

        $driver = (string)($migration['driver'] ?? '');
        $schema = (string)($migration['schema'] ?? '');
        $expectedChecksum = $this->planChecksum($driver, $schema, $prev, $up, $down, $manual, $rollbackPolicy);
        if ($expectedChecksum !== $checksum) {
            $this->fail(sprintf(
                'Plan checksum mismatch: expected %s, got %s',
                $expectedChecksum,
                $checksum
            ));
        }
        $expectedId = 'm_' . substr($checksum, 0, 12);
        if ($expectedId !== $id) {
            $this->fail(sprintf(
                'Plan id mismatch: expected %s, got %s',
                $expectedId,
                $id
            ));
        }
    }

    /**
     * @param array<int|string,mixed>|null $values
     * @return list<string>
     */
    private function requireStringList(?array $values, string $path): array
    {
        if ($values === null) {
            return [];
        }
        if (!array_is_list($values)) {
            $this->fail("Invalid plan: {$path} must be list");
        }
        $result = [];
        foreach ($values as $value) {
            if (!is_string($value)) {
                $this->fail("Invalid plan: {$path} must contain only strings");
            }
            $result[] = $value;
        }
        return $result;
    }

    /**
     * @param list<string> $up
     * @param list<string> $down
     * @param array<int|string,mixed> $manual
     * @param array{mode:string,reasons:list<string>} $rollbackPolicy
     */
    private function planChecksum(
        string $driver,
        string $schema,
        ?string $prev,
        array $up,
        array $down,
        array $manual,
        array $rollbackPolicy
    ): string
    {
        $payload = [
            'driver' => $driver,
            'schema' => $schema,
            'prev' => $prev,
            'up' => $up,
            'down' => $down,
            'manual' => $this->canonicalizeValue($manual),
            'rollbackPolicy' => $this->canonicalizeValue($rollbackPolicy),
        ];
        $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($json === false) {
            $this->fail('Failed to build migration plan checksum');
        }
        return sha1($json);
    }

    /**
     * @return array{mode:string,verified:bool,filesTotal:int,baseline:string,head:string,length:int}
     */
    private function verifyPlanChain(string $source): array
    {
        $files = $this->collectPlanFiles($source);
        $nodes = [];

        foreach ($files as $file) {
            $plan = $this->loadPlan($file);
            $this->assertPlanConsistency($plan);
            $migration = $plan['migration'] ?? null;
            if (!is_array($migration)) {
                $this->fail('Invalid plan: missing migration section in ' . $file);
            }
            $id = (string)($migration['id'] ?? '');
            $prev = $migration['prev'] ?? null;
            $prevId = is_string($prev) ? $prev : null;

            if (isset($nodes[$id])) {
                $this->fail(sprintf(
                    'Duplicate migration id in chain: %s (%s, %s)',
                    $id,
                    (string)$nodes[$id]['file'],
                    $file
                ));
            }

            $nodes[$id] = [
                'prev' => $prevId,
                'file' => $file,
            ];
        }

        $baselineIds = [];
        foreach ($nodes as $id => $node) {
            if ($node['prev'] === null) {
                $baselineIds[] = (string)$id;
            }
        }
        if (count($baselineIds) !== 1) {
            $this->fail(sprintf(
                'Plan chain must contain exactly one baseline (prev=null), got %d',
                count($baselineIds)
            ));
        }
        $baseline = $baselineIds[0];

        $children = [];
        foreach ($nodes as $id => $node) {
            $prev = $node['prev'];
            if ($prev === null) {
                continue;
            }
            if (!isset($nodes[$prev])) {
                $this->fail(sprintf(
                    'Plan chain has missing prev reference: %s -> %s',
                    (string)$id,
                    $prev
                ));
            }
            $children[$prev] ??= [];
            $children[$prev][] = (string)$id;
        }

        foreach ($children as $parent => $ids) {
            if (count($ids) > 1) {
                sort($ids, SORT_STRING);
                $this->fail(sprintf(
                    'Plan chain branching detected at %s: %s',
                    (string)$parent,
                    implode(', ', $ids)
                ));
            }
        }

        $visited = [];
        $ordered = [];
        $current = $baseline;
        while ($current !== null) {
            if (isset($visited[$current])) {
                $this->fail('Plan chain cycle detected at ' . $current);
            }
            $visited[$current] = true;
            $ordered[] = $current;
            $next = $children[$current][0] ?? null;
            $current = $next;
        }

        if (count($ordered) !== count($nodes)) {
            $unvisited = array_keys(array_diff_key($nodes, $visited));
            sort($unvisited, SORT_STRING);
            $this->fail('Plan chain has gaps/disconnected nodes: ' . implode(', ', array_map('strval', $unvisited)));
        }

        $headIds = [];
        foreach ($nodes as $id => $_node) {
            if (!isset($children[$id])) {
                $headIds[] = (string)$id;
            }
        }
        if (count($headIds) !== 1) {
            $this->fail(sprintf(
                'Plan chain must contain exactly one head, got %d',
                count($headIds)
            ));
        }

        return [
            'mode' => 'verify-chain',
            'verified' => true,
            'filesTotal' => count($files),
            'baseline' => $baseline,
            'head' => $headIds[0],
            'length' => count($ordered),
        ];
    }

    /**
     * @return list<string>
     */
    private function collectPlanFiles(string $source): array
    {
        $source = trim($source);
        if ($source === '') {
            $this->fail('Missing value for --verify-chain');
        }

        $files = [];
        if (is_file($source)) {
            $files[] = $source;
        } elseif (is_dir($source)) {
            $pattern = rtrim($source, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . '*.json';
            $files = glob($pattern) ?: [];
        } else {
            $isGlob = strpbrk($source, '*?[]') !== false;
            if (!$isGlob) {
                $this->fail('Plan chain source not found: ' . $source);
            }
            $files = glob($source) ?: [];
        }

        $files = array_values(array_filter($files, static fn($file): bool => is_string($file) && is_file($file)));
        sort($files, SORT_STRING);

        if ($files === []) {
            $this->fail('No plan files found for --verify-chain: ' . $source);
        }

        return array_values(array_unique($files));
    }

    private function canonicalizeValue(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (array_is_list($value)) {
            $result = [];
            foreach ($value as $item) {
                $result[] = $this->canonicalizeValue($item);
            }
            return $result;
        }
        $result = [];
        $keys = array_keys($value);
        sort($keys, SORT_STRING);
        foreach ($keys as $key) {
            $result[(string)$key] = $this->canonicalizeValue($value[$key]);
        }
        return $result;
    }

    /**
     * @param array<int|string,mixed> $manual
     * @return list<array<string,mixed>>
     */
    private function buildManualSteps(array $manual): array
    {
        $steps = [];
        foreach ($manual as $index => $zone) {
            if (!is_array($zone)) {
                continue;
            }
            $steps[] = $this->buildManualStep((int)$index, $zone);
        }
        return $steps;
    }

    /**
     * @param array<string,mixed> $zone
     * @return array<string,mixed>
     */
    private function buildManualStep(int $index, array $zone): array
    {
        $type = (string)($zone['type'] ?? 'manual');
        $table = (string)($zone['table'] ?? '');
        $column = (string)($zone['column'] ?? '');
        $title = match ($type) {
            'rename_table_candidate' => 'Confirm table rename candidate',
            'rename_column_candidate' => 'Confirm column rename candidate',
            'data_migration_required' => 'Prepare explicit data migration',
            'backfill_required' => 'Backfill required before apply',
            'destructive_drop_table' => 'Review destructive table drop',
            'destructive_drop_column' => 'Review destructive column drop',
            default => 'Manual migration review required',
        };

        $checklist = [];
        if ($type === 'rename_table_candidate') {
            $checklist[] = 'Confirm whether add+drop table operations represent a rename.';
            $checklist[] = 'Prepare explicit RENAME TABLE migration script for production.';
            $checklist[] = 'Run data integrity checks before and after apply.';
        } elseif ($type === 'rename_column_candidate') {
            $checklist[] = $table !== ''
                ? "Confirm whether add+drop columns in {$table} represent a rename."
                : 'Confirm whether add+drop columns represent a rename.';
            $addedRaw = $zone['added'] ?? null;
            $droppedRaw = $zone['dropped'] ?? null;
            $added = is_array($addedRaw) ? $this->requireStringList($addedRaw, 'migration.manual[].added') : [];
            $dropped = is_array($droppedRaw) ? $this->requireStringList($droppedRaw, 'migration.manual[].dropped') : [];
            if ($added !== []) {
                $checklist[] = 'Added columns: ' . implode(', ', $added) . '.';
            }
            if ($dropped !== []) {
                $checklist[] = 'Dropped columns: ' . implode(', ', $dropped) . '.';
            }
            $checklist[] = 'Prepare explicit rename/backfill SQL and verification query.';
        } elseif ($type === 'data_migration_required') {
            $target = $table !== '' && $column !== '' ? "{$table}.{$column}" : 'target column';
            $checklist[] = "Define data migration strategy for {$target}.";
            $checklist[] = 'Prepare backfill script and rollback path.';
            $checklist[] = 'Validate converted values with sampling query.';
        } elseif ($type === 'backfill_required') {
            $target = $table !== '' && $column !== '' ? "{$table}.{$column}" : 'target column';
            $checklist[] = "Backfill NULL values in {$target} before NOT NULL apply.";
            $checklist[] = 'Add validation query to ensure no NULL rows remain.';
            $checklist[] = 'Apply NOT NULL change only after successful validation.';
        } elseif ($type === 'destructive_drop_table') {
            $target = $table !== '' ? $table : 'target table';
            $checklist[] = "Confirm retention policy for {$target} data.";
            $checklist[] = 'Create backup/snapshot before destructive step.';
            $checklist[] = 'Schedule maintenance window and stakeholder approval.';
        } elseif ($type === 'destructive_drop_column') {
            $target = $table !== '' && $column !== '' ? "{$table}.{$column}" : 'target column';
            $checklist[] = "Confirm retention policy for {$target} data.";
            $checklist[] = 'Archive or migrate required data before drop.';
            $checklist[] = 'Run post-deploy query to validate dependent code paths.';
        } else {
            $checklist[] = 'Review manual migration zone and approve execution plan.';
            $checklist[] = 'Prepare explicit SQL script and rollback notes.';
            $checklist[] = 'Record verification evidence in release checklist.';
        }

        $context = [];
        if ($table !== '') {
            $context['table'] = $table;
        }
        if ($column !== '') {
            $context['column'] = $column;
        }
        if (isset($zone['added']) && is_array($zone['added']) && array_is_list($zone['added'])) {
            $context['added'] = array_values(array_map('strval', $zone['added']));
        }
        if (isset($zone['dropped']) && is_array($zone['dropped']) && array_is_list($zone['dropped'])) {
            $context['dropped'] = array_values(array_map('strval', $zone['dropped']));
        }

        return [
            'id' => sprintf('manual_%03d', $index + 1),
            'type' => $type,
            'title' => $title,
            'status' => 'pending',
            'checklist' => $checklist,
            'context' => $context,
            'sourceMessage' => (string)($zone['message'] ?? ''),
        ];
    }

    /**
     * @param mixed $steps
     * @param array<int|string,mixed> $manual
     */
    private function assertManualSteps(mixed $steps, array $manual): void
    {
        if ($steps === null) {
            return;
        }
        if (!is_array($steps) || !array_is_list($steps)) {
            $this->fail('Invalid plan: migration.manualSteps must be list');
        }

        $manualTypes = [];
        foreach ($manual as $zone) {
            if (!is_array($zone)) {
                continue;
            }
            $type = $zone['type'] ?? null;
            if (is_string($type) && $type !== '') {
                $manualTypes[$type] = true;
            }
        }

        foreach ($steps as $step) {
            if (!is_array($step)) {
                $this->fail('Invalid plan: migration.manualSteps entries must be objects');
            }
            $id = $step['id'] ?? null;
            if (!is_string($id) || !preg_match('/^manual_[0-9]{3,}$/', $id)) {
                $this->fail('Invalid plan: migration.manualSteps[].id must match manual_<nnn>');
            }
            $type = $step['type'] ?? null;
            if (!is_string($type) || $type === '') {
                $this->fail('Invalid plan: migration.manualSteps[].type must be non-empty string');
            }
            if ($manualTypes !== [] && !isset($manualTypes[$type])) {
                $this->fail('Invalid plan: migration.manualSteps[].type not found in migration.manual');
            }
            $title = $step['title'] ?? null;
            if (!is_string($title) || $title === '') {
                $this->fail('Invalid plan: migration.manualSteps[].title must be non-empty string');
            }
            $status = $step['status'] ?? null;
            if (!is_string($status) || !in_array($status, ['pending', 'approved', 'done'], true)) {
                $this->fail('Invalid plan: migration.manualSteps[].status must be pending|approved|done');
            }
            $checklist = $step['checklist'] ?? null;
            if (!is_array($checklist) || !array_is_list($checklist)) {
                $this->fail('Invalid plan: migration.manualSteps[].checklist must be list');
            }
            foreach ($checklist as $item) {
                if (!is_string($item) || trim($item) === '') {
                    $this->fail('Invalid plan: migration.manualSteps[].checklist items must be non-empty strings');
                }
            }
            if (($step['sourceMessage'] ?? null) !== null && !is_string($step['sourceMessage'])) {
                $this->fail('Invalid plan: migration.manualSteps[].sourceMessage must be string');
            }
            $context = $step['context'] ?? [];
            if (!is_array($context)) {
                $this->fail('Invalid plan: migration.manualSteps[].context must be object');
            }
        }
    }

    private function loadSnapshot(string $source, SchemaOptions $options): array
    {
        if ($source === 'db') {
            $client = $this->connectDb($options->db);
            $exporter = new SchemaExporter();
            return $exporter->export($client, $options->schema);
        }
        if (!is_file($source)) {
            $this->fail("Snapshot file not found: {$source}", ToolException::EXIT_INVALID_INPUT);
        }
        $maxBytes = $this->maxJsonBytes();
        $json = file_get_contents($source, false, null, 0, $maxBytes + 1);
        if ($json === false) {
            $this->fail("Failed to read snapshot: {$source}", ToolException::EXIT_IO);
        }
        if (strlen($json) > $maxBytes) {
            $this->fail(
                sprintf(
                    'Snapshot JSON is too large (> %d bytes): %s (set ARCHETYPE_SCHEMA_MAX_JSON_BYTES to override)',
                    $maxBytes,
                    $source
                ),
                ToolException::EXIT_INVALID_INPUT
            );
        }
        $data = json_decode($json, true);
        if (!is_array($data)) {
            $this->fail("Invalid snapshot JSON: {$source}", ToolException::EXIT_INVALID_INPUT);
        }
        return $data;
    }

    /**
     * @return array{driver:string, schema:string, tables:array<string,mixed>}
     */
    private function loadMappingSnapshot(string $dir): array
    {
        $files = $this->discoverMappingXmlFiles($dir);
        if ($files === []) {
            $this->fail("No XML files found in mapping directory: {$dir}", ToolException::EXIT_INVALID_INPUT);
        }
        $parser = new MapperXmlParser();
        $schemas = [];
        foreach ($files as $path) {
            $parser->parseFile($path);
            $schema = $parser->getLastSchemaIr();
            if (!$schema->isEmpty()) {
                $schemas[] = $schema;
            }
        }
        return (new MappingSchemaExtractor())->extract($schemas);
    }

    /**
     * @return list<string>
     */
    private function discoverMappingXmlFiles(string $dir): array
    {
        $root = realpath($dir);
        if ($root === false || !is_dir($root)) {
            $this->fail("Mapping directory not found: {$dir}", ToolException::EXIT_INVALID_INPUT);
        }
        $prefix = $root . \DIRECTORY_SEPARATOR;
        $files = [];
        $iter = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iter as $file) {
            if ($file->isFile() && strtolower($file->getExtension()) === 'xml') {
                $path = (string) $file->getPathname();
                $real = realpath($path);
                if ($real === false || !is_file($real)) {
                    $this->fail('Failed to resolve mapping XML file: ' . $path, ToolException::EXIT_IO);
                }
                if ($real !== $root && !str_starts_with($real, $prefix)) {
                    $this->fail('Mapping XML escapes input root via symlink: ' . $path, ToolException::EXIT_INVALID_INPUT);
                }
                $files[] = $real;
            }
        }
        $files = array_values(array_unique($files));
        sort($files, \SORT_STRING);
        return $files;
    }

    private function connectDb(?string $driver): PdoClient
    {
        $registry = new ClientRegistry();
        $driver = $driver ?: $this->inferDriver();
        if ($driver === null) {
            $this->fail('Unable to infer DB driver. Provide --db pg|mysql and env.');
        }

        if ($driver === 'pg') {
            $params = $this->envParams('PG');
            $registry->registerPdoPg('default', $params);
            return $registry->get('default');
        }
        if ($driver === 'mysql') {
            $params = $this->envParams('MYSQL');
            $registry->registerPdoMy('default', $params);
            return $registry->get('default');
        }
        $this->fail('Unsupported --db value: ' . $driver);
    }

    private function dbAliasFromDriver(string $driver): ?string
    {
        if ($driver === 'pgsql') {
            return 'pg';
        }
        if ($driver === 'mysql') {
            return 'mysql';
        }
        return null;
    }

    private function inferDriver(): ?string
    {
        if ($this->envPresent('PG')) {
            return 'pg';
        }
        if ($this->envPresent('MYSQL')) {
            return 'mysql';
        }
        return null;
    }

    private function envPresent(string $kind): bool
    {
        if ($kind === 'PG') {
            return (bool)$this->envValue('PG', 'HOST') && (bool)$this->envValue('PG', 'DB') && (bool)$this->envValue('PG', 'USER');
        }
        if ($kind === 'MYSQL') {
            return ((bool)$this->envValue('MYSQL', 'HOST') || (bool)$this->envValue('MYSQL', 'SOCKET'))
                && (bool)$this->envValue('MYSQL', 'DB')
                && (bool)$this->envValue('MYSQL', 'USER');
        }
        return false;
    }

    private function envValue(string $kind, string $name): ?string
    {
        $schema = getenv("ARCHETYPE_SCHEMA_{$kind}_{$name}");
        if ($schema !== false && $schema !== '') {
            return $schema;
        }
        $test = getenv("ARCHETYPE_TEST_{$kind}_{$name}");
        if ($test !== false && $test !== '') {
            return $test;
        }
        return null;
    }

    private function maxJsonBytes(): int
    {
        $raw = getenv('ARCHETYPE_SCHEMA_MAX_JSON_BYTES');
        if ($raw === false) {
            return self::DEFAULT_MAX_JSON_BYTES;
        }
        $raw = trim((string)$raw);
        if ($raw === '') {
            return self::DEFAULT_MAX_JSON_BYTES;
        }
        if (preg_match('/^\\d+$/', $raw) !== 1) {
            return self::DEFAULT_MAX_JSON_BYTES;
        }
        $value = (int)$raw;
        if ($value <= 0) {
            return self::DEFAULT_MAX_JSON_BYTES;
        }
        return $value;
    }

    /**
     * @return array<string, mixed>
     */
    private function envParams(string $kind): array
    {
        if ($kind === 'PG') {
            $host = $this->envValue('PG', 'HOST');
            $db = $this->envValue('PG', 'DB');
            $user = $this->envValue('PG', 'USER');
            if (!$host || !$db || !$user) {
                $this->fail('Missing Postgres env.');
            }
            $params = [
                'host' => $host,
                'dbname' => $db,
                'username' => $user,
                'password' => (string)($this->envValue('PG', 'PASS') ?? ''),
                'connection_name' => 'default',
            ];
            $port = $this->envValue('PG', 'PORT');
            if ($port) {
                $params['port'] = (int)$port;
            }
            $sslmode = $this->envValue('PG', 'SSLMODE');
            if ($sslmode) {
                $params['sslmode'] = $sslmode;
            }
            return $params;
        }

        $host = $this->envValue('MYSQL', 'HOST');
        $socket = $this->envValue('MYSQL', 'SOCKET');
        $db = $this->envValue('MYSQL', 'DB');
        $user = $this->envValue('MYSQL', 'USER');
        if ((!$host && !$socket) || !$db || !$user) {
            $this->fail('Missing MySQL env.');
        }
        $params = [
            'dbname' => $db,
            'username' => $user,
            'password' => (string)($this->envValue('MYSQL', 'PASS') ?? ''),
            'connection_name' => 'default',
        ];
        if ($socket) {
            $params['unix_socket'] = $socket;
        } else {
            $params['host'] = $host;
            $port = $this->envValue('MYSQL', 'PORT');
            if ($port) {
                $params['port'] = (int)$port;
            }
        }
        $charset = $this->envValue('MYSQL', 'CHARSET');
        if ($charset) {
            $params['charset'] = $charset;
        }
        return $params;
    }

    /**
     * @param array<string,mixed> $payload
     */
    private function writeJsonArtifact(string $path, array $payload, bool $pretty): string
    {
        $flags = JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;
        if ($pretty) {
            $flags |= JSON_PRETTY_PRINT;
        }
        $json = json_encode($payload, $flags);
        if ($json === false) {
            $this->fail('Failed to encode JSON artifact: ' . $path, ToolException::EXIT_IO);
        }
        if (file_put_contents($path, $json . PHP_EOL) === false) {
            $this->fail('Failed to write JSON artifact: ' . $path, ToolException::EXIT_IO);
        }
        return $path;
    }

    private function fail(string $message, int $code = ToolException::EXIT_GENERIC): never
    {
        throw new ToolException($message, $code);
    }
}
