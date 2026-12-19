<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Criteria\ExampleCriteria\UserCriteria;
use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use PHPUnit\Framework\TestCase;

final class CodegenCriteriaIntegrationTest extends TestCase
{
    private function criteria(): UserCriteria
    {
        $mapping = (new MappingCompiler())->compileFile($this->rootPath('tests/fixtures/xml/codegen/codegen-criteria.xml'));
        foreach ((new StubGenerator())->write($mapping, $this->rootPath('var/generated')) as $file) {
            require_once $file;
        }
        return new UserCriteria();
    }

    public function testCriteriaReservesColonPrefixedPdoNamesForEveryCondition(): void
    {
        $base = 'SELECT id FROM users WHERE id NOT IN (:__crit1, :__crit2, :__crit3, :__crit4)';
        $bind = [':__crit1' => null, '__crit2' => 7, ':__crit3' => 8, ':__crit4' => 9];
        $query = $this->criteria()->whereIdEq(2)->whereIdBetween(1, 3)->whereIdIn([2])->apply($base, $bind);
        self::assertSame($bind + ['__crit1_1' => 2, '__crit2_1' => 1, '__crit3_1' => 3, '__crit4_1' => 2], $query['bind']);
    }

    public function testCriteriaApplyUsesSqlColumnsAndPreservesTheOriginalBindings(): void
    {
        $base = 'SELECT id FROM users WHERE tenant_id = :__crit1';
        $criteria = $this->criteria()
            ->whereIdEq(5)->whereIdNe(6)->whereIdGt(0)->whereIdGte(1)->whereIdLt(10)->whereIdLte(9)
            ->whereIdBetween(3, 7)->whereIdIn([4, 5])->whereEmailLike('%example.org')
            ->whereStatusIsNotNull()->orderByEmailDesc()->limit(3)->offset(1);
        self::assertSame([
            'sql' => $base . ' AND id = :__crit1_1 AND id <> :__crit2 AND id > :__crit3 AND id >= :__crit4'
                . ' AND id < :__crit5 AND id <= :__crit6 AND id BETWEEN :__crit7 AND :__crit8'
                . ' AND id IN (:__crit9, :__crit10) AND email LIKE :__crit11 AND status IS NOT NULL'
                . ' ORDER BY email DESC LIMIT 3 OFFSET 1',
            'bind' => ['__crit1' => 42, '__crit1_1' => 5, '__crit2' => 6, '__crit3' => 0, '__crit4' => 1,
                '__crit5' => 10, '__crit6' => 9, '__crit7' => 3, '__crit8' => 7, '__crit9' => 4,
                '__crit10' => 5, '__crit11' => '%example.org'],
        ], $criteria->apply($base, ['__crit1' => 42]));
        self::assertSame([
            'sql' => 'SELECT id FROM users WHERE status IS NULL AND 1=0',
            'bind' => [],
        ], (new UserCriteria())->whereStatusIsNull()->whereIdIn([])->apply('SELECT id FROM users'));
    }

    public function testCriteriaClassAndSelectWiringAreGenerated(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-criteria.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping);

        $criteriaPath = 'Archetype/Codegen/Criteria/ExampleCriteria/UserCriteria.php';
        $this->assertArrayHasKey($criteriaPath, $files);
        $criteriaCode = $files[$criteriaPath];
        $this->assertStringContainsString('final class UserCriteria', $criteriaCode);
        $this->assertStringContainsString('function whereIdEq', $criteriaCode);
        $this->assertStringContainsString('function whereEmailLike', $criteriaCode);
        $this->assertStringContainsString('function orderByEmailDesc', $criteriaCode);
        $this->assertStringContainsString('function limit', $criteriaCode);
        $this->assertStringContainsString('function offset', $criteriaCode);

        $dataAccessPath = 'Archetype/Codegen/Criteria/ExampleCriteria/ExampleCriteriaDataAccess.php';
        $this->assertArrayHasKey($dataAccessPath, $files);
        $dataAccessCode = $files[$dataAccessPath];
        $methodBlock = $this->extractMethodBlock($dataAccessCode, 'findUsers');
        $this->assertStringContainsString('->apply($sql', $methodBlock);
    }

    private function extractMethodBlock(string $code, string $method): string
    {
        $needle = "public function {$method}";
        $start = strpos($code, $needle);
        if ($start === false) {
            $this->fail("Method not found: {$method}");
        }
        $next = strpos($code, "\n    public function ", $start + strlen($needle));
        if ($next === false) {
            return substr($code, $start);
        }
        return substr($code, $start, $next - $start);
    }

    private function rootPath(string $relative): string
    {
        $root = dirname(__DIR__, 2);
        return rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relative;
    }
}
