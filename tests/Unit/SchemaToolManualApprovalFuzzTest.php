<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Tool\SchemaOptions;
use Archetype\Tool\SchemaTool;
use Archetype\Tool\ToolException;
use PHPUnit\Framework\TestCase;

/** @group security */
final class SchemaToolManualApprovalFuzzTest extends TestCase
{
    /**
     * @dataProvider invalidManualStepsMutationProvider
     */
    public function testFailOnUnapprovedManualRejectsInvalidManualStepsMutations(
        string $case,
        string $expectedMessage
    ): void {
        [$fromFile, $toFile] = $this->manualSnapshots();
        $tool = new SchemaTool(dirname(__DIR__, 2));
        $planFile = tempnam(sys_get_temp_dir(), 'schema_manual_fuzz_');
        if ($planFile === false) {
            $this->fail('Failed to create temp file');
        }

        $tool->execute(new SchemaOptions(
            action: 'plan',
            from: $fromFile,
            to: $toFile,
            out: $planFile
        ));

        $plan = json_decode((string)file_get_contents($planFile), true);
        self::assertIsArray($plan);
        self::assertIsArray($plan['migration']['manualSteps'] ?? null);
        self::assertGreaterThan(1, count((array)$plan['migration']['manualSteps']));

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
        [$fromFile, $toFile] = $this->manualSnapshots();
        $tool = new SchemaTool(dirname(__DIR__, 2));
        $planFile = tempnam(sys_get_temp_dir(), 'schema_manual_done_');
        if ($planFile === false) {
            $this->fail('Failed to create temp file');
        }

        $tool->execute(new SchemaOptions(
            action: 'plan',
            from: $fromFile,
            to: $toFile,
            out: $planFile
        ));

        $plan = json_decode((string)file_get_contents($planFile), true);
        self::assertIsArray($plan);
        self::assertIsArray($plan['migration']['manualSteps'] ?? null);
        foreach ($plan['migration']['manualSteps'] as &$step) {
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
        yield 'unknown status' => ['status_unknown', 'Invalid plan: migration.manualSteps[].status must be pending|approved|done'];
        yield 'missing status' => ['status_missing', 'Invalid plan: migration.manualSteps[].status must be pending|approved|done'];
        yield 'duplicate id' => ['duplicate_id', 'duplicate step id'];
        yield 'truncated list' => ['truncated', 'Manual approval plan must cover all manual steps'];
        yield 'type mismatch' => ['type_mismatch', 'Invalid plan: migration.manualSteps[].type not found in migration.manual'];
        yield 'missing id' => ['missing_id', 'Invalid plan: migration.manualSteps[].id must match manual_<nnn>'];
        yield 'extra step' => ['extra_step', 'Manual approval plan must cover all manual steps'];
        yield 'non-object step' => ['non_object_step', 'Invalid plan: migration.manualSteps entries must be objects'];
    }

    /**
     * @param array<string,mixed> $plan
     */
    private function mutateManualStepsByCase(array &$plan, string $case): void
    {
        $steps = $plan['migration']['manualSteps'] ?? null;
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
                $steps[1]['id'] = (string)($steps[0]['id'] ?? 'manual_001');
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
                $extra['id'] = 'manual_999';
                $extra['status'] = 'approved';
                $steps[] = $extra;
                break;
            case 'non_object_step':
                $steps[0] = 'not-an-object-step';
                break;
            default:
                $this->fail('Unknown mutation case: ' . $case);
        }

        $plan['migration']['manualSteps'] = $steps;
    }

    /**
     * @return array{0:string,1:string}
     */
    private function manualSnapshots(): array
    {
        $from = $this->writeSnapshot([
            'driver' => 'pgsql',
            'schema' => 'public',
            'tables' => [
                'users' => [
                    'columns' => [
                        'id' => ['type' => 'int', 'nullable' => false, 'default' => null],
                        'name' => ['type' => 'text', 'nullable' => true, 'default' => null],
                    ],
                    'primaryKey' => ['id'],
                    'foreignKeys' => [],
                    'indexes' => [],
                ],
            ],
        ]);
        $to = $this->writeSnapshot([
            'driver' => 'pgsql',
            'schema' => 'public',
            'tables' => [
                'users' => [
                    'columns' => [
                        'id' => ['type' => 'int', 'nullable' => false, 'default' => null],
                        'full_name' => ['type' => 'text', 'nullable' => true, 'default' => null],
                    ],
                    'primaryKey' => ['id'],
                    'foreignKeys' => [],
                    'indexes' => [],
                ],
            ],
        ]);

        return [$from, $to];
    }

    /**
     * @param array<string,mixed> $snapshot
     */
    private function writeSnapshot(array $snapshot): string
    {
        $file = tempnam(sys_get_temp_dir(), 'schema_');
        if ($file === false) {
            $this->fail('Failed to create temp file');
        }
        if (file_put_contents($file, (string)json_encode($snapshot)) === false) {
            $this->fail('Failed to write snapshot file');
        }

        return $file;
    }
}
