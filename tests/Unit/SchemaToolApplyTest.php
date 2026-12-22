<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Tool\SchemaOptions;
use Archetype\Tool\SchemaTool;
use Archetype\Tool\ToolException;
use PHPUnit\Framework\TestCase;
use Test\Support\SchemaFixtures;

/** @group security */
final class SchemaToolApplyTest extends TestCase
{
    use SchemaFixtures;

    public function testApplyDryRunBuildsPlanWithoutDbConnection(): void
    {
        [$fromFile, $toFile] = $this->addEmailSnapshots();

        $tool = new SchemaTool(dirname(__DIR__, 2));
        $result = $tool->execute(new SchemaOptions(
            action: 'apply',
            from: $fromFile,
            to: $toFile,
            dryRun: true
        ));

        self::assertSame('apply', $result->action);
        self::assertTrue($result->dryRun);
        self::assertFalse($result->applied);
        self::assertFalse($result->skipped);
        self::assertSame('up', $result->direction);
        self::assertNotNull($result->sqlDiff);
        self::assertIsArray($result->applyInfo);
        self::assertSame('e10791756b42df5ce1d252cbff2fb41ab3e36b45', $result->applyInfo['migrationId']);
        self::assertSame('dry-run', $result->applyInfo['mode'] ?? null);
        self::assertFalse((bool)($result->applyInfo['forced'] ?? true));
        self::assertSame('auto', $result->applyInfo['policy']['txScope'] ?? null);
        self::assertTrue((bool)($result->applyInfo['policy']['stopOnError'] ?? false));
        self::assertSame(0, $result->applyInfo['policy']['retryAttempts'] ?? null);
        self::assertArrayHasKey('actor', (array)($result->applyInfo['policy'] ?? []));
        self::assertArrayHasKey('history', (array)$result->applyInfo);
        self::assertIsArray($result->applyInfo['preflight'] ?? null);
        self::assertSame('apply', $result->applyInfo['preflight']['decision'] ?? null);
        self::assertIsArray($result->applyInfo['preflight']['compatibility'] ?? null);
        self::assertIsArray($result->applyInfo['preflight']['idempotency'] ?? null);
        self::assertIsArray($result->applyInfo['preflight']['manualPolicy'] ?? null);
        self::assertFalse((bool)($result->applyInfo['preflight']['compatibility']['strict'] ?? true));
        self::assertFalse((bool)($result->applyInfo['preflight']['idempotency']['strict'] ?? true));
        self::assertFalse((bool)($result->applyInfo['preflight']['manualPolicy']['strict'] ?? true));
        self::assertSame(
            count($result->sqlDiff['statements'] ?? []),
            $result->executedStatements
        );
    }

    public function testApplyFailsOnBreakingCompatibilityWhenCompatStrictEnabled(): void
    {
        [$fromFile, $toFile] = $this->renameCandidateSnapshots();

        $tool = new SchemaTool(dirname(__DIR__, 2));

        try {
            $tool->execute(new SchemaOptions(
                action: 'apply',
                from: $fromFile,
                to: $toFile,
                dryRun: true,
                allowManual: true,
                compatStrict: true
            ));
            $this->fail('Expected ToolException was not thrown');
        } catch (ToolException $e) {
            self::assertStringContainsString('Breaking compatibility changes detected', $e->getMessage());
            self::assertSame(ToolException::EXIT_COMPAT_BLOCK, $e->exitCode());
        }
    }

    public function testApplyDryRunWritesReportArtifactWhenRequested(): void
    {
        [$fromFile, $toFile] = $this->addEmailSnapshots();
        $reportFile = $this->writeFile();

        $tool = new SchemaTool(dirname(__DIR__, 2));
        $result = $tool->execute(new SchemaOptions(
            action: 'apply',
            from: $fromFile,
            to: $toFile,
            dryRun: true,
            reportOut: $reportFile
        ));

        self::assertSame($reportFile, $result->applyReportPath);
        self::assertFileExists($reportFile);

        $payload = json_decode((string)file_get_contents($reportFile), true);
        self::assertIsArray($payload);
        self::assertIsArray($payload['sqlDiff'] ?? null);
        self::assertIsArray($payload['apply'] ?? null);
        self::assertIsArray($payload['apply']['preflight'] ?? null);
        self::assertSame('apply', $payload['apply']['preflight']['decision'] ?? null);
    }

    public function testApplyPreflightOnlyBlocksManualZonesWithoutException(): void
    {
        [$fromFile, $toFile] = $this->renameCandidateSnapshots();

        $tool = new SchemaTool(dirname(__DIR__, 2));
        $result = $tool->execute(new SchemaOptions(
            action: 'apply',
            from: $fromFile,
            to: $toFile,
            preflightOnly: true
        ));

        self::assertSame('apply', $result->action);
        self::assertIsArray($result->applyInfo);
        self::assertSame('preflight', $result->applyInfo['mode'] ?? null);
        self::assertSame('block', $result->applyInfo['preflight']['decision'] ?? null);
        self::assertNotEmpty($result->applyInfo['preflight']['reasons'] ?? []);
        self::assertTrue($result->skipped);
        self::assertFalse($result->applied);
        self::assertTrue($result->dryRun);
    }

    public function testApplyPreflightOnlyReportsApplyDecisionForSafeDiff(): void
    {
        [$fromFile, $toFile] = $this->addEmailSnapshots();

        $tool = new SchemaTool(dirname(__DIR__, 2));
        $result = $tool->execute(new SchemaOptions(
            action: 'apply',
            from: $fromFile,
            to: $toFile,
            preflightOnly: true
        ));

        self::assertIsArray($result->applyInfo);
        self::assertSame('preflight', $result->applyInfo['mode'] ?? null);
        self::assertSame('apply', $result->applyInfo['preflight']['decision'] ?? null);
        self::assertSame([], $result->applyInfo['preflight']['reasons'] ?? null);
        self::assertTrue($result->skipped);
        self::assertFalse($result->applied);
    }

    public function testApplyRollbackDryRunUsesDownStatements(): void
    {
        [$fromFile, $toFile] = $this->addEmailSnapshots();

        $tool = new SchemaTool(dirname(__DIR__, 2));
        $result = $tool->execute(new SchemaOptions(
            action: 'apply',
            from: $fromFile,
            to: $toFile,
            dryRun: true,
            rollback: true
        ));

        self::assertSame('down', $result->direction);
        self::assertNotNull($result->sqlDiff);
        self::assertIsArray($result->applyInfo);
        self::assertSame('down', $result->applyInfo['direction'] ?? null);
        self::assertSame('b00919f998d351a079b0e35b39f8d70a7167a969', $result->applyInfo['migrationId']);
        self::assertSame(
            count($result->sqlDiff['rollback'] ?? []),
            $result->executedStatements
        );
    }

    public function testApplyFailsOnManualZonesWithoutAllowManual(): void
    {
        [$fromFile, $toFile] = $this->renameCandidateSnapshots();

        $tool = new SchemaTool(dirname(__DIR__, 2));

        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('Manual migration zones require explicit --allow-manual');

        $tool->execute(new SchemaOptions(
            action: 'apply',
            from: $fromFile,
            to: $toFile,
            dryRun: true
        ));
    }

    public function testApplyFailOnUnapprovedManualRequiresApprovalPlan(): void
    {
        [$fromFile, $toFile] = $this->renameCandidateSnapshots();

        $tool = new SchemaTool(dirname(__DIR__, 2));

        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('Missing --manual-approval-plan for --fail-on-unapproved-manual');

        $tool->execute(new SchemaOptions(
            action: 'apply',
            from: $fromFile,
            to: $toFile,
            dryRun: true,
            failOnUnapprovedManual: true
        ));
    }

    public function testApplyFailOnUnapprovedManualRejectsPendingSteps(): void
    {
        [$fromFile, $toFile] = $this->renameCandidateSnapshots();
        $tool = new SchemaTool(dirname(__DIR__, 2));
        $planFile = $this->writeFile();

        $tool->execute(new SchemaOptions(
            action: 'plan',
            from: $fromFile,
            to: $toFile,
            out: $planFile
        ));

        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('Manual steps are not approved');

        $tool->execute(new SchemaOptions(
            action: 'apply',
            from: $fromFile,
            to: $toFile,
            dryRun: true,
            failOnUnapprovedManual: true,
            manualApprovalPlan: $planFile
        ));
    }

    public function testApplyFailOnUnapprovedManualAcceptsApprovedPlan(): void
    {
        [$fromFile, $toFile] = $this->renameCandidateSnapshots();
        $tool = new SchemaTool(dirname(__DIR__, 2));
        $planFile = $this->writeFile();

        $tool->execute(new SchemaOptions(
            action: 'plan',
            from: $fromFile,
            to: $toFile,
            out: $planFile
        ));

        $planData = json_decode((string)file_get_contents($planFile), true);
        self::assertIsArray($planData);
        self::assertIsArray($planData['migration']['manualSteps'] ?? null);
        foreach ($planData['migration']['manualSteps'] as &$step) {
            if (is_array($step)) {
                $step['status'] = 'approved';
            }
        }
        unset($step);
        file_put_contents($planFile, (string)json_encode($planData));

        $result = $tool->execute(new SchemaOptions(
            action: 'apply',
            from: $fromFile,
            to: $toFile,
            dryRun: true,
            failOnUnapprovedManual: true,
            manualApprovalPlan: $planFile
        ));

        self::assertIsArray($result->applyInfo);
        self::assertIsArray($result->applyInfo['manualApproval'] ?? null);
        self::assertTrue((bool)($result->applyInfo['manualApproval']['verified'] ?? false));
        self::assertSame($planFile, $result->applyInfo['manualApproval']['planPath'] ?? null);

        // Merely passing a path must not silently disable the regular manual gate.
        $preview = $tool->execute(new SchemaOptions(
            'apply', from: $fromFile, to: $toFile, manualApprovalPlan: $planFile, preflightOnly: true
        ));
        self::assertSame('block', $preview->applyInfo['preflight']['decision']);
        self::assertFalse($preview->applyInfo['preflight']['manualPolicy']['manualApproved']);
        self::assertStringContainsString('--allow-manual', $preview->applyInfo['preflight']['reasons'][0]);
    }

    public function testApplyFailOnUnapprovedManualRejectsTruncatedManualStepsPlan(): void
    {
        [$fromFile, $toFile] = $this->renameCandidateSnapshots();

        $tool = new SchemaTool(dirname(__DIR__, 2));
        $planFile = $this->writeFile();

        $tool->execute(new SchemaOptions(
            action: 'plan',
            from: $fromFile,
            to: $toFile,
            out: $planFile
        ));

        $planData = json_decode((string)file_get_contents($planFile), true);
        self::assertIsArray($planData);
        self::assertIsArray($planData['migration']['manualSteps'] ?? null);
        self::assertGreaterThan(1, count((array)$planData['migration']['manualSteps']));

        $first = $planData['migration']['manualSteps'][0] ?? null;
        self::assertIsArray($first);
        $first['status'] = 'approved';
        $planData['migration']['manualSteps'] = [$first];
        file_put_contents($planFile, (string)json_encode($planData));

        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('Manual approval plan must cover all manual steps');

        $tool->execute(new SchemaOptions(
            action: 'apply',
            from: $fromFile,
            to: $toFile,
            dryRun: true,
            failOnUnapprovedManual: true,
            manualApprovalPlan: $planFile
        ));
    }

    public function testApplyDryRunNoChangesIsMarkedSkipped(): void
    {
        $fromFile = $this->usersSnapshot();
        $toFile = $this->usersSnapshot();

        $tool = new SchemaTool(dirname(__DIR__, 2));
        $result = $tool->execute(new SchemaOptions(
            action: 'apply',
            from: $fromFile,
            to: $toFile,
            dryRun: true
        ));

        self::assertSame(0, $result->executedStatements);
        self::assertTrue($result->skipped);
        self::assertIsArray($result->applyInfo);
        self::assertTrue((bool)($result->applyInfo['skipped'] ?? false));
    }

    public function testApplyDryRunForceFlagIsExposedInApplyInfo(): void
    {
        [$fromFile, $toFile] = $this->addEmailSnapshots();

        $tool = new SchemaTool(dirname(__DIR__, 2));
        $result = $tool->execute(new SchemaOptions(
            action: 'apply',
            from: $fromFile,
            to: $toFile,
            dryRun: true,
            force: true
        ));

        self::assertIsArray($result->applyInfo);
        self::assertTrue((bool)($result->applyInfo['forced'] ?? false));
    }

    public function testApplyFailsOnInvalidTxScope(): void
    {
        $snapshot = [
            'driver' => 'pgsql',
            'tables' => [],
        ];
        $fromFile = $this->writeSnapshot($snapshot);
        $toFile = $this->writeSnapshot($snapshot);
        $tool = new SchemaTool(dirname(__DIR__, 2));

        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('Invalid --tx-scope');

        $tool->execute(new SchemaOptions(
            action: 'apply',
            from: $fromFile,
            to: $toFile,
            dryRun: true,
            txScope: 'weird'
        ));
    }

    public function testApplyContinueOnErrorRequiresNoTransactionScope(): void
    {
        $snapshot = [
            'driver' => 'pgsql',
            'tables' => [],
        ];
        $fromFile = $this->writeSnapshot($snapshot);
        $toFile = $this->writeSnapshot($snapshot);
        $tool = new SchemaTool(dirname(__DIR__, 2));

        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('--continue-on-error requires --tx-scope=none');

        $tool->execute(new SchemaOptions(
            action: 'apply',
            from: $fromFile,
            to: $toFile,
            dryRun: true,
            stopOnError: false,
            txScope: 'auto'
        ));
    }

    public function testApplyRetryDelayValidationFailsWhenBaseGreaterThanMax(): void
    {
        $snapshot = [
            'driver' => 'pgsql',
            'tables' => [],
        ];
        $fromFile = $this->writeSnapshot($snapshot);
        $toFile = $this->writeSnapshot($snapshot);
        $tool = new SchemaTool(dirname(__DIR__, 2));

        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('--retry-base-ms cannot be greater than --retry-max-ms');

        $tool->execute(new SchemaOptions(
            action: 'apply',
            from: $fromFile,
            to: $toFile,
            dryRun: true,
            retryBaseDelayMs: 200,
            retryMaxDelayMs: 100
        ));
    }

    public function testApplyRollbackFailsWhenRollbackPolicyIsManualOnly(): void
    {
        [$fromFile, $toFile] = $this->renameCandidateSnapshots();

        $tool = new SchemaTool(dirname(__DIR__, 2));

        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('Rollback is manual-only');

        $tool->execute(new SchemaOptions(
            action: 'apply',
            from: $fromFile,
            to: $toFile,
            dryRun: true,
            rollback: true
        ));
    }

    public function testApplyRollbackManualOnlyCanBeOverriddenWithAllowManual(): void
    {
        [$fromFile, $toFile] = $this->renameCandidateSnapshots();

        $tool = new SchemaTool(dirname(__DIR__, 2));
        $result = $tool->execute(new SchemaOptions(
            action: 'apply',
            from: $fromFile,
            to: $toFile,
            dryRun: true,
            rollback: true,
            allowManual: true
        ));

        self::assertSame('down', $result->direction);
        self::assertIsArray($result->applyInfo);
        self::assertSame('manual-only', $result->applyInfo['rollbackPolicy']['mode'] ?? null);
        self::assertNotEmpty($result->applyInfo['rollbackPolicy']['reasons'] ?? []);
    }

    public function testApplyPreservesZeroActorFromEnvironment(): void
    {
        $input = $this->writeSnapshot(['driver' => 'pgsql', 'tables' => []]);
        $previous = getenv('ARCHETYPE_SCHEMA_ACTOR');
        putenv('ARCHETYPE_SCHEMA_ACTOR=0');
        try {
            $result = (new SchemaTool())->execute(new SchemaOptions('apply', from: $input, to: $input, dryRun: true));
            self::assertSame('0', $result->applyInfo['history']['actor']);
            self::assertSame('0', $result->applyInfo['policy']['actor']);
        } finally {
            putenv($previous === false ? 'ARCHETYPE_SCHEMA_ACTOR' : 'ARCHETYPE_SCHEMA_ACTOR=' . $previous);
        }
    }

    public function testApplyActorOptionIsExposedInPolicy(): void
    {
        [$fromFile, $toFile] = $this->createUsersSnapshots();

        $tool = new SchemaTool(dirname(__DIR__, 2));
        $result = $tool->execute(new SchemaOptions(
            action: 'apply',
            from: $fromFile,
            to: $toFile,
            dryRun: true,
            actor: ' ci-bot '
        ));

        self::assertIsArray($result->applyInfo);
        self::assertSame('ci-bot', $result->applyInfo['policy']['actor'] ?? null);
    }

    public function testApplyDryRunExecutesPreAndPostHooks(): void
    {
        [$fromFile, $toFile] = $this->createUsersSnapshots();
        $prePayloadFile = $this->writeFile();
        $postPayloadFile = $this->writeFile();

        $preHook = $this->writeHookScript("#!/bin/sh\ncat > " . escapeshellarg($prePayloadFile) . "\n");
        $postHook = $this->writeHookScript("#!/bin/sh\ncat > " . escapeshellarg($postPayloadFile) . "\n");

        $tool = new SchemaTool(dirname(__DIR__, 2));
        $result = $tool->execute(new SchemaOptions(
            action: 'apply',
            from: $fromFile,
            to: $toFile,
            dryRun: true,
            preHooks: [$preHook],
            postHooks: [$postHook]
        ));

        self::assertIsArray($result->applyInfo);
        self::assertCount(1, (array)($result->applyInfo['hooks']['pre'] ?? []));
        self::assertCount(1, (array)($result->applyInfo['hooks']['post'] ?? []));
        self::assertSame('pre', $result->applyInfo['hooks']['pre'][0]['stage'] ?? null);
        self::assertSame('post', $result->applyInfo['hooks']['post'][0]['stage'] ?? null);

        $prePayload = json_decode((string)file_get_contents($prePayloadFile), true);
        $postPayload = json_decode((string)file_get_contents($postPayloadFile), true);
        self::assertIsArray($prePayload);
        self::assertIsArray($postPayload);
        self::assertSame('pre', $prePayload['stage'] ?? null);
        self::assertSame('post', $postPayload['stage'] ?? null);
        self::assertSame('dry-run', $prePayload['mode'] ?? null);
        self::assertSame('dry-run', $postPayload['mode'] ?? null);
        self::assertSame($result->applyInfo['migrationId'] ?? null, $prePayload['migrationId'] ?? null);
        self::assertSame($result->applyInfo['migrationId'] ?? null, $postPayload['migrationId'] ?? null);
    }

    public function testApplyHookPolicyRepoRejectsHookOutsideRepoRoot(): void
    {
        [$fromFile, $toFile] = $this->createUsersSnapshots();

        $hook = $this->writeHookScript("#!/bin/sh\nexit 0\n");
        $tool = new SchemaTool(dirname(__DIR__, 2));

        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('outside repoRoot');

        $tool->execute(new SchemaOptions(
            action: 'apply',
            from: $fromFile,
            to: $toFile,
            dryRun: true,
            preHooks: [$hook],
            hookPolicy: 'repo'
        ));
    }

    public function testApplyHookPolicyRepoAllowsHookInsideRepoRoot(): void
    {
        [$fromFile, $toFile] = $this->createUsersSnapshots();

        $root = dirname(__DIR__, 2);
        $dir = $root . DIRECTORY_SEPARATOR . 'var' . DIRECTORY_SEPARATOR . 'hook-policy-test';
        @mkdir($dir, 0775, true);

        $hook = $dir . DIRECTORY_SEPARATOR . 'pre.sh';
        if (file_put_contents($hook, "#!/bin/sh\nIFS= read -r payload || exit 1\nprintf '%s' \"\$payload\"\n") === false) {
            self::fail('Failed to write hook script file');
        }
        if (!chmod($hook, 0755)) {
            self::fail('Failed to chmod hook script file');
        }

        try {
            $tool = new SchemaTool($root);
            $result = $tool->execute(new SchemaOptions(
                action: 'apply',
                from: $fromFile,
                to: $toFile,
                dryRun: true,
                preHooks: [$hook],
                hookPolicy: 'repo'
            ));

            self::assertIsArray($result->applyInfo);
            self::assertCount(1, (array)($result->applyInfo['hooks']['pre'] ?? []));
            self::assertSame('pre', $result->applyInfo['hooks']['pre'][0]['stage'] ?? null);
            $input = json_decode($result->applyInfo['hooks']['pre'][0]['stdout'], true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('apply', $input['action']);
            self::assertSame('pre', $input['stage']);
            self::assertSame('dry-run', $input['mode']);
        } finally {
            @unlink($hook);
            @rmdir($dir);
        }
    }

    public function testApplyHookAllowRootRejectsHookOutsideAllowedRoots(): void
    {
        [$fromFile, $toFile] = $this->createUsersSnapshots();

        $allowedRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'schema-hook-allow-root-' . uniqid('', true);
        @mkdir($allowedRoot, 0775, true);
        $hook = $this->writeHookScript("#!/bin/sh\nexit 0\n");

        try {
            $tool = new SchemaTool(dirname(__DIR__, 2));
            $this->expectException(ToolException::class);
            $this->expectExceptionMessage('outside --hook-allow-root');

            $tool->execute(new SchemaOptions(
                action: 'apply',
                from: $fromFile,
                to: $toFile,
                dryRun: true,
                preHooks: [$hook],
                hookPolicy: 'any',
                hookAllowedRoots: [$allowedRoot]
            ));
        } finally {
            @unlink($hook);
            @rmdir($allowedRoot);
        }
    }

    public function testApplyHookAllowRootAllowsHookInsideAllowedRootAndReportsPolicy(): void
    {
        [$fromFile, $toFile] = $this->createUsersSnapshots();

        $allowedRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'schema-hook-allow-root-' . uniqid('', true);
        if (!@mkdir($allowedRoot, 0775, true) && !is_dir($allowedRoot)) {
            self::fail('Failed to create allowed hook root directory');
        }
        $hook = $allowedRoot . DIRECTORY_SEPARATOR . 'pre-allowed.sh';
        if (file_put_contents($hook, "#!/bin/sh\nexit 0\n") === false) {
            self::fail('Failed to write hook script file');
        }
        if (!chmod($hook, 0755)) {
            self::fail('Failed to chmod hook script file');
        }

        try {
            $tool = new SchemaTool(dirname(__DIR__, 2));
            $result = $tool->execute(new SchemaOptions(
                action: 'apply',
                from: $fromFile,
                to: $toFile,
                dryRun: true,
                preHooks: [$hook],
                hookPolicy: 'any',
                hookAllowedRoots: [$allowedRoot]
            ));

            self::assertIsArray($result->applyInfo);
            self::assertCount(1, (array)($result->applyInfo['hooks']['pre'] ?? []));
            self::assertSame('pre', $result->applyInfo['hooks']['pre'][0]['stage'] ?? null);
            self::assertSame(
                [rtrim((string)realpath($allowedRoot), DIRECTORY_SEPARATOR)],
                $result->applyInfo['policy']['hookAllowedRoots'] ?? null
            );
        } finally {
            @unlink($hook);
            @rmdir($allowedRoot);
        }
    }

    public function testApplyHookAllowRootRejectsDirectoryOutsideRepoRootForRepoPolicy(): void
    {
        [$fromFile, $toFile] = $this->createUsersSnapshots();

        $outsideRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'schema-hook-outside-repo-' . uniqid('', true);
        if (!@mkdir($outsideRoot, 0775, true) && !is_dir($outsideRoot)) {
            self::fail('Failed to create outside hook root directory');
        }

        try {
            $tool = new SchemaTool(dirname(__DIR__, 2));
            $this->expectException(ToolException::class);
            $this->expectExceptionMessage('allow-root is outside repoRoot');

            $tool->execute(new SchemaOptions(
                action: 'apply',
                from: $fromFile,
                to: $toFile,
                dryRun: true,
                hookPolicy: 'repo',
                hookAllowedRoots: [$outsideRoot]
            ));
        } finally {
            @rmdir($outsideRoot);
        }
    }

    public function testApplyHookPolicyRepoStrictRejectsWorldWritableHook(): void
    {
        [$fromFile, $toFile] = $this->createUsersSnapshots();

        $root = dirname(__DIR__, 2);
        $dir = $root . DIRECTORY_SEPARATOR . 'var' . DIRECTORY_SEPARATOR . 'hook-policy-test';
        @mkdir($dir, 0775, true);

        $hook = $dir . DIRECTORY_SEPARATOR . 'pre.sh';
        if (file_put_contents($hook, "#!/bin/sh\nexit 0\n") === false) {
            self::fail('Failed to write hook script file');
        }
        if (!chmod($hook, 0777)) {
            self::fail('Failed to chmod hook script file');
        }

        try {
            $tool = new SchemaTool($root);
            $this->expectException(ToolException::class);
            $this->expectExceptionMessage('world-writable');
            $tool->execute(new SchemaOptions(
                action: 'apply',
                from: $fromFile,
                to: $toFile,
                dryRun: true,
                preHooks: [$hook],
                hookPolicy: 'repo-strict'
            ));
        } finally {
            @unlink($hook);
            @rmdir($dir);
        }
    }

    public function testApplyHookPolicyRepoStrictRejectsDisallowedShebangInterpreter(): void
    {
        [$fromFile, $toFile] = $this->createUsersSnapshots();

        $root = dirname(__DIR__, 2);
        $dir = $root . DIRECTORY_SEPARATOR . 'var' . DIRECTORY_SEPARATOR . 'hook-policy-test';
        @mkdir($dir, 0775, true);

        $hook = $dir . DIRECTORY_SEPARATOR . 'pre-disallowed-interpreter.sh';
        if (file_put_contents($hook, "#!/usr/bin/python3\nexit 0\n") === false) {
            self::fail('Failed to write hook script file');
        }
        if (!chmod($hook, 0755)) {
            self::fail('Failed to chmod hook script file');
        }

        try {
            $tool = new SchemaTool($root);
            $this->expectException(ToolException::class);
            $this->expectExceptionMessage('interpreter is not allowed');
            $tool->execute(new SchemaOptions(
                action: 'apply',
                from: $fromFile,
                to: $toFile,
                dryRun: true,
                preHooks: [$hook],
                hookPolicy: 'repo-strict'
            ));
        } finally {
            @unlink($hook);
            @rmdir($dir);
        }
    }

    public function testApplyHookPolicyRepoStrictRejectsDisallowedEnvInterpreter(): void
    {
        [$fromFile, $toFile] = $this->createUsersSnapshots();

        $root = dirname(__DIR__, 2);
        $dir = $root . DIRECTORY_SEPARATOR . 'var' . DIRECTORY_SEPARATOR . 'hook-policy-test';
        @mkdir($dir, 0775, true);

        $hook = $dir . DIRECTORY_SEPARATOR . 'pre-disallowed-env.sh';
        if (file_put_contents($hook, "#!/usr/bin/env python3\nexit 0\n") === false) {
            self::fail('Failed to write hook script file');
        }
        if (!chmod($hook, 0755)) {
            self::fail('Failed to chmod hook script file');
        }

        try {
            $tool = new SchemaTool($root);
            $this->expectException(ToolException::class);
            $this->expectExceptionMessage('interpreter is not allowed');
            $tool->execute(new SchemaOptions(
                action: 'apply',
                from: $fromFile,
                to: $toFile,
                dryRun: true,
                preHooks: [$hook],
                hookPolicy: 'repo-strict'
            ));
        } finally {
            @unlink($hook);
            @rmdir($dir);
        }
    }

    public function testApplyHookPolicyRepoStrictRejectsEnvInterpreterPathCommand(): void
    {
        [$fromFile, $toFile] = $this->createUsersSnapshots();

        $root = dirname(__DIR__, 2);
        $dir = $root . DIRECTORY_SEPARATOR . 'var' . DIRECTORY_SEPARATOR . 'hook-policy-test';
        @mkdir($dir, 0775, true);

        $hook = $dir . DIRECTORY_SEPARATOR . 'pre-disallowed-env-path.sh';
        if (file_put_contents($hook, "#!/usr/bin/env /tmp/php\nexit 0\n") === false) {
            self::fail('Failed to write hook script file');
        }
        if (!chmod($hook, 0755)) {
            self::fail('Failed to chmod hook script file');
        }

        try {
            $tool = new SchemaTool($root);
            $this->expectException(ToolException::class);
            $this->expectExceptionMessage('interpreter is not allowed');
            $tool->execute(new SchemaOptions(
                action: 'apply',
                from: $fromFile,
                to: $toFile,
                dryRun: true,
                preHooks: [$hook],
                hookPolicy: 'repo-strict'
            ));
        } finally {
            @unlink($hook);
            @rmdir($dir);
        }
    }

    public function testApplyHookPolicyRepoStrictRejectsEnvDashSInterpreterPathCommand(): void
    {
        [$fromFile, $toFile] = $this->createUsersSnapshots();

        $root = dirname(__DIR__, 2);
        $dir = $root . DIRECTORY_SEPARATOR . 'var' . DIRECTORY_SEPARATOR . 'hook-policy-test';
        @mkdir($dir, 0775, true);

        $hook = $dir . DIRECTORY_SEPARATOR . 'pre-disallowed-env-dash-s-path.sh';
        if (file_put_contents($hook, "#!/usr/bin/env -S /tmp/php -d detect_unicode=0\nexit 0\n") === false) {
            self::fail('Failed to write hook script file');
        }
        if (!chmod($hook, 0755)) {
            self::fail('Failed to chmod hook script file');
        }

        try {
            $tool = new SchemaTool($root);
            $this->expectException(ToolException::class);
            $this->expectExceptionMessage('interpreter is not allowed');
            $tool->execute(new SchemaOptions(
                action: 'apply',
                from: $fromFile,
                to: $toFile,
                dryRun: true,
                preHooks: [$hook],
                hookPolicy: 'repo-strict'
            ));
        } finally {
            @unlink($hook);
            @rmdir($dir);
        }
    }

    public function testApplyHookPolicyRepoStrictAllowsAllowedEnvInterpreter(): void
    {
        [$fromFile, $toFile] = $this->createUsersSnapshots();

        $root = dirname(__DIR__, 2);
        $dir = $root . DIRECTORY_SEPARATOR . 'var' . DIRECTORY_SEPARATOR . 'hook-policy-test';
        @mkdir($dir, 0775, true);

        $hook = $dir . DIRECTORY_SEPARATOR . 'pre-allowed-env.sh';
        if (file_put_contents($hook, "#!/usr/bin/env sh\nexit 0\n") === false) {
            self::fail('Failed to write hook script file');
        }
        if (!chmod($hook, 0755)) {
            self::fail('Failed to chmod hook script file');
        }

        try {
            $tool = new SchemaTool($root);
            $result = $tool->execute(new SchemaOptions(
                action: 'apply',
                from: $fromFile,
                to: $toFile,
                dryRun: true,
                preHooks: [$hook],
                hookPolicy: 'repo-strict'
            ));

            self::assertIsArray($result->applyInfo);
            self::assertCount(1, (array)($result->applyInfo['hooks']['pre'] ?? []));
        } finally {
            @unlink($hook);
            @rmdir($dir);
        }
    }

    public function testApplyHookPolicyRepoStrictSanitizesPathForEnvShebang(): void
    {
        [$fromFile, $toFile] = $this->createUsersSnapshots();

        $root = dirname(__DIR__, 2);
        $dir = $root . DIRECTORY_SEPARATOR . 'var' . DIRECTORY_SEPARATOR . 'hook-policy-test';
        @mkdir($dir, 0775, true);

        $hook = $dir . DIRECTORY_SEPARATOR . 'pre-env-path-sanitized.sh';
        $pathMarker = '/tmp/archetype-hook-path-marker';
        $script = "#!/usr/bin/env sh\n"
            . "case \":\$PATH:\" in\n"
            . "  *\":{$pathMarker}:\"*) exit 23 ;;\n"
            . "esac\n"
            . "exit 0\n";
        if (file_put_contents($hook, $script) === false) {
            self::fail('Failed to write hook script file');
        }
        if (!chmod($hook, 0755)) {
            self::fail('Failed to chmod hook script file');
        }

        $previousPath = getenv('PATH');
        $badPath = $pathMarker . ':/usr/local/bin:/usr/bin:/bin';
        putenv('PATH=' . $badPath);
        $_ENV['PATH'] = $badPath;
        $_SERVER['PATH'] = $badPath;

        try {
            $tool = new SchemaTool($root);
            $result = $tool->execute(new SchemaOptions(
                action: 'apply',
                from: $fromFile,
                to: $toFile,
                dryRun: true,
                preHooks: [$hook],
                hookPolicy: 'repo-strict'
            ));

            self::assertIsArray($result->applyInfo);
            self::assertCount(1, (array)($result->applyInfo['hooks']['pre'] ?? []));
        } finally {
            if ($previousPath === false) {
                putenv('PATH');
                unset($_ENV['PATH'], $_SERVER['PATH']);
            } else {
                putenv('PATH=' . $previousPath);
                $_ENV['PATH'] = $previousPath;
                $_SERVER['PATH'] = $previousPath;
            }
            @unlink($hook);
            @rmdir($dir);
        }
    }

    public function testApplyHookPolicyRepoStrictRejectsDangerousHookEnvVariable(): void
    {
        [$fromFile, $toFile] = $this->createUsersSnapshots();

        $root = dirname(__DIR__, 2);
        $dir = $root . DIRECTORY_SEPARATOR . 'var' . DIRECTORY_SEPARATOR . 'hook-policy-test';
        @mkdir($dir, 0775, true);

        $hook = $dir . DIRECTORY_SEPARATOR . 'pre-dangerous-hook-env.sh';
        if (file_put_contents($hook, "#!/usr/bin/env sh\nexit 0\n") === false) {
            self::fail('Failed to write hook script file');
        }
        if (!chmod($hook, 0755)) {
            self::fail('Failed to chmod hook script file');
        }

        try {
            $tool = new SchemaTool($root);
            $this->expectException(ToolException::class);
            $this->expectExceptionMessage("disallows --hook-env variable: BASH_ENV");
            $tool->execute(new SchemaOptions(
                action: 'apply',
                from: $fromFile,
                to: $toFile,
                dryRun: true,
                preHooks: [$hook],
                hookPolicy: 'repo-strict',
                hookEnvAllowlist: ['BASH_ENV']
            ));
        } finally {
            @unlink($hook);
            @rmdir($dir);
        }
    }

    public function testApplyHookPolicyRepoStrictRejectsPostHookSwapAfterValidation(): void
    {
        [$fromFile, $toFile] = $this->createUsersSnapshots();

        $root = dirname(__DIR__, 2);
        $dir = $root . DIRECTORY_SEPARATOR . 'var' . DIRECTORY_SEPARATOR . 'hook-race-test-' . uniqid('', true);
        if (!@mkdir($dir, 0775, true) && !is_dir($dir)) {
            self::fail('Failed to create hook race test directory');
        }

        $outsideHook = tempnam(sys_get_temp_dir(), 'schema_hook_outside_');
        if ($outsideHook === false) {
            self::fail('Failed to create outside hook script file');
        }
        if (file_put_contents($outsideHook, "#!/bin/sh\nexit 0\n") === false) {
            self::fail('Failed to write outside hook script file');
        }
        if (!chmod($outsideHook, 0755)) {
            self::fail('Failed to chmod outside hook script file');
        }

        $postHook = $dir . DIRECTORY_SEPARATOR . 'post.sh';
        if (file_put_contents($postHook, "#!/bin/sh\nexit 0\n") === false) {
            self::fail('Failed to write post hook script file');
        }
        if (!chmod($postHook, 0755)) {
            self::fail('Failed to chmod post hook script file');
        }

        $preHook = $dir . DIRECTORY_SEPARATOR . 'pre.sh';
        $preHookScript = "#!/bin/sh\n"
            . "set -eu\n"
            . "rm -f " . escapeshellarg($postHook) . "\n"
            . "ln -s " . escapeshellarg($outsideHook) . " " . escapeshellarg($postHook) . "\n"
            . "test -L " . escapeshellarg($postHook) . "\n";
        if (file_put_contents($preHook, $preHookScript) === false) {
            self::fail('Failed to write pre hook script file');
        }
        if (!chmod($preHook, 0755)) {
            self::fail('Failed to chmod pre hook script file');
        }

        try {
            $tool = new SchemaTool($root);
            $this->expectException(ToolException::class);
            $this->expectExceptionMessage('changed after validation');
            $tool->execute(new SchemaOptions(
                action: 'apply',
                from: $fromFile,
                to: $toFile,
                dryRun: true,
                preHooks: [$preHook],
                postHooks: [$postHook],
                hookPolicy: 'repo-strict'
            ));
        } finally {
            @unlink($preHook);
            @unlink($postHook);
            @unlink($outsideHook);
            @rmdir($dir);
        }
    }

    public function testApplyHookContentMutationAfterValidationIsDetected(): void
    {
        [$fromFile, $toFile] = $this->createUsersSnapshots();

        // Post-hook: a simple script whose content the pre-hook will mutate.
        $postHook = $this->writeHookScript("#!/bin/sh\nexit 0\n");

        // Pre-hook: overwrites post-hook content (same inode, same permissions, different hash).
        $preHook = $this->writeHookScript(
            "#!/bin/sh\n"
            . "printf '#!/bin/sh\\necho MUTATED\\nexit 0\\n' > " . escapeshellarg($postHook) . "\n"
            . "exit 0\n"
        );

        $tool = new SchemaTool(dirname(__DIR__, 2));
        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('content changed after validation');

        $tool->execute(new SchemaOptions(
            action: 'apply',
            from: $fromFile,
            to: $toFile,
            dryRun: true,
            preHooks: [$preHook],
            postHooks: [$postHook],
        ));
    }

    public function testApplyHookEnvIsolatedByDefault(): void
    {
        [$fromFile, $toFile] = $this->createUsersSnapshots();
        $captureFile = $this->writeFile();
        $hook = $this->writeHookScript(
            "#!/bin/sh\nprintf '%s' \"\${ARCHETYPE_TEST_SECRET:-}\" > " . escapeshellarg($captureFile) . "\n"
        );

        $prev = getenv('ARCHETYPE_TEST_SECRET');
        putenv('ARCHETYPE_TEST_SECRET=top-secret');
        try {
            $tool = new SchemaTool(dirname(__DIR__, 2));
            $tool->execute(new SchemaOptions(
                action: 'apply',
                from: $fromFile,
                to: $toFile,
                dryRun: true,
                preHooks: [$hook]
            ));
        } finally {
            if ($prev === false) {
                putenv('ARCHETYPE_TEST_SECRET');
            } else {
                putenv('ARCHETYPE_TEST_SECRET=' . $prev);
            }
        }

        self::assertSame('', trim((string)file_get_contents($captureFile)));
    }

    public function testApplyHookEnvCanBeAllowlisted(): void
    {
        [$fromFile, $toFile] = $this->createUsersSnapshots();
        $captureFile = $this->writeFile();
        $hook = $this->writeHookScript(
            "#!/bin/sh\nprintf '%s' \"\${ARCHETYPE_TEST_SECRET:-}\" > " . escapeshellarg($captureFile) . "\n"
        );

        $prev = getenv('ARCHETYPE_TEST_SECRET');
        putenv('ARCHETYPE_TEST_SECRET=top-secret');
        try {
            $tool = new SchemaTool(dirname(__DIR__, 2));
            $tool->execute(new SchemaOptions(
                action: 'apply',
                from: $fromFile,
                to: $toFile,
                dryRun: true,
                preHooks: [$hook],
                hookEnvAllowlist: ['ARCHETYPE_TEST_SECRET']
            ));
        } finally {
            if ($prev === false) {
                putenv('ARCHETYPE_TEST_SECRET');
            } else {
                putenv('ARCHETYPE_TEST_SECRET=' . $prev);
            }
        }

        self::assertSame('top-secret', trim((string)file_get_contents($captureFile)));
    }

    public function testApplyFailsWhenHookScriptDoesNotExist(): void
    {
        [$fromFile, $toFile] = $this->createUsersSnapshots();

        $tool = new SchemaTool(dirname(__DIR__, 2));
        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('Schema pre hook script not found');

        $tool->execute(new SchemaOptions(
            action: 'apply',
            from: $fromFile,
            to: $toFile,
            dryRun: true,
            preHooks: ['/tmp/archetype-missing-hook.sh']
        ));
    }

    public function testApplyFailsWhenHookScriptReturnsNonZero(): void
    {
        [$fromFile, $toFile] = $this->createUsersSnapshots();

        $failingHook = $this->writeHookScript("#!/bin/sh\necho 'boom' 1>&2\nexit 7\n");
        $tool = new SchemaTool(dirname(__DIR__, 2));

        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('Schema pre hook failed');

        $tool->execute(new SchemaOptions(
            action: 'apply',
            from: $fromFile,
            to: $toFile,
            dryRun: true,
            preHooks: [$failingHook]
        ));
    }

    public function testApplyHookFailureCompactsHugeStderrOutput(): void
    {
        [$fromFile, $toFile] = $this->createUsersSnapshots();

        $failingHook = $this->writeHookScript(<<<'SH'
#!/bin/sh
i=0
while [ "$i" -lt 70000 ]; do
  printf 'X' 1>&2
  i=$((i+1))
done
exit 7
SH
        );

        $tool = new SchemaTool(dirname(__DIR__, 2));

        try {
            $tool->execute(new SchemaOptions(
                action: 'apply',
                from: $fromFile,
                to: $toFile,
                dryRun: true,
                preHooks: [$failingHook]
            ));
            $this->fail('Expected ToolException was not thrown');
        } catch (ToolException $e) {
            $message = $e->getMessage();
            self::assertStringContainsString('Schema pre hook failed', $message);
            self::assertStringContainsString('...', $message);
            self::assertLessThan(900, strlen($message));
        }
    }

    public function testApplyHookResultCompactsHugeStdoutOutput(): void
    {
        [$fromFile, $toFile] = $this->createUsersSnapshots();

        $hook = $this->writeHookScript(<<<'SH'
#!/bin/sh
i=0
while [ "$i" -lt 70000 ]; do
  printf 'Y'
  i=$((i+1))
done
exit 0
SH
        );

        $tool = new SchemaTool(dirname(__DIR__, 2));
        $result = $tool->execute(new SchemaOptions(
            action: 'apply',
            from: $fromFile,
            to: $toFile,
            dryRun: true,
            preHooks: [$hook]
        ));

        self::assertCount(1, (array)($result->applyInfo['hooks']['pre'] ?? []));
        $stdout = (string)($result->applyInfo['hooks']['pre'][0]['stdout'] ?? '');
        $stderr = (string)($result->applyInfo['hooks']['pre'][0]['stderr'] ?? '');

        self::assertStringEndsWith('...', $stdout);
        self::assertLessThanOrEqual(515, strlen($stdout));
        self::assertSame('', $stderr);
    }

    public function testApplyFailsWhenHookExceedsTimeout(): void
    {
        [$fromFile, $toFile] = $this->createUsersSnapshots();

        $hook = $this->writeHookScript(<<<'SH'
#!/bin/sh
while :; do :; done
SH
        );

        $tool = new SchemaTool(dirname(__DIR__, 2));
        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('Schema pre hook timed out after 1s');

        $tool->execute(new SchemaOptions(
            action: 'apply',
            from: $fromFile,
            to: $toFile,
            dryRun: true,
            preHooks: [$hook],
            hookTimeoutSeconds: 1
        ));
    }

    public function testHookClosingBothOutputStreamsStillHasADeadline(): void
    {
        $snapshot = $this->writeSnapshot(['driver' => 'pgsql', 'tables' => []]);
        $hook = $this->writeHookScript(<<<'SH'
#!/bin/sh
exec 1>&- 2>&-
exec sleep 2
SH);
        try {
            (new SchemaTool())->execute(new SchemaOptions(
                'apply', from: $snapshot, to: $snapshot, dryRun: true,
                preHooks: [$hook], hookTimeoutSeconds: 1,
            ));
            self::fail('Closing stdout and stderr cannot disable the timeout.');
        } catch (ToolException $error) {
            self::assertSame(ToolException::EXIT_HOOK, $error->exitCode());
            self::assertStringContainsString('Schema pre hook timed out after 1s', $error->getMessage());
        } finally {
            unlink($hook);
            unlink($snapshot);
        }
    }

    public function testHookStreamsHaveSeparateCaptureAndCleanedMessageLimits(): void
    {
        $snapshot = $this->writeSnapshot(['driver' => 'pgsql', 'tables' => []]);
        $capture = $this->writeHookScript(<<<'SH'
#!/bin/sh
printf 'A%65535s' ' '
printf 'B%65536s' ' ' >&2
SH);
        $clean = $this->writeHookScript(<<<'SH'
#!/bin/sh
printf 'C%506s\001\n\000Z' D
printf 'E%507s\001\r\000Z' F >&2
SH);
        try {
            $result = (new SchemaTool())->execute(new SchemaOptions(
                'apply', from: $snapshot, to: $snapshot, dryRun: true, preHooks: [$capture, $clean],
            ));
            [$first, $second] = $result->applyInfo['hooks']['pre'];
            self::assertSame('A', $first['stdout']);
            self::assertSame('B...', $first['stderr']);
            self::assertSame('C' . str_repeat(' ', 505) . 'D\n\0Z', $second['stdout']);
            self::assertSame('E' . str_repeat(' ', 506) . 'F\r\0...', $second['stderr']);
        } finally {
            unlink($capture);
            unlink($clean);
            unlink($snapshot);
        }
    }

    public function testMultipleHooksKeepIndependentTruncationAndStopBeforeReportOnFailure(): void
    {
        $snapshot = $this->writeSnapshot(['driver' => 'pgsql', 'tables' => []]);
        $report = $snapshot . '.report';
        $first = $this->writeHookScript(<<<'SH'
#!/bin/sh
printf '%70000s' ' '
printf '%70000s' X >&2
SH);
        $fail = $this->writeHookScript(<<<'SH'
#!/bin/sh
printf 'one\ntwo\rthree\000end\001' >&2
exit 7
SH);
        $last = $this->writeHookScript("#!/bin/sh\ntouch \"\$0.ran\"\n");
        try {
            $tool = new SchemaTool();
            $result = $tool->execute(new SchemaOptions('apply', from: $snapshot, to: $snapshot, dryRun: true, preHooks: [$first]));
            $entry = $result->applyInfo['hooks']['pre'][0];
            self::assertSame('...', $entry['stdout']);
            self::assertSame('...', $entry['stderr']);
            $tool->execute(new SchemaOptions(
                'apply', from: $snapshot, to: $snapshot, postHooks: [$fail, $last], reportOut: $report,
            ));
            self::fail('Expected the failed hook to stop post processing.');
        } catch (ToolException $error) {
            self::assertSame(ToolException::EXIT_HOOK, $error->exitCode());
            self::assertSame("Schema post hook failed ({$fail}, exit=7): one\\ntwo\\rthree\\0end", $error->getMessage());
            self::assertFileDoesNotExist($report);
            self::assertFileDoesNotExist($last . '.ran');
        } finally {
            foreach ([$snapshot, $first, $fail, $last, $last . '.ran', $report] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }
    }

    public function testApplyHookTimeoutCanBeDisabled(): void
    {
        [$fromFile, $toFile] = $this->createUsersSnapshots();

        $hook = $this->writeHookScript(<<<'SH'
#!/bin/sh
sleep 1
exit 0
SH
        );

        $tool = new SchemaTool(dirname(__DIR__, 2));
        $result = $tool->execute(new SchemaOptions(
            action: 'apply',
            from: $fromFile,
            to: $toFile,
            dryRun: true,
            preHooks: [$hook],
            hookTimeoutSeconds: 0
        ));

        self::assertCount(1, (array)($result->applyInfo['hooks']['pre'] ?? []));
        self::assertSame(0, (int)($result->applyInfo['policy']['hookTimeoutSeconds'] ?? -1));
    }

    public function testApplyHookPolicyRepoStrictRejectsDisabledTimeout(): void
    {
        [$fromFile, $toFile] = $this->createUsersSnapshots();

        $root = dirname(__DIR__, 2);
        $dir = $root . DIRECTORY_SEPARATOR . 'var' . DIRECTORY_SEPARATOR . 'hook-policy-test';
        @mkdir($dir, 0775, true);

        $hook = $dir . DIRECTORY_SEPARATOR . 'pre-timeout-zero.sh';
        if (file_put_contents($hook, "#!/bin/sh\nexit 0\n") === false) {
            self::fail('Failed to write hook script file');
        }
        if (!chmod($hook, 0755)) {
            self::fail('Failed to chmod hook script file');
        }

        try {
            $tool = new SchemaTool($root);
            $this->expectException(ToolException::class);
            $this->expectExceptionMessage("policy 'repo-strict' requires --hook-timeout > 0");

            $tool->execute(new SchemaOptions(
                action: 'apply',
                from: $fromFile,
                to: $toFile,
                dryRun: true,
                preHooks: [$hook],
                hookPolicy: 'repo-strict',
                hookTimeoutSeconds: 0
            ));
        } finally {
            @unlink($hook);
            @rmdir($dir);
        }
    }
}
