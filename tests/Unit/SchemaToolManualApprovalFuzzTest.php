<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Tool\SchemaOptions;
use Archetype\Tool\SchemaTool;
use Archetype\Tool\ToolException;
use PHPUnit\Framework\TestCase;
use Test\Support\SchemaFixtures;

/** @group security */
final class SchemaToolManualApprovalFuzzTest extends TestCase
{
    use SchemaFixtures;

    public function testExplicitApprovalPathIsCheckedEvenWithNoManualSteps(): void
    {
        [$from, $to] = $this->createUsersSnapshots();
        $missing = $from . '.absent';
        $tool = new SchemaTool();
        foreach (['  ' => 'Missing value for --manual-approval-plan', $missing => 'Manual approval plan not found: ' . $missing] as $path => $message) {
            $preview = $tool->execute(new SchemaOptions(
                'apply', from: $from, to: $to, manualApprovalPlan: $path, preflightOnly: true,
            ));
            self::assertSame([$message], $preview->applyInfo['preflight']['reasons']);
            try {
                $tool->execute(new SchemaOptions('apply', from: $from, to: $to, manualApprovalPlan: $path, preHooks: ['absent']));
                self::fail('Expected the approval file to be checked before hooks.');
            } catch (ToolException $error) {
                self::assertSame(24, $error->exitCode());
                self::assertSame($message, $error->getMessage());
            }
        }
    }

    public function testPreflightListsEveryBlockerButExecutionStopsAtTheFirstFailedCheck(): void
    {
        [$from, $to] = $this->renameCandidateSnapshots('public');
        $tool = new SchemaTool();
        $options = [
            'from' => $from, 'to' => $to, 'compatStrict' => true, 'manualStrict' => true,
            'idempotentStrict' => true, 'failOnUnapprovedManual' => true,
        ];
        $result = $tool->execute(new SchemaOptions('apply', ...$options, preflightOnly: true));
        $reasons = $result->applyInfo['preflight']['reasons'];
        self::assertSame([
            'Breaking compatibility changes detected (1): Column dropped: users.name',
            'Non-idempotent SQL diff (1): Statement #1 is not idempotent: ALTER TABLE "users" ADD COLUMN "full_name" text NULL',
            'Manual migration zones detected (2). Dropping column is destructive. Verify migration or archival of users.name.',
            'Missing --manual-approval-plan for --fail-on-unapproved-manual',
            'Manual migration zones require explicit --allow-manual or approved up steps (2). Dropping column is destructive. Verify migration or archival of users.name.',
        ], $reasons);
        foreach ([
            [20, 0, 'compatStrict', false],
            [24, 3, 'failOnUnapprovedManual', false],
            [21, 2, 'manualStrict', false],
            [21, 4, 'allowManual', true],
            [22, 1, 'idempotentStrict', false],
        ] as [$code, $index, $flag, $value]) {
            try {
                $tool->execute(new SchemaOptions('apply', ...$options, dryRun: true));
                self::fail('Expected a policy failure');
            } catch (ToolException $error) {
                self::assertSame($code, $error->exitCode());
                self::assertSame($reasons[$index], $error->getMessage());
            }
            $options[$flag] = $value;
        }
        $accepted = $tool->execute(new SchemaOptions('apply', ...$options, dryRun: true));
        self::assertSame('apply', $accepted->applyInfo['preflight']['decision']);
    }

    public function testApprovalSharesThePlanFieldsButDoesNotRequireTheChainLink(): void
    {
        [$from, $to] = $this->renameCandidateSnapshots('public');
        $tool = new SchemaTool();
        $plan = $this->writeFile();
        $current = $tool->execute(new SchemaOptions('plan', from: $from, to: $to, json: true))->plan;
        self::assertSame('0ded592eac20fd76eb21739dda90e48d59760911', $current['migration']['checksum']);
        $prev = 'm_abcdef123456';
        $linked = $tool->execute(new SchemaOptions('plan', from: $from, to: $to, prev: $prev, json: true))->plan;
        self::assertSame('6b0a98cdd42d21497de42037567ca6759114a838', $linked['migration']['checksum']);
        $migration = &$linked['migration'];
        $migration['up']['manual'][1] = array_reverse($migration['up']['manual'][1], true);
        $migration['down']['risk']['steps'][0] = array_reverse($migration['down']['risk']['steps'][0], true);
        $migration['rollbackPolicy'] = array_reverse($migration['rollbackPolicy'], true);
        $migration['up']['manualSteps'][0]['status'] = 'done';
        $migration['up']['manualSteps'][1]['status'] = 'approved';
        file_put_contents($plan, json_encode($linked, JSON_THROW_ON_ERROR));
        $verified = $tool->execute(new SchemaOptions('plan', out: $plan, from: $from, to: $to, prev: $prev, verify: true));
        self::assertSame($linked, $verified->plan);
        $result = $tool->execute(new SchemaOptions('apply', from: $from, to: $to, dryRun: true,
            failOnUnapprovedManual: true, manualApprovalPlan: $plan));
        self::assertSame(2, $result->applyInfo['manualApproval']['approvedSteps']);

        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('Plan mismatch for');
        $tool->execute(new SchemaOptions('plan', out: $plan, from: $from, to: $to, verify: true));
    }

    /** @dataProvider staleApprovals */
    public function testStaleApprovalStopsBeforeHooksAndExecution(string $change, string $reason): void
    {
        [$from, $to] = $this->renameCandidateSnapshots('public');
        $tool = new SchemaTool();
        $plan = $this->writeFile();
        $document = $tool->execute(new SchemaOptions('plan', from: $from, to: $to, json: true))->plan;
        foreach ($document['migration']['up']['manualSteps'] as &$step) {
            $step['status'] = 'approved';
        }
        unset($step);
        if ($change === 'checksum') {
            // This operation has the same risk and idempotency as adding a column.
            $document['migration']['down']['risk']['steps'][0]['operation'] = 'create_index';
        } elseif ($change === 'missing SQL') {
            $document['migration']['down']['statements'] = [];
        } elseif ($change === 'sql') {
            $input = json_decode(file_get_contents($to), true);
            $input['tables']['users']['columns']['full_name']['type'] = 'varchar(40)';
            file_put_contents($to, json_encode($input, JSON_THROW_ON_ERROR));
        } elseif ($change === 'driver') {
            foreach ([$from, $to] as $snapshot) {
                $input = json_decode(file_get_contents($snapshot), true, flags: JSON_THROW_ON_ERROR);
                $input['driver'] = 'mysql';
                file_put_contents($snapshot, json_encode($input, JSON_THROW_ON_ERROR));
            }
        } elseif ($change === 'no manual') {
            $to = $from;
        } elseif ($change === 'context') {
            $document['migration']['up']['manualSteps'][0]['context']['column'] = 'unrelated';
        }
        file_put_contents($plan, json_encode($document, JSON_THROW_ON_ERROR));
        $options = ['from' => $from, 'to' => $to, 'schema' => $change === 'schema' ? 'tenant' : null,
            'manualApprovalPlan' => $plan, 'failOnUnapprovedManual' => true];
        $preview = $tool->execute(new SchemaOptions('apply', ...$options, preflightOnly: true));
        self::assertSame('block', $preview->applyInfo['preflight']['decision']);
        self::assertStringContainsString($reason, $preview->applyInfo['preflight']['reasons'][0]);
        $this->expectException(ToolException::class);
        $this->expectExceptionMessage($reason);
        $tool->execute(new SchemaOptions('apply', ...$options, preHooks: [$plan . '.missing']));
    }

    public static function staleApprovals(): iterable
    {
        yield ['schema', 'schema mismatch'];
        yield ['driver', 'driver mismatch'];
        yield ['sql', 'does not match current schema diff'];
        yield ['no manual', 'does not match current schema diff'];
        yield ['checksum', 'Plan checksum mismatch'];
        yield ['missing SQL', 'Invalid risk payload for down: expected one step per statement'];
        yield ['context', 'Manual approval plan must cover all manual steps'];
    }

    /** @dataProvider incompleteSteps */
    public function testPlanAndChainRequireExactCoverageBeforeApproval(string $case, bool $chain): void
    {
        [$from, $to] = $this->renameCandidateSnapshots('public');
        $tool = new SchemaTool();
        $plan = $this->writeFile();
        $document = $tool->execute(new SchemaOptions('plan', from: $from, to: $to, json: true))->plan;
        $this->mutateManualStepsByCase($document, $case);
        file_put_contents($plan, json_encode($document, JSON_THROW_ON_ERROR));
        $options = $chain
            ? new SchemaOptions('plan', verifyChain: $plan)
            : new SchemaOptions('plan', from: $from, to: $to, verify: true, out: $plan);
        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('must cover all manual steps');
        $tool->execute($options);
    }

    public static function incompleteSteps(): iterable
    {
        foreach (['duplicate_id', 'truncated', 'extra_step'] as $case) {
            yield $case . ' verify' => [$case, false];
            yield $case . ' verify-chain' => [$case, true];
        }
    }

    /**
     * @dataProvider invalidManualStepsMutationProvider
     */
    public function testFailOnUnapprovedManualRejectsInvalidManualStepsMutations(
        string $case,
        string $expectedMessage
    ): void {
        [$fromFile, $toFile] = $this->renameCandidateSnapshots('public');
        $tool = new SchemaTool(dirname(__DIR__, 2));
        $planFile = $this->writeFile();

        $tool->execute(new SchemaOptions(
            action: 'plan',
            from: $fromFile,
            to: $toFile,
            out: $planFile
        ));

        $plan = json_decode((string)file_get_contents($planFile), true);
        self::assertIsArray($plan);
        self::assertIsArray($plan['migration']['up']['manualSteps'] ?? null);
        self::assertGreaterThan(1, count((array)$plan['migration']['up']['manualSteps']));

        $this->mutateManualStepsByCase($plan, $case);
        file_put_contents($planFile, (string)json_encode($plan));

        $this->expectException(ToolException::class);
        $this->expectExceptionMessage($expectedMessage);

        $tool->execute(new SchemaOptions(
            action: 'apply',
            from: $fromFile,
            to: $toFile,
            dryRun: true,
            failOnUnapprovedManual: true,
            manualApprovalPlan: $planFile
        ));
    }

    public function testFailOnUnapprovedManualAcceptsDoneStatuses(): void
    {
        [$fromFile, $toFile] = $this->renameCandidateSnapshots('public');
        $tool = new SchemaTool(dirname(__DIR__, 2));
        $planFile = $this->writeFile();

        $tool->execute(new SchemaOptions(
            action: 'plan',
            from: $fromFile,
            to: $toFile,
            out: $planFile
        ));

        $plan = json_decode((string)file_get_contents($planFile), true);
        self::assertIsArray($plan);
        self::assertIsArray($plan['migration']['up']['manualSteps'] ?? null);
        foreach ($plan['migration']['up']['manualSteps'] as &$step) {
            if (is_array($step)) {
                $step['status'] = 'done';
            }
        }
        unset($step);
        file_put_contents($planFile, (string)json_encode($plan));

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
    }

    /**
     * @return iterable<string,array{0:string,1:string}>
     */
    public static function invalidManualStepsMutationProvider(): iterable
    {
        yield 'unknown status' => ['status_unknown', 'Invalid plan: migration.up.manualSteps[].status must be pending|approved|done'];
        yield 'missing status' => ['status_missing', 'Invalid plan: migration.up.manualSteps[].status must be pending|approved|done'];
        yield 'duplicate id' => ['duplicate_id', 'duplicate step id'];
        yield 'truncated list' => ['truncated', 'Manual approval plan must cover all manual steps'];
        yield 'type mismatch' => ['type_mismatch', 'Invalid plan: migration.up.manualSteps[].type not found in migration.up.manual'];
        yield 'missing id' => ['missing_id', 'Invalid plan: migration.up.manualSteps[].id must match up_manual_<nnn>'];
        yield 'extra step' => ['extra_step', 'Manual approval plan must cover all manual steps'];
        yield 'non-object step' => ['non_object_step', 'Invalid plan: migration.up.manualSteps entries must be objects'];
    }

    /**
     * @param array<string,mixed> $plan
     */
    private function mutateManualStepsByCase(array &$plan, string $case): void
    {
        $steps = $plan['migration']['up']['manualSteps'] ?? null;
        if (!is_array($steps) || !array_is_list($steps) || $steps === [] || !is_array($steps[0] ?? null)) {
            $this->fail('Expected non-empty manualSteps list for mutation.');
        }

        foreach ($steps as &$step) {
            if (is_array($step)) {
                $step['status'] = 'approved';
            }
        }
        unset($step);

        switch ($case) {
            case 'status_unknown':
                $steps[0]['status'] = 'in_review';
                break;
            case 'status_missing':
                unset($steps[0]['status']);
                break;
            case 'duplicate_id':
                if (!is_array($steps[1] ?? null)) {
                    $this->fail('Expected second manual step for duplicate_id case.');
                }
                $steps[1]['id'] = (string)($steps[0]['id'] ?? 'up_manual_001');
                break;
            case 'truncated':
                $steps = [$steps[0]];
                break;
            case 'type_mismatch':
                $steps[0]['type'] = '__wrong_type__';
                break;
            case 'missing_id':
                unset($steps[0]['id']);
                break;
            case 'extra_step':
                $extra = $steps[0];
                $extra['id'] = 'up_manual_999';
                $extra['status'] = 'approved';
                $steps[] = $extra;
                break;
            case 'non_object_step':
                $steps[0] = 'not-an-object-step';
                break;
            default:
                $this->fail('Unknown mutation case: ' . $case);
        }

        $plan['migration']['up']['manualSteps'] = $steps;
    }
}
