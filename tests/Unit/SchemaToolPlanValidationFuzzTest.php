<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Tool\SchemaOptions;
use Archetype\Tool\SchemaTool;
use Archetype\Tool\ToolException;
use PHPUnit\Framework\TestCase;

/** @group security */
final class SchemaToolPlanValidationFuzzTest extends TestCase
{
    /**
     * @dataProvider invalidPlanMutationProvider
     */
    public function testPlanVerifyRejectsInvalidPlanMutations(string $case, string $expectedMessage): void
    {
        $tool = new SchemaTool(dirname(__DIR__, 2));

        [$fromFile, $toFile] = $this->standardSnapshots();
        if ($case === 'manual_step_bad_id') {
            [$fromFile, $toFile] = $this->manualSnapshots();
        }

        $out = tempnam(sys_get_temp_dir(), 'schema_plan_fuzz_');
        if ($out === false) {
            $this->fail('Failed to create temp file');
        }

        $tool->execute(new SchemaOptions(
            action: 'plan',
            from: $fromFile,
            to: $toFile,
            out: $out
        ));

        $plan = json_decode((string)file_get_contents($out), true);
        self::assertIsArray($plan);

        $this->mutatePlanByCase($plan, $case);

        file_put_contents($out, (string)json_encode($plan));

        $this->expectException(ToolException::class);
        $this->expectExceptionMessage($expectedMessage);

        $tool->execute(new SchemaOptions(
            action: 'plan',
            from: $fromFile,
            to: $toFile,
            out: $out,
            verify: true
        ));
    }

    public function testVerifyChainRejectsBranchingGraph(): void
    {
        [$s0, $s1, $s2, $s3] = $this->chainSnapshots();
        $dir = $this->makeTempDir();
        $out1 = $dir . '/001-plan.json';
        $out2 = $dir . '/002-plan.json';
        $out3 = $dir . '/003-plan.json';

        $tool = new SchemaTool(dirname(__DIR__, 2));
        $first = $tool->execute(new SchemaOptions(
            action: 'plan',
            from: $s0,
            to: $s1,
            out: $out1
        ));
        $firstId = (string)($first->plan['migration']['id'] ?? '');
        self::assertNotSame('', $firstId);

        $tool->execute(new SchemaOptions(
            action: 'plan',
            from: $s1,
            to: $s2,
            out: $out2,
            prev: $firstId
        ));
        $tool->execute(new SchemaOptions(
            action: 'plan',
            from: $s1,
            to: $s3,
            out: $out3,
            prev: $firstId
        ));

        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('branching detected');

        $tool->execute(new SchemaOptions(
            action: 'plan',
            verifyChain: $dir
        ));
    }

    public function testVerifyChainRejectsMultipleBaselines(): void
    {
        [$s0, $s1, $s2] = $this->chainSnapshots();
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
            from: $s1,
            to: $s2,
            out: $out2
        ));

        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('exactly one baseline');

        $tool->execute(new SchemaOptions(
            action: 'plan',
            verifyChain: $dir
        ));
    }

    /**
     * @return iterable<string,array{0:string,1:string}>
     */
    public static function invalidPlanMutationProvider(): iterable
    {
        yield 'version' => ['invalid_version', 'Invalid plan version'];
        yield 'kind' => ['invalid_kind', 'Invalid plan kind'];
        yield 'migration section' => ['missing_migration', 'missing migration section'];
        yield 'checksum format' => ['invalid_checksum', 'Invalid plan checksum'];
        yield 'id format' => ['invalid_id', 'Invalid plan id format'];
        yield 'prev format' => ['invalid_prev', 'Invalid plan prev format'];
        yield 'up list shape' => ['up_not_list', 'migration.statements.up must be list'];
        yield 'down scalar type' => ['down_not_string', 'migration.statements.down must contain only strings'];
        yield 'manual shape' => ['manual_not_array', 'migration.manual must be array'];
        yield 'rollback policy mode' => ['rollback_mode_invalid', 'Invalid rollbackPolicy.mode'];
        yield 'risk summary values' => ['risk_summary_negative', 'summary values must be >= 0'];
        yield 'manual step id format' => ['manual_step_bad_id', 'migration.manualSteps[].id must match manual_<nnn>'];
    }

    /**
     * @param array<string,mixed> $plan
     */
    private function mutatePlanByCase(array &$plan, string $case): void
    {
        switch ($case) {
            case 'invalid_version':
                $plan['version'] = 2;
                break;
            case 'invalid_kind':
                $plan['kind'] = 'unexpected-plan-kind';
                break;
            case 'missing_migration':
                unset($plan['migration']);
                break;
            case 'invalid_checksum':
                $plan['migration']['checksum'] = 'deadbeef';
                break;
            case 'invalid_id':
                $plan['migration']['id'] = 'bad-id';
                break;
            case 'invalid_prev':
                $plan['migration']['prev'] = 'wrong_prev_format';
                break;
            case 'up_not_list':
                $plan['migration']['statements']['up'] = ['k' => 'v'];
                break;
            case 'down_not_string':
                $plan['migration']['statements']['down'] = [1, 2];
                break;
            case 'manual_not_array':
                $plan['migration']['manual'] = 'not-an-array';
                break;
            case 'rollback_mode_invalid':
                $plan['migration']['rollbackPolicy']['mode'] = 'invalid-mode';
                break;
            case 'risk_summary_negative':
                $plan['migration']['risk']['up']['summary']['safe'] = -1;
                break;
            case 'manual_step_bad_id':
                if (isset($plan['migration']['manualSteps'][0]) && is_array($plan['migration']['manualSteps'][0])) {
                    $plan['migration']['manualSteps'][0]['id'] = 'wrong';
                } else {
                    $this->fail('Expected manualSteps[0] to exist for mutation case.');
                }
                break;
            default:
                $this->fail('Unknown mutation case: ' . $case);
        }
    }

    /**
     * @return array{0:string,1:string}
     */
    private function standardSnapshots(): array
    {
        $from = $this->writeSnapshot([
            'driver' => 'pgsql',
            'schema' => 'public',
            'tables' => [],
        ]);
        $to = $this->writeSnapshot([
            'driver' => 'pgsql',
            'schema' => 'public',
            'tables' => [
                'users' => [
                    'columns' => [
                        'id' => ['type' => 'int', 'nullable' => false, 'default' => null],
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
     * @return array{0:string,1:string,2:string,3:string}
     */
    private function chainSnapshots(): array
    {
        $s0 = $this->writeSnapshot([
            'driver' => 'pgsql',
            'schema' => 'public',
            'tables' => [],
        ]);
        $s1 = $this->writeSnapshot([
            'driver' => 'pgsql',
            'schema' => 'public',
            'tables' => [
                'users' => [
                    'columns' => [
                        'id' => ['type' => 'int', 'nullable' => false, 'default' => null],
                    ],
                    'primaryKey' => ['id'],
                    'foreignKeys' => [],
                    'indexes' => [],
                ],
            ],
        ]);
        $s2 = $this->writeSnapshot([
            'driver' => 'pgsql',
            'schema' => 'public',
            'tables' => [
                'users' => [
                    'columns' => [
                        'id' => ['type' => 'int', 'nullable' => false, 'default' => null],
                        'email' => ['type' => 'text', 'nullable' => true, 'default' => null],
                    ],
                    'primaryKey' => ['id'],
                    'foreignKeys' => [],
                    'indexes' => [],
                ],
            ],
        ]);
        $s3 = $this->writeSnapshot([
            'driver' => 'pgsql',
            'schema' => 'public',
            'tables' => [
                'users' => [
                    'columns' => [
                        'id' => ['type' => 'int', 'nullable' => false, 'default' => null],
                        'phone' => ['type' => 'text', 'nullable' => true, 'default' => null],
                    ],
                    'primaryKey' => ['id'],
                    'foreignKeys' => [],
                    'indexes' => [],
                ],
            ],
        ]);

        return [$s0, $s1, $s2, $s3];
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

    private function makeTempDir(): string
    {
        $dir = sys_get_temp_dir() . '/schema_chain_fuzz_' . bin2hex(random_bytes(6));
        if (!mkdir($dir, 0777, true) && !is_dir($dir)) {
            $this->fail('Failed to create temp directory');
        }

        return $dir;
    }
}
