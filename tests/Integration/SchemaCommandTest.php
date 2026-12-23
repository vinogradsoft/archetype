<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Cli\SchemaCommand;
use Archetype\Cli\SeedCommand;
use Archetype\Tool\SchemaOptions;
use Archetype\Tool\SchemaTool;
use Archetype\Tool\ToolException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class SchemaCommandTest extends TestCase
{
    private string $root;
    private string $from;
    private string $to;
    private SchemaTool $tool;
    private CommandTester $command;
    private array $environment = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir() . '/schema-command-' . bin2hex(random_bytes(6));
        mkdir($this->root);
        $this->from = $this->root . '/before.json';
        $this->to = $this->root . '/after.json';
        file_put_contents($this->from, '{"driver":"pgsql","tables":{}}');
        file_put_contents($this->to, '{"driver":"pgsql","tables":{"notes":{"columns":{"id":{"type":"int","nullable":false}},"primaryKey":["id"]}}}');
        $this->tool = new SchemaTool();
        $this->command = new CommandTester(new SchemaCommand());

        // Make any accidental connection fail, even in a checkout with test credentials.
        foreach (['SCHEMA_PG_DB', 'SCHEMA_PG_HOST', 'SCHEMA_PG_USER', 'SCHEMA_PG_PASS', 'TEST_PG_DB',
            'SCHEMA_MYSQL_DB', 'TEST_MYSQL_DB', 'SCHEMA_MAX_JSON_BYTES'] as $key) {
            $name = 'ARCHETYPE_' . $key;
            $this->environment[$name] = getenv($name);
            putenv($name);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->environment as $name => $value) {
            putenv($value === false ? $name : "{$name}={$value}");
        }
        foreach (glob($this->root . '/*') as $path) {
            unlink($path);
        }
        rmdir($this->root);
        parent::tearDown();
    }

    public function testOfflineDiffPlanAndVerificationShareTheSameSql(): void
    {
        $args = ['--from' => $this->from, '--to' => $this->to];
        $diff = $this->tool->execute(new SchemaOptions('diff', from: $this->from, to: $this->to, sql: true));
        $sql = $diff->sqlDiff;
        self::assertSame(['CREATE TABLE IF NOT EXISTS "notes" ("id" int NOT NULL, PRIMARY KEY ("id"))'], $sql['up']['statements']);
        self::assertSame(['DROP TABLE IF EXISTS "notes"'], $sql['down']['statements']);
        self::assertSame($sql, $this->json(['action' => 'diff', '--sql' => true] + $args));
        self::assertSame(0, $this->command->execute(['action' => 'diff', '--sql' => true, '--show-rollback' => true] + $args));
        self::assertStringContainsString($sql['up']['statements'][0] . ";\n-- ROLLBACK\n-- RISK DOWN: manual", $this->command->getDisplay(true));
        self::assertStringContainsString('-- MANUAL [destructive_drop_table]', $this->command->getDisplay());
        self::assertStringEndsWith($sql['down']['statements'][0] . ";\n", $this->command->getDisplay(true));

        $plan = $this->root . '/plan.json';
        $payload = $this->json(['action' => 'plan', '--out' => $plan, '--pretty' => true] + $args);
        self::assertSame(['mode' => 'generate', 'verified' => false], $payload['planInfo']);
        $migration = $payload['plan']['migration'];
        self::assertSame('m_6b2638bff06a', $migration['id']);
        self::assertSame('6b2638bff06a99071bf29b6cfc3e98691f53608d', $migration['checksum']);
        self::assertSame('create_table', $migration['up']['risk']['steps'][0]['operation']);
        self::assertSame('drop_table', $migration['down']['risk']['steps'][0]['operation']);
        foreach (['up', 'down'] as $direction) {
            $details = $migration[$direction];
            unset($details['manualSteps']);
            self::assertSame($sql[$direction], $details);
        }
        $bytes = file_get_contents($plan);
        self::assertSame(json_encode($payload['plan'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL, $bytes);
        $verified = $this->tool->execute(new SchemaOptions('plan', out: $plan, from: $this->from, to: $this->to, verify: true));
        self::assertSame($payload['plan'], $verified->plan);
        self::assertSame(['mode' => 'verify', 'verified' => true, 'expectedId' => $migration['id'], 'expectedChecksum' => $migration['checksum']], $verified->planInfo);
        self::assertSame(['planInfo' => $verified->planInfo, 'plan' => $verified->plan],
            $this->json(['action' => 'plan', '--out' => $plan, '--verify' => true] + $args));
        self::assertSame($bytes, file_get_contents($plan));
        self::assertSame(['after.json', 'before.json', 'plan.json'], $this->files());

        $changed = $payload['plan'];
        $changed['migration']['checksum'] = str_repeat('0', 40);
        file_put_contents($plan, json_encode($changed));
        $this->assertFailure(
            new SchemaOptions('plan', out: $plan, from: $this->from, to: $this->to, verify: true),
            ['--out' => $plan, '--verify' => true] + $args,
            1,
            'Plan checksum mismatch: expected ' . $migration['checksum'] . ', got ' . str_repeat('0', 40),
        );
        self::assertSame(json_encode($changed), file_get_contents($plan));
    }

    public function testEmptyDiffAndApplyDoNotNeedAConnection(): void
    {
        $args = ['--from' => $this->from, '--to' => $this->from];
        $diff = $this->tool->execute(new SchemaOptions('diff', from: $this->from, to: $this->from));
        self::assertSame(['changes' => [], 'details' => []], $diff->diff);
        self::assertSame($diff->diff + ['compatibility' => $diff->compatibility], $this->json(['action' => 'diff'] + $args));
        self::assertSame(0, $this->command->execute(['action' => 'diff'] + $args));
        self::assertSame("No changes\n", $this->command->getDisplay(true));
        $apply = $this->tool->execute(new SchemaOptions('apply', from: $this->from, to: $this->from));
        self::assertTrue($apply->skipped);
        self::assertFalse($apply->applied);
        self::assertSame(0, $apply->executedStatements);
        self::assertSame(['sqlDiff' => $apply->sqlDiff, 'apply' => $apply->applyInfo], $this->json(['action' => 'apply'] + $args));
        self::assertSame(0, $this->command->execute(['action' => 'apply'] + $args));
        self::assertStringContainsString('No statements to apply (up).', $this->command->getDisplay());
        self::assertStringNotContainsString('already applied', $this->command->getDisplay());
        self::assertSame(['after.json', 'before.json'], $this->files());
    }

    public function testAnExplicitApprovalFileIsAlwaysCheckedBeforeHooksOrSql(): void
    {
        $plan = $this->root . '/plan.json';
        $this->tool->execute(new SchemaOptions('plan', out: $plan, from: $this->from, to: $this->to));
        $options = ['from' => $this->from, 'to' => $this->to, 'manualApprovalPlan' => $plan, 'preHooks' => ['missing']];
        $args = ['--from' => $this->from, '--to' => $this->to, '--manual-approval-plan' => $plan, '--pre-hook' => ['missing']];
        $this->assertFailure(new SchemaOptions('apply', ...$options, schema: 'other'),
            ['--schema' => 'other'] + $args, 24, 'Manual approval plan schema mismatch; regenerate plan for current target');
        file_put_contents($plan, '{"version":1}');
        $this->assertFailure(new SchemaOptions('apply', ...$options, failOnUnapprovedManual: true),
            ['--fail-on-unapproved-manual' => true] + $args, 24, 'Invalid plan version: expected 2. Regenerate the plan chain and review up and down separately.');
    }

    public function testRollbackReportsAndAuthorizesOnlyTheSelectedSteps(): void
    {
        $args = ['--from' => $this->from, '--to' => $this->to];
        $plan = $this->root . '/plan.json';
        $report = $this->root . '/report.json';
        $document = $this->json(['action' => 'plan', '--out' => $plan, '--manual-strict' => true] + $args)['plan'];
        $options = ['action' => 'apply', '--rollback' => true, '--report-out' => $report] + $args;
        $preview = $this->json(['--preflight-only' => true, '--compat-strict' => true] + $options);
        self::assertSame('block', $preview['apply']['preflight']['decision']);
        self::assertSame('down', $preview['apply']['direction']);
        self::assertSame('manual', $preview['apply']['preflight']['risk']);
        self::assertSame($document['migration']['down']['statements'], $preview['sqlDiff']['down']['statements']);
        $before = file_get_contents($report);
        unset($preview['reportPath']);
        self::assertSame($preview, json_decode($before, true, flags: JSON_THROW_ON_ERROR));
        $approval = ['--fail-on-unapproved-manual' => true, '--manual-approval-plan' => $plan];
        foreach ([
            20 => ['--compat-strict' => true], 21 => ['--manual-strict' => true],
            23 => [], 24 => $approval,
        ] as $code => $flags) {
            self::assertSame($code, $this->command->execute(['--json' => true] + $flags + $options));
            $failure = json_decode($this->command->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame($code, $failure['error']['code']);
            self::assertSame($before, file_get_contents($report));
        }
        $document['migration']['down']['manualSteps'][0]['status'] = 'approved';
        file_put_contents($plan, json_encode($document, JSON_THROW_ON_ERROR));
        self::assertSame(0, $this->command->execute(['--dry-run' => true, '--show-rollback' => true] + $options + $approval));
        $output = $this->command->getDisplay();
        self::assertStringContainsString('-- RISK DOWN: manual', $output);
        self::assertStringContainsString('-- BREAKING: Table dropped: notes', $output);
        self::assertStringContainsString('-- MANUAL [destructive_drop_table]', $output);
        self::assertStringNotContainsString('CREATE TABLE', $output);
        self::assertStringNotContainsString('-- RISK UP', $output);
        self::assertSame(1, substr_count($output, 'DROP TABLE IF EXISTS "notes";'));
        $info = json_decode(file_get_contents($report), true, flags: JSON_THROW_ON_ERROR)['apply'];
        self::assertSame('apply', $info['preflight']['decision']);
        self::assertTrue($info['manualApproval']['verified']);
        self::assertFalse($info['historyRecorded']);
    }

    public function testTemporaryConstraintChangesCannotWriteToTheHistoryTable(): void
    {
        $before = ['driver' => 'pgsql', 'tables' => [
            'users' => ['columns' => ['id' => ['type' => 'int', 'nullable' => false]], 'primaryKey' => ['id']],
            'schema_migrations' => [
                'columns' => ['actor' => ['type' => 'int', 'nullable' => true]],
                'foreignKeys' => ['actor_fk' => ['columns' => ['actor'], 'refTable' => 'users', 'refColumns' => ['id']]],
            ],
        ]];
        $after = $before;
        $after['tables']['users']['columns']['id']['type'] = 'bigint';
        file_put_contents($this->from, json_encode($before, JSON_THROW_ON_ERROR));
        file_put_contents($this->to, json_encode($after, JSON_THROW_ON_ERROR));
        foreach ([false, true] as $rollback) {
            $args = ['action' => 'apply', '--from' => $this->from, '--to' => $this->to,
                '--rollback' => $rollback, '--allow-manual' => true, '--force' => true];
            $report = $this->json(['--preflight-only' => true] + $args);
            self::assertSame('block', $report['apply']['preflight']['decision']);
            self::assertStringContainsString('schema_migrations', $report['apply']['preflight']['reasons'][0]);
            self::assertSame(2, $this->command->execute(['--pre-hook' => ['missing']] + $args));
        }
    }

    public function testEmptyApprovalPathCannotSilentlyDisableVerification(): void
    {
        $this->assertFailure(
            new SchemaOptions('apply', from: $this->from, to: $this->to, dryRun: true, manualApprovalPlan: ''),
            ['--from' => $this->from, '--to' => $this->to, '--dry-run' => true, '--manual-approval-plan' => ''],
            24, 'Missing value for --manual-approval-plan'
        );
    }

    public function testEmptyVerifyChainCannotFallBackToWritingAPlan(): void
    {
        $path = $this->root . '/existing.json';
        file_put_contents($path, 'preserve');
        $this->assertFailure(
            new SchemaOptions('plan', out: $path, from: $this->from, to: $this->to, verifyChain: ''),
            ['--from' => $this->from, '--to' => $this->to, '--out' => $path, '--verify-chain' => ''],
            1, 'Missing value for --verify-chain'
        );
        self::assertSame('preserve', file_get_contents($path));
    }

    /** @dataProvider historyChanges */
    public function testApplyCannotReplaceItsOwnHistory(string $driver, string $name, bool $rollback, bool $alter): void
    {
        $history = ['columns' => ['id' => ['type' => 'int', 'nullable' => false]]];
        $stored = ['driver' => $driver, 'tables' => [$name => $history]];
        $target = ['driver' => $driver, 'tables' => []];
        if ($alter) {
            $history['columns']['extra'] = ['type' => 'int', 'nullable' => true];
            $target['tables'][$name] = $history;
        }
        file_put_contents($this->from, json_encode($rollback ? $target : $stored, JSON_THROW_ON_ERROR));
        file_put_contents($this->to, json_encode($rollback ? $stored : $target, JSON_THROW_ON_ERROR));
        $args = ['--from' => $this->from, '--to' => $this->to, '--force' => true, '--allow-manual' => true, '--rollback' => $rollback];
        $plan = $this->json(['action' => 'plan', '--from' => $this->from, '--to' => $this->to]);
        $statements = $plan['plan']['migration'][$rollback ? 'down' : 'up']['statements'];
        self::assertStringContainsString($name, $statements[0]);
        $preview = $this->json(['action' => 'apply', '--preflight-only' => true] + $args);
        self::assertSame('block', $preview['apply']['preflight']['decision']);
        self::assertSame(0, $preview['apply']['policy']['attempts']);
        $this->assertFailure(new SchemaOptions('apply', from: $this->from, to: $this->to, force: true,
            allowManual: true, rollback: $rollback, preHooks: ['missing']),
            ['--pre-hook' => ['missing']] + $args, 2, 'Schema apply cannot change its own schema_migrations table.');
    }

    public static function historyChanges(): iterable
    {
        yield 'drop' => ['pgsql', 'schema_migrations', false, false];
        yield 'drop on rollback' => ['mysql', 'schema_migrations', true, false];
        yield 'alter' => ['pgsql', 'schema_migrations', false, true];
        yield 'case insensitive server' => ['mysql', 'Schema_Migrations', false, true];
    }

    public function testApplicationColumnsAndDistinctPostgresNamesAreNotHistoryTables(): void
    {
        $table = ['columns' => ['schema_migrations' => ['type' => 'int', 'nullable' => true]]];
        $snapshot = ['driver' => 'pgsql', 'tables' => ['Schema_Migrations' => $table, 'events' => $table]];
        file_put_contents($this->to, json_encode($snapshot, JSON_THROW_ON_ERROR));
        $result = $this->tool->execute(new SchemaOptions('apply', from: $this->from, to: $this->to, dryRun: true));
        self::assertSame('apply', $result->applyInfo['preflight']['decision']);
        self::assertSame(2, $result->executedStatements);

        $snapshot['tables']['schema_migrations'] = $table;
        file_put_contents($this->to, json_encode($snapshot, JSON_THROW_ON_ERROR));
        file_put_contents($this->from, json_encode(['driver' => 'pgsql', 'tables' => ['schema_migrations' => $table]], JSON_THROW_ON_ERROR));
        $result = $this->tool->execute(new SchemaOptions('apply', from: $this->from, to: $this->to, dryRun: true));
        self::assertSame(2, $result->executedStatements);
    }

    public function testDryRunPreservesHookOrderPayloadAndReportWithoutSql(): void
    {
        $hook = $this->root . '/hook';
        $report = $this->root . '/report.json';
        file_put_contents($hook, <<<'SH'
#!/bin/sh
printf '%s\n' "$ARCHETYPE_SCHEMA_HOOK_STAGE" >> "$0.log"
cat
SH);
        chmod($hook, 0700);
        $options = new SchemaOptions('apply', from: $this->from, to: $this->to, dryRun: true, actor: 'tester',
            preHooks: [$hook], postHooks: [$hook], reportOut: $report);
        $result = $this->tool->execute($options);
        $info = $result->applyInfo;
        self::assertSame('3867ee99018577e653cee0c4c30f57926ca53dad', $info['migrationId']);
        self::assertSame('dry-run', $info['mode']);
        self::assertSame(0, $info['policy']['attempts']);
        self::assertFalse($info['historyRecorded']);
        self::assertSame(['sqlDiff' => $result->sqlDiff, 'apply' => $info], json_decode(file_get_contents($report), true));
        $pre = ['action' => 'apply', 'stage' => 'pre', 'direction' => 'up', 'mode' => 'dry-run',
            'migrationId' => $info['migrationId'], 'statementsTotal' => 1, 'manualCount' => 0, 'idempotent' => true, 'forced' => false];
        $post = ['stage' => 'post'] + $pre + ['applied' => false, 'skipped' => false, 'historyRecorded' => false, 'failedStatements' => 0];
        self::assertSame($pre, json_decode($info['hooks']['pre'][0]['stdout'], true));
        self::assertSame(array_replace($pre, $post), json_decode($info['hooks']['post'][0]['stdout'], true));

        $cli = $this->json(['action' => 'apply', '--from' => $this->from, '--to' => $this->to, '--dry-run' => true,
            '--actor' => 'tester', '--pre-hook' => [$hook], '--post-hook' => [$hook], '--report-out' => $report]);
        self::assertSame($report, $cli['reportPath']);
        unset($cli['reportPath']);
        self::assertSame($cli, json_decode(file_get_contents($report), true));
        foreach (['pre', 'post'] as $stage) {
            unset($info['hooks'][$stage][0]['durationMs'], $cli['apply']['hooks'][$stage][0]['durationMs']);
        }
        self::assertSame(['sqlDiff' => $result->sqlDiff, 'apply' => $info], $cli);
        self::assertSame("pre\npost\npre\npost\n", file_get_contents($hook . '.log'));
        self::assertSame(['after.json', 'before.json', 'hook', 'hook.log', 'report.json'], $this->files());
    }

    public function testErrorsKeepValidationOrderAndNeverReplaceInputs(): void
    {
        $before = file_get_contents($this->from);
        $after = file_get_contents($this->to);
        $this->assertFailure(new SchemaOptions('export'), [], 1, 'Missing --out for export');
        $this->assertFailure(new SchemaOptions('status', db: 'pg'), ['--db' => 'pg'], 1, 'Missing Postgres env.');
        $this->assertFailure(new SchemaOptions('apply', db: 'bad', fromMapping: ['missing']),
            ['--db' => 'bad', '--from-mapping' => ['missing']], 1,
            'Mapping input is supported only for diff and plan. For apply, use snapshot or db inputs (--from/--to).');
        $this->assertFailure(new SchemaOptions('plan', verifyChain: 'missing', verify: true, toMapping: ['missing']),
            ['--verify-chain' => 'missing', '--verify' => true, '--to-mapping' => ['missing']], 1,
            'Cannot combine --verify-chain with mapping input');
        $this->assertFailure(new SchemaOptions('apply', from: 'db', to: $this->to, reportOut: $this->to),
            ['--from' => 'db', '--to' => $this->to, '--report-out' => $this->to], 2,
            'Schema output would overwrite an input: ' . $this->to);
        $broken = $this->root . '/broken.json';
        file_put_contents($broken, '{');
        $this->assertFailure(new SchemaOptions('diff', from: $broken, to: 'db'),
            ['--from' => $broken, '--to' => 'db'], 2,
            "Invalid snapshot JSON: {$broken}. Expected a tables object. Use an empty object for an empty schema.");
        putenv('ARCHETYPE_SCHEMA_MAX_JSON_BYTES=4');
        $this->assertFailure(new SchemaOptions('plan', from: $this->from, to: $broken),
            ['--from' => $this->from, '--to' => $broken], 2,
            "Snapshot JSON is too large (> 4 bytes): {$this->from} (set ARCHETYPE_SCHEMA_MAX_JSON_BYTES to override)");
        self::assertSame(['after.json', 'before.json', 'broken.json'], $this->files());
        self::assertSame($before, file_get_contents($this->from));
        self::assertSame($after, file_get_contents($this->to));
    }

    public function testDatabaseConnectionFailureUsesTheToolErrorContractAndLeavesNoOutput(): void
    {
        putenv('ARCHETYPE_SCHEMA_PG_HOST=' . $this->root . '/absent-socket');
        putenv('ARCHETYPE_SCHEMA_PG_DB=missing');
        putenv('ARCHETYPE_SCHEMA_PG_USER=schema-test');
        putenv('ARCHETYPE_SCHEMA_PG_PASS=local-fixture-value');
        $out = $this->root . '/output.json';
        foreach ([
            [new SchemaOptions('status', db: 'pg'), []],
            [new SchemaOptions('export', db: 'pg', out: $out), ['--out' => $out]],
            [new SchemaOptions('diff', db: 'pg', from: 'db', to: $this->to), ['--from' => 'db', '--to' => $this->to]],
            [new SchemaOptions('plan', db: 'pg', from: $this->from, to: 'db', out: $out),
                ['--from' => $this->from, '--to' => 'db', '--out' => $out]],
            [new SchemaOptions('apply', db: 'pg', from: $this->from, to: $this->to, reportOut: $out),
                ['--from' => $this->from, '--to' => $this->to, '--report-out' => $out]],
        ] as [$options, $args]) {
            try {
                $this->tool->execute($options);
                self::fail('Expected the unavailable database to fail.');
            } catch (ToolException $error) {
                self::assertSame(40, $error->exitCode());
                self::assertNotNull($error->getPrevious());
                self::assertStringContainsString('PDO connection failed', $error->getMessage());
                self::assertStringNotContainsString('local-fixture-value', $error->getMessage());
                $json = $this->json(['action' => $options->action, '--db' => 'pg'] + $args, 40);
                self::assertSame(['message' => $error->getMessage(), 'code' => 40], $json['error']);
                self::assertFileDoesNotExist($out);
            }
        }

        $sql = $this->root . '/fixture.sql';
        file_put_contents($sql, 'SELECT 1;');
        $seed = new CommandTester(new SeedCommand());
        self::assertSame(40, $seed->execute(['--in' => $sql, '--db' => 'pg']));
        self::assertStringContainsString('PDO connection failed', $seed->getDisplay());
        self::assertStringNotContainsString('local-fixture-value', $seed->getDisplay());
    }

    private function assertFailure(SchemaOptions $options, array $args, int $code, string $message): void
    {
        try {
            $this->tool->execute($options);
            self::fail('Expected the tool to reject the input before execution');
        } catch (ToolException $error) {
            self::assertSame($code, $error->exitCode());
            self::assertSame($message, $error->getMessage());
        }
        $args['action'] = $options->action;
        self::assertSame($code, $this->command->execute($args));
        self::assertSame($message . "\n", $this->command->getDisplay(true));
        self::assertSame(['ok' => false, 'action' => $options->action, 'error' => ['message' => $message, 'code' => $code]],
            $this->json($args, $code));
    }

    private function json(array $args, int $code = 0): array
    {
        self::assertSame($code, $this->command->execute($args + ['--json' => true]), $this->command->getDisplay());
        return json_decode($this->command->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
    }

    private function files(): array
    {
        return array_values(array_diff(scandir($this->root), ['.', '..']));
    }
}
