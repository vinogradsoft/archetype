<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Tool\SchemaOptions;
use Archetype\Tool\SchemaTool;
use Archetype\Tool\ToolException;
use PHPUnit\Framework\TestCase;
use Test\Support\SchemaFixtures;

/** @group security */
final class SchemaToolPlanValidationFuzzTest extends TestCase
{
    use SchemaFixtures;

    /**
     * @dataProvider invalidPlanMutationProvider
     */
    public function testPlanVerifyRejectsInvalidPlanMutations(string $case, string $expectedMessage): void
    {
        $tool = new SchemaTool(dirname(__DIR__, 2));

        [$fromFile, $toFile] = $case === 'manual_step_bad_id'
            ? $this->renameCandidateSnapshots('public')
            : $this->createUsersSnapshots('public');

        $out = $this->writeFile();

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
        [$s0, $s1] = $this->createUsersSnapshots('public');
        $s2 = $this->usersSnapshot('email', 'public');
        $s3 = $this->usersSnapshot('phone', 'public');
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
        [$s0, $s1] = $this->createUsersSnapshots('public');
        $s2 = $this->usersSnapshot('email', 'public');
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
        yield 'up scalar' => ['up_scalar', 'migration.statements.up must be list'];
        yield 'missing down' => ['missing_down', 'migration.statements.down must be list'];
        yield 'down scalar type' => ['down_not_string', 'migration.statements.down must contain only strings'];
        yield 'manual shape' => ['manual_not_array', 'migration.manual must be array'];
        yield 'rollback policy mode' => ['rollback_mode_invalid', 'Invalid rollbackPolicy.mode'];
        yield 'risk summary values' => ['risk_summary_negative', 'summary values must be >= 0'];
        yield 'risk belongs to different SQL' => ['risk_statement', 'Invalid risk payload for up'];
        yield 'downgraded risk' => ['risk_downgraded', 'Invalid risk payload for down'];
        yield 'wrong idempotency' => ['idempotent', 'idempotent'];
        yield 'schema is a number' => ['invalid_schema_type', 'migration.schema must be a string'];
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
            case 'up_scalar':
                $plan['migration']['statements']['up'] = 'not a list';
                break;
            case 'missing_down':
                unset($plan['migration']['statements']['down']);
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
            case 'risk_statement':
                $plan['migration']['risk']['up']['steps'][0]['statement'] = 'unrelated';
                break;
            case 'risk_downgraded':
                $plan['migration']['risk']['down']['overall'] = 'safe';
                $plan['migration']['risk']['down']['steps'][0]['level'] = 'safe';
                $plan['migration']['risk']['down']['summary'] = ['safe' => 1, 'recheck' => 0, 'manual' => 0];
                break;
            case 'idempotent':
                $plan['migration']['idempotent'] = false;
                break;
            case 'invalid_schema_type':
                $plan['migration']['schema'] = 0;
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
}
