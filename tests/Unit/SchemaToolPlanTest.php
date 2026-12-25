<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Tool\SchemaOptions;
use Archetype\Tool\SchemaTool;
use Archetype\Tool\ToolException;
use PHPUnit\Framework\TestCase;
use Test\Support\SchemaFixtures;

final class SchemaToolPlanTest extends TestCase
{
    use SchemaFixtures;

    public function testPlanBuildsStableContractPayload(): void
    {
        [$fromFile, $toFile] = $this->addEmailSnapshots('public');

        $tool = new SchemaTool(dirname(__DIR__, 2));
        $result = $tool->execute(new SchemaOptions(
            action: 'plan',
            from: $fromFile,
            to: $toFile,
            json: true
        ));

        self::assertSame('plan', $result->action);
        self::assertNotNull($result->plan);
        self::assertSame(2, $result->plan['version'] ?? null);
        self::assertSame('schema-migration-plan', $result->plan['kind'] ?? null);

        $migration = $result->plan['migration'] ?? null;
        self::assertIsArray($migration);
        self::assertMatchesRegularExpression('/^m_[a-f0-9]{12}$/', (string)($migration['id'] ?? ''));
        self::assertSame(40, strlen((string)($migration['checksum'] ?? '')));
        self::assertSame('pgsql', $migration['driver'] ?? null);
        self::assertSame('public', $migration['schema'] ?? null);
        self::assertSame($fromFile, $migration['source']['from'] ?? null);
        self::assertSame($toFile, $migration['source']['to'] ?? null);
        self::assertIsArray($migration['up']['statements'] ?? null);
        self::assertIsArray($migration['down']['statements'] ?? null);
        self::assertIsArray($migration['up']['risk'] ?? null);
        self::assertSame('recheck', $migration['up']['risk']['overall'] ?? null);
        self::assertSame('manual', $migration['down']['risk']['overall'] ?? null);
        self::assertGreaterThanOrEqual(1, (int)($migration['up']['risk']['summary']['recheck'] ?? 0));
        self::assertGreaterThanOrEqual(1, (int)($migration['down']['risk']['summary']['manual'] ?? 0));
        self::assertIsArray($migration['up']['manualSteps'] ?? null);
        self::assertSame([], $migration['up']['manualSteps'] ?? null);
        self::assertSame('down_manual_001', $migration['down']['manualSteps'][0]['id']);
        self::assertSame('pending', $migration['down']['manualSteps'][0]['status']);
        self::assertSame('destructive_drop_column', $migration['down']['manualSteps'][0]['type']);
        self::assertSame(['table' => 'users', 'column' => 'email'], $migration['down']['manualSteps'][0]['context']);
        self::assertFalse($migration['up']['idempotent']);
        self::assertTrue($migration['down']['idempotent']);
        self::assertSame([], $migration['down']['idempotencyWarnings']);
        self::assertSame([], $migration['up']['compatibility']['breaking']);
        self::assertSame('drop_column', $migration['down']['compatibility']['breaking'][0]['rule']);
        self::assertNotSame('', (string)($migration['generatedAt'] ?? ''));
        self::assertSame('archetype', $migration['metadata']['tool'] ?? null);
        self::assertSame('schema plan', $migration['metadata']['command'] ?? null);
    }

    public function testPlanIncludesManualStepsForRenameCandidate(): void
    {
        [$fromFile, $toFile] = $this->renameCandidateSnapshots('public');

        $tool = new SchemaTool(dirname(__DIR__, 2));
        $result = $tool->execute(new SchemaOptions(
            action: 'plan',
            from: $fromFile,
            to: $toFile,
            json: true
        ));

        $migration = $result->plan['migration'] ?? null;
        self::assertIsArray($migration);

        $manual = $migration['up']['manual'] ?? null;
        self::assertIsArray($manual);
        self::assertNotSame([], $manual);

        $manualSteps = $migration['up']['manualSteps'] ?? null;
        self::assertIsArray($manualSteps);
        self::assertNotSame([], $manualSteps);
        $renameStep = null;
        foreach ($manualSteps as $step) {
            if (($step['type'] ?? null) === 'rename_column_candidate') {
                $renameStep = $step;
                break;
            }
        }

        self::assertIsArray($renameStep);
        self::assertMatchesRegularExpression('/^up_manual_[0-9]{3,}$/', (string)($renameStep['id'] ?? ''));
        self::assertSame('pending', $renameStep['status'] ?? null);
        self::assertIsArray($renameStep['checklist'] ?? null);
        self::assertNotSame([], $renameStep['checklist'] ?? []);
        $reverse = $migration['down']['manualSteps'][1];
        self::assertSame('down_manual_002', $reverse['id']);
        self::assertSame($renameStep['context']['added'], $reverse['context']['dropped']);
        self::assertSame($renameStep['context']['dropped'], $reverse['context']['added']);
    }

    /** @dataProvider invalidReverseFacts */
    public function testVerifyAndChainBothCheckDownEvenIfOnlyUpWillRun(string $field, mixed $value, string $message): void
    {
        [$from, $to] = $this->addEmailSnapshots();
        $tool = new SchemaTool();
        $path = $this->writeFile();
        $plan = $tool->execute(new SchemaOptions('plan', from: $from, to: $to, out: $path))->plan;
        $plan['migration']['down'][$field] = $value;
        file_put_contents($path, json_encode($plan, JSON_THROW_ON_ERROR));
        foreach ([
            new SchemaOptions('plan', verify: true, from: $from, to: $to, out: $path),
            new SchemaOptions('plan', verifyChain: $path),
            new SchemaOptions('apply', from: $from, to: $to, manualApprovalPlan: $path, preHooks: ['missing']),
        ] as $options) {
            try {
                $tool->execute($options);
                self::fail('Expected invalid down section to be rejected.');
            } catch (ToolException $error) {
                self::assertStringContainsString($message, $error->getMessage());
                if ($options->action === 'apply') {
                    self::assertSame(24, $error->exitCode());
                }
            }
        }
    }

    public static function invalidReverseFacts(): iterable
    {
        yield ['idempotent', false, 'migration.down.idempotent'];
        yield ['idempotencyWarnings', ['unrelated'], 'migration.down.idempotencyWarnings'];
        yield ['risk', [], 'Invalid risk payload for down'];
        yield ['manualSteps', [], 'non-empty migration.down.manualSteps'];
        yield ['affectedTables', ['other'], 'Plan checksum mismatch'];
        yield ['compatibility', ['breaking' => [], 'warnings' => []], 'Plan checksum mismatch'];
        yield ['compatibility', ['breaking' => [null]], 'migration.down.compatibility.breaking'];
        yield ['compatibility', ['breaking' => [], 'warnings' => 'none'], 'migration.down.compatibility.warnings must be a list'];
        yield ['compatibility', ['breaking' => [], 'warnings' => [['level' => 'warning', 'rule' => 10, 'message' => 'x', 'detail' => []]]],
            'invalid entry in migration.down.compatibility.warnings'];
        yield ['manual', null, 'migration.down.manual'];
        yield ['statements', [], 'Invalid risk payload for down: expected one step per statement'];
    }

    public function testOldPlanCannotBeVerifiedOrApprovedAndIsNeverOverwritten(): void
    {
        [$from, $to] = $this->createUsersSnapshots();
        $old = '{"version":1,"kind":"schema-migration-plan","migration":{}}';
        $path = $this->writeFile($old);
        $tool = new SchemaTool();
        foreach ([
            new SchemaOptions('plan', verify: true, from: $from, to: $to, out: $path),
            new SchemaOptions('plan', verifyChain: $path),
            new SchemaOptions('apply', from: $from, to: $to, manualApprovalPlan: $path, rollback: true),
        ] as $options) {
            try {
                $tool->execute($options);
                self::fail('Version 1 has no separate down approval.');
            } catch (ToolException $error) {
                self::assertStringContainsString('expected 2. Regenerate the plan chain', $error->getMessage());
                self::assertSame($options->action === 'apply' ? 24 : 2, $error->exitCode());
                self::assertSame($old, file_get_contents($path));
            }
        }
    }

    public function testPlanCanBeWrittenToFile(): void
    {
        [$fromFile, $toFile] = $this->createUsersSnapshots();

        $out = $this->writeFile();

        $tool = new SchemaTool(dirname(__DIR__, 2));
        $result = $tool->execute(new SchemaOptions(
            action: 'plan',
            from: $fromFile,
            to: $toFile,
            out: $out,
            pretty: true
        ));

        self::assertSame($out, $result->outPath);
        $json = file_get_contents($out);
        self::assertNotFalse($json);
        $decoded = json_decode((string)$json, true);
        self::assertIsArray($decoded);
        self::assertSame(
            $result->plan['migration']['checksum'] ?? null,
            $decoded['migration']['checksum'] ?? null
        );
    }

    public function testPlanRequiresOutOrJson(): void
    {
        $snapshot = $this->writeSnapshot([
            'driver' => 'pgsql',
            'tables' => [],
        ]);

        $tool = new SchemaTool(dirname(__DIR__, 2));

        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('Missing --out for plan (or use --json)');

        $tool->execute(new SchemaOptions(
            action: 'plan',
            from: $snapshot,
            to: $snapshot
        ));
    }

    public function testPlanVerifyRequiresOut(): void
    {
        $snapshot = $this->writeSnapshot([
            'driver' => 'pgsql',
            'tables' => [],
        ]);

        $tool = new SchemaTool(dirname(__DIR__, 2));

        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('Missing --out for plan --verify');

        $tool->execute(new SchemaOptions(
            action: 'plan',
            from: $snapshot,
            to: $snapshot,
            verify: true
        ));
    }

    public function testPlanVerifyChecksExistingFileAgainstGeneratedPlan(): void
    {
        [$fromFile, $toFile] = $this->createUsersSnapshots('public');

        $out = $this->writeFile();

        $tool = new SchemaTool(dirname(__DIR__, 2));
        $tool->execute(new SchemaOptions(
            action: 'plan',
            from: $fromFile,
            to: $toFile,
            out: $out
        ));

        $verified = $tool->execute(new SchemaOptions(
            action: 'plan',
            from: $fromFile,
            to: $toFile,
            out: $out,
            verify: true
        ));

        self::assertSame('plan', $verified->action);
        self::assertIsArray($verified->planInfo);
        self::assertSame('verify', $verified->planInfo['mode'] ?? null);
        self::assertTrue((bool)($verified->planInfo['verified'] ?? false));
    }

    public function testPlanVerifyFailsOnChecksumMismatch(): void
    {
        [$fromFile, $toFile] = $this->createUsersSnapshots('public');

        $out = $this->writeFile();

        $tool = new SchemaTool(dirname(__DIR__, 2));
        $tool->execute(new SchemaOptions(
            action: 'plan',
            from: $fromFile,
            to: $toFile,
            out: $out
        ));

        $plan = json_decode((string)file_get_contents($out), true);
        self::assertIsArray($plan);
        $plan['migration']['checksum'] = str_repeat('f', 40);
        file_put_contents($out, (string)json_encode($plan));

        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('Plan checksum mismatch');

        $tool->execute(new SchemaOptions(
            action: 'plan',
            from: $fromFile,
            to: $toFile,
            out: $out,
            verify: true
        ));
    }

    /** @dataProvider invalidPlanFields */
    public function testPlanRejectsInvalidChainAndTargetFields(string $field, mixed $value, string $message): void
    {
        [$from, $to] = $this->createUsersSnapshots('public');
        $path = $this->writeFile();
        $tool = new SchemaTool();
        $plan = $tool->execute(new SchemaOptions('plan', from: $from, to: $to, json: true))->plan;
        $plan['migration'][$field] = $value;
        file_put_contents($path, json_encode($plan, JSON_THROW_ON_ERROR));
        $this->expectException(ToolException::class);
        $this->expectExceptionMessage($message);
        $tool->execute(new SchemaOptions('plan', verifyChain: $path));
    }

    public static function invalidPlanFields(): iterable
    {
        yield ['driver', 'other', 'Invalid plan: migration.driver'];
        yield ['prev', 1, 'Invalid plan prev: expected string|null'];
        foreach (['id' => 'm_abcdef123456', 'prev' => 'm_abcdef123456', 'checksum' => str_repeat('b', 40)] as $field => $value) {
            foreach (['_' . $value, $value . '_', $value . "\n"] as $bad) {
                yield [$field, $bad, "Invalid plan {$field}"];
            }
        }
        yield ['id', 'm_123456789abc', 'Plan id mismatch'];
    }

    public function testVerifyNeedsAnExistingPlanWithValidJson(): void
    {
        [$from, $to] = $this->createUsersSnapshots();
        $tool = new SchemaTool();
        $path = $this->writeFile('{');
        foreach ([$path . '.missing' => 'Plan file not found for verify', $path => 'Invalid plan JSON'] as $file => $message) {
            try {
                $tool->execute(new SchemaOptions('plan', from: $from, to: $to, out: $file, verify: true));
                self::fail('Plan verification must not create or replace a file.');
            } catch (ToolException $error) {
                self::assertStringContainsString($message, $error->getMessage());
                self::assertStringContainsString($file, $error->getMessage());
            }
        }
        self::assertFileDoesNotExist($path . '.missing');
        self::assertSame('{', file_get_contents($path));
    }

    public function testPlanIncludesPrevWhenProvided(): void
    {
        [$fromFile, $toFile] = $this->createUsersSnapshots();

        $tool = new SchemaTool(dirname(__DIR__, 2));
        $result = $tool->execute(new SchemaOptions(
            action: 'plan',
            from: $fromFile,
            to: $toFile,
            json: true,
            prev: 'm_123456789abc'
        ));

        self::assertSame('m_123456789abc', $result->plan['migration']['prev'] ?? null);
    }

    public function testVerifyChainPassesForLinearPlanSequence(): void
    {
        [$s0, $s1] = $this->createUsersSnapshots('public');
        $s2 = $this->usersSnapshot('email', 'public');

        $dir = $this->makeTempDir();
        $out1 = $dir . '/001-plan.json';
        $out2 = $dir . '/002-plan.json';

        $tool = new SchemaTool(dirname(__DIR__, 2));
        $first = $tool->execute(new SchemaOptions(
            action: 'plan',
            from: $s0,
            to: $s1,
            out: $out1
        ));
        $firstId = (string)($first->plan['migration']['id'] ?? '');
        self::assertNotSame('', $firstId);

        $second = $tool->execute(new SchemaOptions(
            action: 'plan',
            from: $s1,
            to: $s2,
            out: $out2,
            prev: $firstId
        ));
        $secondId = (string)($second->plan['migration']['id'] ?? '');
        self::assertNotSame('', $secondId);

        $verify = $tool->execute(new SchemaOptions(
            action: 'plan',
            verifyChain: $dir
        ));

        self::assertSame('verify-chain', $verify->planInfo['mode'] ?? null);
        self::assertTrue((bool)($verify->planInfo['verified'] ?? false));
        self::assertSame(2, $verify->planInfo['filesTotal'] ?? null);
        self::assertSame($firstId, $verify->planInfo['baseline'] ?? null);
        self::assertSame($secondId, $verify->planInfo['head'] ?? null);
        self::assertSame(2, $verify->planInfo['length'] ?? null);
    }

    public function testVerifyChainFailsWhenPrevReferenceIsMissing(): void
    {
        [$s0, $s1] = $this->createUsersSnapshots();

        $dir = $this->makeTempDir();
        $out1 = $dir . '/001-plan.json';
        $out2 = $dir . '/002-plan.json';

        $tool = new SchemaTool(dirname(__DIR__, 2));
        $tool->execute(new SchemaOptions(
            action: 'plan',
            from: $s0,
            to: $s1,
            out: $out1
        ));
        $tool->execute(new SchemaOptions(
            action: 'plan',
            from: $s0,
            to: $s1,
            out: $out2,
            prev: 'm_deadbeefcafe'
        ));

        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('missing prev reference');

        $tool->execute(new SchemaOptions(
            action: 'plan',
            verifyChain: $dir
        ));
    }

    public function testVerifyChainFailsWhenMigrationIdsAreDuplicated(): void
    {
        [$s0, $s1] = $this->createUsersSnapshots();

        $dir = $this->makeTempDir();
        $out1 = $dir . '/001-plan.json';
        $out2 = $dir . '/002-plan.json';

        $tool = new SchemaTool(dirname(__DIR__, 2));
        $tool->execute(new SchemaOptions(
            action: 'plan',
            from: $s0,
            to: $s1,
            out: $out1
        ));
        $content = file_get_contents($out1);
        self::assertNotFalse($content);
        file_put_contents($out2, $content);

        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('Duplicate migration id');

        $tool->execute(new SchemaOptions(
            action: 'plan',
            verifyChain: $dir
        ));
    }
}
