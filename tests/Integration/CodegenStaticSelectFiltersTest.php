<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\Output\GenerationPublisher;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Diagnostics\StatementSql;
use Archetype\Policy\PolicyScopeProvider;
use Archetype\Policy\SqlPolicyScope;
use Archetype\Query\Query;
use PHPUnit\Framework\TestCase;
use Test\Generated\StationFilters\StationFiltersDataAccess;
use Test\Support\SqliteAccess;

final class CodegenStaticSelectFiltersTest extends TestCase
{
    private const string BASE = 'SELECT id FROM stations WHERE ';
    private const string BOTH = '(temperature < 0 OR temperature >= 15)';
    private const string COLD = 'temperature < 0';
    private const string ACTIVE = ' AND org_id = :orgId AND active = 1';
    private const string VISIBLE = self::ACTIVE . ' AND deleted_at IS NULL';
    private const string SORT = ' ORDER BY id DESC LIMIT 2';

    private StationFiltersDataAccess $access;
    private string $source;
    private array $queries = [];

    protected function setUp(): void
    {
        $xml = file_get_contents(__DIR__ . '/../fixtures/xml/codegen/codegen-static-filters.xml');
        $out = dirname(__DIR__, 2) . '/var/generated';
        $mapping = (new MappingCompiler())->compileXml($xml);
        $generated = (new StubGenerator())->generate($mapping);
        $files = GenerationPublisher::publish($generated, $out)->paths;
        $file = $out . '/Test/Generated/StationFilters/StationFiltersDataAccess.php';
        self::assertContains($file, $files);
        $this->source = file_get_contents($file);

        $client = new PdoClient(new SqliteAccess([]));
        $client->update('CREATE TABLE stations (id INTEGER PRIMARY KEY, org_id INT, temperature INT, active INT, deleted_at TEXT)');
        $client->insert(<<<'SQL'
INSERT INTO stations VALUES
(9, 2, -4, 1, NULL), (8, 1, -4, 1, '2020-01-01'), (7, 1, -4, 0, NULL), (6, 1, 16, 1, NULL),
(5, 1, -7, 1, NULL), (4, 2, 18, 1, NULL), (3, 1, -5, 1, NULL), (2, 1, 12, 1, NULL)
SQL);
        $client->setLogger(function (string $kind, string $query, ?array $bind): void {
            $this->queries[] = [$query, $bind];
        });
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $client);
        $this->access = new StationFiltersDataAccess($clients);
    }

    public function testFixedFiltersAreFoldedEvenWithAnOptionalScope(): void
    {
        foreach (['extremes', 'byRange'] as $method) {
            self::assertStringNotContainsString('SqlClauses::append', $this->methodCode($method));
        }
        self::assertStringContainsString(self::BASE . self::BOTH . self::VISIBLE . self::SORT, $this->methodCode('extremes'));
        foreach (['dynamic', 'fragment'] as $method) {
            $code = $this->methodCode($method);
            self::assertSame(1, substr_count($code, 'appendConjunct('));
            $dialect = $method === 'fragment' ? ', dialect: $__syntax' : '';
            self::assertStringContainsString("appendConjunct(\$sql, 'org_id = :orgId AND active = 1 AND deleted_at IS NULL'{$dialect})", $code);
        }
        foreach (['history' => self::ACTIVE, 'restricted' => self::VISIBLE] as $method => $filters) {
            $code = $this->methodCode($method);
            self::assertStringContainsString(self::BASE . self::BOTH . $filters . self::SORT, $code);
            self::assertSame(1, substr_count($code, 'appendWhereClause('));
        }
    }

    public function testExplainKeepsOptionalInputsSeparateFromThePreparedTemplate(): void
    {
        $mapping = (new MappingCompiler())->compileFile(__DIR__ . '/../fixtures/xml/codegen/codegen-static-filters.xml');
        foreach (['history' => self::ACTIVE, 'restricted' => self::VISIBLE] as $id => $filters) {
            $read = $mapping->statement($id);
            $shape = StatementSql::runtimeShape($read);
            $variant = StatementSql::variants($read->sql, null, $id, $shape)['default'];
            self::assertSame($id === 'history' ? 'optional soft-delete filter' : 'runtime policy scope', $variant['runtime']);
            self::assertNull($variant['sql']);
            self::assertSame(self::BASE . self::BOTH . $filters . self::SORT, $variant['template']);
            self::assertSame([['key' => 'orgId', 'source' => 'orgId']], $variant['bindings']);
            self::assertArrayNotHasKey('filters', $variant);
        }
    }

    public function testEachFixedDisjunctionIsGroupedBeforeCombiningDynamicFilters(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
<mapper namespace="Test\Generated\Scoped" globalFilter="active = 1 OR active = 2">
  <select id="filtered" resultType="array" globalFilter="id = #{one} OR id = #{two}">
    SELECT id FROM stations <if test="ordered"> ORDER BY id</if>
  </select>
</mapper>
XML);
        $variant = $mapping->statement('filtered')->sql->primary;
        self::assertSame('(active = 1 OR active = 2) AND (id = :one OR id = :two)', $variant->deferred->predicate);
        self::assertSame(['one' => 'one', 'two' => 'two'], $variant->bindings);
    }

    public function testOneFixedFilterIsAlsoGroupedBeforeRenderingTheMethod(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
<mapper namespace="Test\Generated\Options" globalFilter="active = 1 OR id = #{id}">
  <select id="filtered" resultType="array">
    SELECT id FROM stations <if test="restricted">WHERE org_id = #{owner}</if>
  </select>
</mapper>
XML);
        $statement = $mapping->statement('filtered');
        $variant = StatementSql::variants($statement->sql, null, 'filtered', StatementSql::runtimeShape($statement))['default'];
        self::assertSame(['(active = 1 OR id = :id)'], $variant['deferred']['conditions']);
        $code = (new StubGenerator())->generate($mapping)->all()['Test/Generated/Options/OptionsDataAccess.php'];
        self::assertStringContainsString("appendConjunct(\$sql, '(active = 1 OR id = :id)')", $code);
    }

    public function testTenantValuesAndCollidingFilterNamesAreBoundOnEachCall(): void
    {
        $this->checkQuery($this->access->extremes(1), [6, 5], self::BOTH . self::VISIBLE);
        $this->checkQuery($this->access->extremes(2), [9, 4], self::BOTH . self::VISIBLE, ['orgId' => 2]);
        $this->checkQuery(
            $this->access->byRange(3, (object)['id' => 5], 1),
            [5, 3],
            'id >= :scope__id' . self::ACTIVE . ' AND id <= :scope__id_1 AND deleted_at IS NULL',
            ['scope__id' => 3, 'scope__id_1' => 5, 'orgId' => 1]
        );
    }

    public function testKeywordInAPropertyPathDoesNotIntroduceASetOperator(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
            <mapper namespace="Test\Generated\Filtered" globalFilter="active = 1">
              <select id="stations" resultType="array">
                SELECT id FROM stations WHERE org_id = #{scope.union}
              </select>
            </mapper>
            XML);
        $files = (new StubGenerator())->generate($mapping)->all();
        self::assertStringContainsString(
            'WHERE org_id = :scope__union AND active = 1',
            $files['Test/Generated/Filtered/FilteredDataAccess.php'],
        );
    }

    public function testDynamicAndSubstitutedDisjunctionsAreGroupedBeforeAllPolicies(): void
    {
        $this->checkQuery($this->access->dynamic(false, 1), [5, 3], self::COLD . self::VISIBLE);
        $this->checkQuery($this->access->dynamic(true, 1), [6, 5], self::BOTH . self::VISIBLE);
        $this->checkQuery($this->access->fragment(Query::raw(self::COLD), 1), [5, 3], self::COLD . self::VISIBLE);
        $fragment = Query::raw('temperature < 0 OR temperature >= 15');
        $this->checkQuery($this->access->fragment($fragment, 1), [6, 5], self::BOTH . self::VISIBLE);
    }

    public function testOptionalPoliciesKeepTheirPositionBeforeOrderAndLimit(): void
    {
        $this->checkQuery($this->access->history(1, false), [6, 5], self::BOTH . self::VISIBLE);
        $this->checkQuery($this->access->history(1, true), [8, 6], self::BOTH . self::ACTIVE);
        $scope = $this->createMock(PolicyScopeProvider::class);
        $scope->expects(self::exactly(2))->method('providePolicyScope')->willReturnOnConsecutiveCalls(
            SqlPolicyScope::none(),
            new SqlPolicyScope('id <= :last', ['last' => 5]),
        );
        $this->checkQuery($this->access->restricted(1, $scope), [6, 5], self::BOTH . self::VISIBLE);
        $this->checkQuery(
            $this->access->restricted(1, $scope),
            [5, 3],
            self::BOTH . self::VISIBLE . ' AND id <= :last',
            ['orgId' => 1, 'last' => 5]
        );
    }

    /**
     * @group security
     * @dataProvider conflictingPolicyKeys
     */
    public function testPolicyCannotReplaceAnExistingTenantBinding(string $key, string $exception): void
    {
        $scope = $this->createStub(PolicyScopeProvider::class);
        $scope->method('providePolicyScope')->willReturnCallback(
            static fn() => new SqlPolicyScope('id > 0', [$key => 2]),
        );
        try {
            $rows = $this->access->restricted(1, $scope);
        } catch (\InvalidArgumentException|\RuntimeException $error) {
            self::assertInstanceOf($exception, $error);
            self::assertStringContainsString('Policy scope binding key', $error->getMessage());
            self::assertSame([], $this->queries);
            return;
        }
        self::fail('Expected rejection before SELECT, got IDs ' . implode(', ', array_column($rows, 'id')));
    }

    public static function conflictingPolicyKeys(): iterable
    {
        yield 'bare' => ['orgId', \RuntimeException::class];
        yield 'prefixed' => [':orgId', \RuntimeException::class];
        yield 'second colon' => ['::orgId', \InvalidArgumentException::class];
    }

    private function checkQuery(array $rows, array $ids, string $predicate, array $bind = ['orgId' => 1]): void
    {
        self::assertSame([[self::BASE . $predicate . self::SORT, $bind]], $this->queries);
        self::assertSame($ids, array_column($rows, 'id'));
        $this->queries = [];
    }

    private function methodCode(string $name): string
    {
        $method = new \ReflectionMethod($this->access, $name);
        $start = $method->getStartLine() - 1;
        return implode("\n", array_slice(explode("\n", $this->source), $start, $method->getEndLine() - $start));
    }
}
