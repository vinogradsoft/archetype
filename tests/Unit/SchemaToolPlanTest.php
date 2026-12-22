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
        self::assertSame(1, $result->plan['version'] ?? null);
        self::assertSame('schema-migration-plan', $result->plan['kind'] ?? null);

        $migration = $result->plan['migration'] ?? null;
        self::assertIsArray($migration);
        self::assertMatchesRegularExpression('/^m_[a-f0-9]{12}$/', (string)($migration['id'] ?? ''));
        self::assertSame(40, strlen((string)($migration['checksum'] ?? '')));
        self::assertSame('pgsql', $migration['driver'] ?? null);
        self::assertSame('public', $migration['schema'] ?? null);
        self::assertSame($fromFile, $migration['source']['from'] ?? null);
        self::assertSame($toFile, $migration['source']['to'] ?? null);
        self::assertIsArray($migration['statements']['up'] ?? null);
        self::assertIsArray($migration['statements']['down'] ?? null);
        self::assertIsArray($migration['risk'] ?? null);
        self::assertSame('recheck', $migration['risk']['up']['overall'] ?? null);
        self::assertSame('manual', $migration['risk']['down']['overall'] ?? null);
        self::assertGreaterThanOrEqual(1, (int)($migration['risk']['up']['summary']['recheck'] ?? 0));
        self::assertGreaterThanOrEqual(1, (int)($migration['risk']['down']['summary']['manual'] ?? 0));
        self::assertIsArray($migration['manualSteps'] ?? null);
        self::assertSame([], $migration['manualSteps'] ?? null);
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

        $manual = $migration['manual'] ?? null;
        self::assertIsArray($manual);
        self::assertNotSame([], $manual);

        $manualSteps = $migration['manualSteps'] ?? null;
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
        self::assertMatchesRegularExpression('/^manual_[0-9]{3,}$/', (string)($renameStep['id'] ?? ''));
        self::assertSame('pending', $renameStep['status'] ?? null);
        self::assertIsArray($renameStep['checklist'] ?? null);
        self::assertNotSame([], $renameStep['checklist'] ?? []);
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
