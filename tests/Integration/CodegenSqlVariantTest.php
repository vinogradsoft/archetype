<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use Archetype\Database\Client;
use Archetype\Database\ClientRegistry;
use Archetype\Database\ClientRegistryInterface;
use Archetype\Database\PdoClient;
use Archetype\Database\ProviderCapabilities;
use Archetype\Database\ProviderCapabilitiesProvider;
use Archetype\Diagnostics\StatementSql;
use Archetype\Query\RawExpression;
use Archetype\Sql\SqlDialect;
use PHPUnit\Framework\TestCase;
use Test\Generated\Variants\VariantsDataAccess;
use Test\Generated\Variants\VariantsRegistry;
use Test\Support\SqliteAccess;

interface VariantClient extends Client, ProviderCapabilitiesProvider {}

interface MysqlOptionsRepository
{
    public function search(
        \Test\Generated\MysqlOptions\Fields $fields,
        \Test\Generated\MysqlOptions\Page $page,
    ): array;
}

final class CodegenSqlVariantTest extends TestCase
{
    public function testPostgresKeepsNestedSpansThroughStaticAndDeferredFilters(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
<mapper namespace="Test\Generated\NestedScopes" tenantColumn="tenant_id" tenantParam="tenant">
  <select id="read" resultType="array">SELECT s.offset FROM samples s /* a /* b */ ORDER   BY fake */ ORDER BY s.offset</select>
  <select id="find" resultType="array" globalFilter="active /* a /* b */ :id ${x} OR */ = #{scope.active}">
    SELECT s.offset FROM samples s /* a /* b */ ORDER   BY fake */
    <where><if test="threshold != null">s.offset &gt; #{threshold}</if></where> ORDER BY s.offset
  </select>
  <insert id="add">INSERT INTO samples (v) VALUES (#{n})
    <selectKey resultType="int">SELECT 5 /* a /* b */ #{ghost} */ + #{n}</selectKey>
  </insert>
</mapper>
XML, dialect: SqlDialect::PgSql);
        $plan = $mapping->statement('find')->sql;
        self::assertSame('standard', $plan->primary->lexerMode);
        self::assertSame(['scope__active' => 'scope.active', 'tenant' => 'tenant'], $plan->primary->bindings);
        self::assertSame(['n' => 'n'], $mapping->statement('add')->sql->selectKey->primary->bindings);
        foreach ((new StubGenerator())->write($mapping, dirname(__DIR__, 2) . '/var/generated') as $file) {
            require_once $file;
        }
        $client = $this->recordingClient(false);
        $client->expects(self::never())->method('providerCapabilities');
        $registry = new ClientRegistry();
        $registry->register('default', static fn() => $client);
        $access = new $mapping->symbols->dataAccess($registry);
        $access->read(2);
        $head = 'SELECT s.offset FROM samples s /* a /* b */ ORDER   BY fake */ WHERE ';
        $tail = 'tenant_id = :tenant';
        $order = ' ORDER BY s.offset';
        self::assertSame([$head . $tail . $order, ['tenant' => 2]], $this->calls[0]);
        self::assertSame($this->calls[0][0], StatementSql::staticSql($mapping->statement('read')->sql, 'read', SqlDialect::PgSql));
        $filter = ' AND active /* a /* b */ :id ${x} OR */ = :scope__active';
        foreach ([null, 5] as $threshold) {
            $access->find(tenant: 2, threshold: $threshold, scope: (object)['active' => 1]);
            $where = $threshold === null ? '' : 's.offset > :threshold AND ';
            $args = $threshold === null ? [] : ['threshold' => 5];
            self::assertSame([$head . $where . $tail . $filter . $order, $args + ['scope__active' => 1, 'tenant' => 2]],
                end($this->calls));
        }
    }

    public function testRawQueryNeedsKnownRulesOnlyWhenThePolicyDependsOnThem(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
<mapper namespace="Test\Generated\RawScope" tenantColumn="tenant_id" tenantParam="tenant">
  <select id="read" resultType="array" textSubstitution="raw">SELECT id FROM samples WHERE ${condition}</select>
</mapper>
XML);
        foreach ((new StubGenerator())->write($mapping, dirname(__DIR__, 2) . '/var/generated') as $file) {
            require_once $file;
        }
        $registry = new ClientRegistry();
        $pg = $this->recordingClient(false, true);
        $registry->register('default', static fn() => $pg);
        $condition = new RawExpression('id /* a /* b */ :id ORDER BY fake */ = :id', ['id' => 8]);
        $access = new $mapping->symbols->dataAccess($registry);
        $access->read(tenant: 2, condition: $condition);
        self::assertSame([
            'SELECT id FROM samples WHERE id /* a /* b */ :id ORDER BY fake */ = :__text_0_0_id AND tenant_id = :tenant',
            ['tenant' => 2, '__text_0_0_id' => 8],
        ], $this->calls[0]);

        $unknown = $this->createMock(Client::class);
        $unknown->expects(self::once())->method('select')
            ->with('SELECT id FROM samples WHERE id = 8 AND tenant_id = :tenant', ['tenant' => 2])->willReturn([]);
        $registry = new ClientRegistry();
        $registry->register('default', static fn() => $unknown);
        $access = new $mapping->symbols->dataAccess($registry);
        $access->read(tenant: 2, condition: 'id = 8');
        foreach ([$condition, 'id = [ORDER BY]', 'id = 8 # ORDER BY fake', 'id = 8 --ORDER BY fake'] as $value) {
            try {
                $access->read(tenant: 2, condition: $value);
                self::fail('Expected an unknown dialect error before calling the client');
            } catch (\RuntimeException $error) {
                self::assertStringContainsString('dialect', $error->getMessage());
                self::assertStringNotContainsString('fake', $error->getMessage());
            }
        }
    }

    private const string XML = <<<'XML'
<mapper namespace="Test\Generated\Variants">
  <select id="dash" resultType="array">SELECT 5 --2 + #{p}</select>
  <select id="hash" resultType="array">SELECT 5 # 2 + #{p}</select>
  <select id="portable" resultType="array">SELECT 5 -- 2 + #{p}</select>
  <select id="dashComment" resultType="array">SELECT 5 --note don't consume the next line
    + #{p}</select>
  <select id="hashComment" resultType="array">SELECT #{start} # don't consume the next line
    + #{p}</select>
  <select id="twoComments" resultType="array">SELECT 5 --note don't
    + #{p} AS total --note don't</select>
  <select id="twoHashComments" resultType="array">SELECT 5 <if test="flag"># don't
    + #{p} AS total # don't</if></select>
  <select id="multiline" resultType="array">SELECT #{a} --2 + 'one
    + #{input.value} --2 + ' + #{b}</select>
  <select id="dashDynamic" resultType="array">SELECT 5 --2 /* valid in both branches */
    <if test="flag"> + #{p}</if></select>
  <select id="repeatValue" resultType="array">SELECT #{p} --2 + #{p}</select>
  <select id="property" resultType="array">SELECT 5 --2 + #{input.value}</select>
  <select id="identifier" resultType="array" textSubstitution="identifier">SELECT 5 --2 + ${input.value}</select>
  <select id="collision" resultType="array" globalFilter="id = #{input__value}">
    SELECT 5 --2 + #{input.value}
    FROM users
  </select>
  <select id="filter" resultType="array" globalFilter="id = #{p} --2 + #{x}">
    SELECT id FROM users
  </select>
  <select id="quoted" resultType="array">SELECT '--2 + :p' /* :p */ --2 + #{p}</select>
  <select id="branch" resultType="array">
    SELECT 5 <choose><when test="flag">--2 + #{input.value}</when><otherwise># 2 + #{p}</otherwise></choose>
  </select>
  <select id="computed" resultType="array">
    <bind name="raw" value="input.value"/>
    <bind name="clean" value="trim(raw)"/>
    SELECT 5 --2 + #{clean}
  </select>
  <select id="loop" resultType="array">
    SELECT
    <foreach collection="items" item="entry" separator="," empty="5 --2 + #{fallback.value}">
      <bind name="number" value="entry.extra"/>
      #{entry.id} --2 + #{number}
    </foreach>
  </select>
  <select id="conditional" resultType="array" textSubstitution="identifier">
    SELECT 5 <if test="flag">--2 + ${input.value}</if>
  </select>
  <update id="bulk" bulkParam="rows">UPDATE users SET n = #{rows.n} --2 + #{rows.extra}</update>
  <insert id="insertRow">
    INSERT INTO users(n) VALUES(#{p})
    <selectKey resultType="int">SELECT 5 --2 + #{p}</selectKey>
  </insert>
</mapper>
XML;

    private array $calls = [];

    public static function setUpBeforeClass(): void
    {
        $mapping = (new MappingCompiler())->compileXml(self::XML);
        foreach ((new StubGenerator())->write($mapping, dirname(__DIR__, 2) . '/var/generated') as $file) {
            require_once $file;
        }
    }

    public static function targets(): iterable
    {
        foreach (SqlDialect::cases() as $target) {
            yield $target->value => [$target, in_array($target, [SqlDialect::MySql, SqlDialect::MariaDb], true)];
        }
    }

    public function testClientsWithoutDialectInformationExecuteOnlyThePrimaryQuery(): void
    {
        $legacy = $this->createMock(Client::class);
        $unknown = $this->createMock(VariantClient::class);
        $unknown->expects(self::once())->method('providerCapabilities')->willReturn(ProviderCapabilities::allEnabled());
        foreach ([$legacy, $unknown] as $client) {
            $client->expects(self::once())->method('select')
                ->with(self::callback(static fn(string $sql): bool => trim($sql) === 'SELECT 5'), null)
                ->willReturn([['value' => 5]]);
            self::assertSame([['value' => 5]], $this->access($client)->dash(7));
        }
    }

    public function testSharedLexicalRulesDoNotImplyTheSameLockSyntax(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
<mapper namespace="Test\Generated\UnknownDialect">
  <select id="read" resultType="array" lock="share">SELECT 5 --2 + #{p}</select>
</mapper>
XML);
        $plan = $mapping->statement('read')->sql;
        self::assertNotSame($plan->primary, $plan->forDialect(SqlDialect::MySql));
        self::assertSame($plan->primary, $plan->forDialect(null));
        self::assertSame('FOR SHARE', $plan->lockFor(null));
        self::assertSame($plan->forDialect(SqlDialect::MySql), $plan->forDialect(SqlDialect::MariaDb));
        self::assertSame('FOR SHARE', $plan->lockFor(SqlDialect::MySql));
        self::assertSame('LOCK IN SHARE MODE', $plan->lockFor(SqlDialect::MariaDb));
    }

    /** @dataProvider targets */
    public function testBuildTargetRetainsExactlyTheAutomaticBranchAndAllSignatures(SqlDialect $target, bool $mysql): void
    {
        $compiler = new MappingCompiler();
        $automatic = $compiler->compileXml(self::XML);
        $fixed = $compiler->compileXml(self::XML, dialect: $target);
        self::assertSame($target, $fixed->dialect);
        $expected = $actual = [];
        foreach ($automatic->statements as $id => $statement) {
            $plan = $statement->sql;
            $expected[$id] = [$plan->keys, $plan->forDialect($target), [], $plan->selectKey?->forDialect($target), $plan->selectKey === null ? null : []];
            $chosen = $fixed->statement($id)->sql;
            $actual[$id] = [$chosen->keys, $chosen->primary, $chosen->alternatives, $chosen->selectKey?->primary, $chosen->selectKey?->alternatives];
        }
        self::assertEquals($expected, $actual);
        $generator = new StubGenerator();
        $automaticFiles = $generator->generate($automatic);
        $fixedFiles = $generator->generate($fixed);
        $file = 'Test/Generated/Variants/VariantsDataAccess.php';
        self::assertStringContainsString('->lexerMode', $automaticFiles[$file]);
        self::assertStringNotContainsString('->lexerMode', $fixedFiles[$file]);
        self::assertStringContainsString('FEATURE_BULK', $fixedFiles[$file]);
        preg_match_all('/public function [^\n]+/', $automaticFiles[$file], $before);
        preg_match_all('/public function [^\n]+/', $fixedFiles[$file], $after);
        self::assertNotEmpty($before[0]);
        self::assertSame($before[0], $after[0]);
        unset($fixedFiles[$file], $automaticFiles[$file]);
        self::assertSame($automaticFiles, $fixedFiles);
    }

    /** @dataProvider targets */
    public function testFixedSqlExecutesWithoutLookingUpTheDialect(SqlDialect $target, bool $mysql): void
    {
        $namespace = 'Test\Generated\Known' . $target->name;
        $xml = str_replace('Test\Generated\Variants', $namespace, self::XML);
        $mapping = (new MappingCompiler())->compileXml($xml, dialect: $target);
        foreach ((new StubGenerator())->write($mapping, dirname(__DIR__, 2) . '/var/generated') as $file) {
            require_once $file;
        }
        $client = $this->createMock(VariantClient::class);
        $client->expects(self::never())->method('providerCapabilities');
        $client->method('select')->willReturnCallback(function (string $sql, ?array $params = null): array {
            $this->calls[] = [trim($sql), $params];
            return [];
        });
        $registry = new ClientRegistry();
        $registry->register('default', static fn() => $client);
        $class = $namespace . '\Known' . $target->name . 'DataAccess';
        $access = new $class($registry);
        $input = (object)($mysql ? ['value' => ' 8 '] : []);
        $access->dash(7);
        $access->__selectKeyForInsertRow(7);
        $access->computed($input);
        $access->loop(items: [], fallback: $input);
        $dash = $mysql ? ['SELECT 5 --2 + :p', ['p' => 7]] : ['SELECT 5', null];
        self::assertSame($dash, $this->calls[0]);
        self::assertSame($dash, $this->calls[1]);
        self::assertSame($mysql ? ['clean' => '8'] : null, $this->calls[2][1]);
        self::assertSame($mysql ? ['fallback__value' => ' 8 '] : null, $this->calls[3][1]);
    }

    private function access(Client $client): VariantsDataAccess
    {
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $client);
        return new VariantsDataAccess($clients);
    }

    /** @dataProvider targets */
    public function testStaticAndDynamicStatementsDispatchAllLexicalModesOnce(SqlDialect $target, bool $mysql): void
    {
        $namespace = 'Test\Generated\Variants' . $target->name;
        $mapping = (new MappingCompiler())->compileXml(<<<XML
<mapper namespace="{$namespace}">
  <select id="read" resultType="array">SELECT [#{value}] --2 + #{extra}</select>
  <select id="dynamic" resultType="array">SELECT [#{value}] <if test="flag">+ 1 </if>--2 + #{extra}</select>
</mapper>
XML);
        foreach ((new StubGenerator())->write($mapping, dirname(__DIR__, 2) . '/var/generated') as $file) {
            require_once $file;
        }
        $client = $this->createMock(VariantClient::class);
        $client->expects(self::exactly(2))->method('providerCapabilities')->willReturn(
            new ProviderCapabilities(true, true, true, true, true, true, true, dialect: $target)
        );
        $client->expects(self::exactly(2))->method('select')->willReturnCallback(function (string $sql, ?array $params) {
            $this->calls[] = [trim($sql), $params];
            return [];
        });
        $registry = new ClientRegistry();
        $registry->register('default', static fn() => $client);
        $class = $mapping->symbols->dataAccess;
        $access = new $class($registry);
        $access->read(value: 2, extra: 3);
        $access->dynamic(flag: true, value: 2, extra: 3);
        $sql = $target === SqlDialect::Sqlite ? 'SELECT [#{value}]' : 'SELECT [:value]';
        $suffix = $mysql ? ' --2 + :extra' : '';
        $params = match (true) {
            $mysql => ['value' => 2, 'extra' => 3],
            $target === SqlDialect::Sqlite => null,
            default => ['value' => 2],
        };
        self::assertSame([[$sql . $suffix, $params], [$sql . ' + 1' . $suffix, $params]], $this->calls);
    }

    public function testGeneratedRegistryAndAccessRequireOnlyClientLookup(): void
    {
        $client = new PdoClient(new SqliteAccess([]));
        $lookup = $this->createMock(ClientRegistryInterface::class);
        $lookup->expects(self::exactly(2))->method('get')->with('default')->willReturn($client);
        $mapper = VariantsRegistry::create($lookup);
        self::assertSame(5, array_values($mapper->dash(10)[0])[0]);
        self::assertSame(5, array_values((new VariantsDataAccess($lookup))->dash(10)[0])[0]);
    }

    private function recording(bool $mysql): VariantsDataAccess
    {
        return $this->access($this->recordingClient($mysql));
    }

    private function recordingClient(bool $mysql, bool $expectSingleChoice = false): VariantClient
    {
        $client = $this->createMock(VariantClient::class);
        $client->expects($expectSingleChoice ? self::once() : self::any())->method('providerCapabilities')->willReturn(
            new ProviderCapabilities(true, true, true, true, true, true, true, dialect: $mysql ? SqlDialect::MySql : SqlDialect::PgSql)
        );
        foreach (['select', 'update'] as $method) {
            $client->method($method)->willReturnCallback(function (string $sql, ?array $params = null): array {
                $this->calls[] = [trim($sql), $params];
                return ['rowCount' => 1];
            });
        }
        return $client;
    }

    public function testSQLiteIgnoresCommentedPlaceholdersAndNeverReadsTheirProperties(): void
    {
        $access = $this->access(new PdoClient(new SqliteAccess([])));
        foreach ([$access->dash(10), $access->portable(), $access->property(new \stdClass()),
            $access->identifier(new \stdClass()), $access->__selectKeyForInsertRow(10)] as $rows) {
            self::assertSame(5, array_values($rows[0])[0]);
        }
        self::assertSame(10, (int)array_values($access->repeatValue(10)[0])[0]);
    }

    public function testAnUnfinishedCommentCannotCrossATagForTheSelectedDialect(): void
    {
        $xml = <<<'XML'
<mapper namespace="Test\Generated\Comment">
  <select id="dash" resultType="array">SELECT 5 --note /*
    <if test="flag"> + #{p}</if></select>
</mapper>
XML;
        $compiler = new MappingCompiler();
        $mapping = $compiler->compileXml($xml, dialect: SqlDialect::Sqlite);
        self::assertSame(['p', 'flag'], $mapping->mapper->getStatement('dash')->getParamOrder());
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('dynamic tag boundary');
        $compiler->compileXml($xml, dialect: SqlDialect::MySql);
    }

    public function testDialectCommentsCannotHideBindingsOnTheNextLine(): void
    {
        $access = $this->access(new PdoClient(new SqliteAccess([])));
        self::assertSame(12, array_values($access->dashComment(7)[0])[0]);
        self::assertSame(12, array_values($access->dashDynamic(flag: true, p: 7)[0])[0]);
        $mysql = $this->recording(true);
        $mysql->hashComment(5, 7);
        self::assertSame('SELECT :start + :p', preg_replace('/\s+/', ' ', $this->calls[0][0]));
        self::assertSame(['start' => 5, 'p' => 7], $this->calls[0][1]);
    }

    public function testQuotesInSeparateCommentsDoNotFormAMultilineLiteral(): void
    {
        $access = $this->access(new PdoClient(new SqliteAccess([])));
        self::assertSame(12, $access->twoComments(7)[0]['total']);
        $this->recording(true)->twoHashComments(flag: true, p: 7);
        self::assertSame('SELECT 5 + :p AS total', preg_replace('/\s+/', ' ', $this->calls[0][0]));
        self::assertSame(['p' => 7], $this->calls[0][1]);
    }

    public function testTheSameTokenCanBeBoundOrLiteralInDifferentDialects(): void
    {
        $access = $this->access(new PdoClient(new SqliteAccess([])));
        self::assertSame(12, array_values($access->multiline(5, (object)['value' => 7], 9)[0])[0]);
        $this->recording(true)->multiline(5, new \stdClass(), 9);
        self::assertStringContainsString("'one\n    + #{input.value} --2 + '", $this->calls[0][0]);
        self::assertSame(['a' => 5, 'b' => 9], $this->calls[0][1]);
    }

    /** @dataProvider providers */
    public function testStaticBindingsAreSelectedWithSql(bool $mysql): void
    {
        $access = $this->recording($mysql);
        $access->dash(10);
        $access->hash(10);
        $access->portable();
        $access->repeatValue(10);
        $access->quoted(10);
        $access->__selectKeyForInsertRow(10);
        $dash = $mysql ? ['SELECT 5 --2 + :p', ['p' => 10]] : ['SELECT 5', null];
        self::assertSame([
            $dash,
            $mysql ? ['SELECT 5', null] : ['SELECT 5 # 2 + :p', ['p' => 10]],
            ['SELECT 5', null],
            [$mysql ? 'SELECT :p --2 + :p' : 'SELECT :p', ['p' => 10]],
            ["SELECT '--2 + :p' /* :p */" . ($mysql ? ' --2 + :p' : ''), $mysql ? ['p' => 10] : null],
            $dash,
        ], $this->calls);
    }

    /** @dataProvider providers */
    public function testFiltersAndBulkRowsUseOnlyActiveKeys(bool $mysql): void
    {
        $access = $this->recording($mysql);
        $access->collision((object)($mysql ? ['value' => 7] : []), 8);
        $access->filter(1, 2);
        $access->bulk([(object)($mysql ? ['n' => 3, 'extra' => 4] : ['n' => 3])]);
        self::assertCount(3, $this->calls);
        self::assertStringContainsString('id = :input__value', $this->calls[0][0]);
        self::assertSame($mysql ? ['input__value_1' => 7, 'input__value' => 8] : ['input__value' => 8], $this->calls[0][1]);
        self::assertSame($mysql, str_contains($this->calls[0][0], ':input__value_1'));
        self::assertSame($mysql ? ['p' => 1, 'x' => 2] : ['p' => 1], $this->calls[1][1]);
        self::assertSame($mysql, str_contains($this->calls[1][0], ':x'));
        self::assertSame($mysql ? ['rows__n' => 3, 'rows__extra' => 4] : ['rows__n' => 3], $this->calls[2][1]);
    }

    public function testPortableSqlDoesNotAskTheClientForItsDialect(): void
    {
        $client = $this->createMock(VariantClient::class);
        $client->expects(self::never())->method('providerCapabilities');
        $client->expects(self::once())->method('select')->with('SELECT 5');
        $this->access($client)->portable();
    }

    public function testDynamicBranchesSkipInactivePropertiesAndComputedBindings(): void
    {
        $access = $this->access(new PdoClient(new SqliteAccess([])));
        $empty = new class {
            public int $reads = 0;
            public int $value {
                get {
                    ++$this->reads;
                    return 9;
                }
            }
        };
        $items = [(object)['id' => 3], (object)['id' => 4]];
        $results = [
            $access->branch(flag: true, input: $empty, p: 9),
            $access->computed($empty),
            $access->conditional(flag: true, input: $empty),
            $access->loop(items: [], fallback: $empty),
        ];
        foreach ($results as $rows) {
            self::assertSame([5], array_values($rows[0]));
        }
        self::assertSame([3, 4], array_map('intval', array_values($access->loop(items: $items, fallback: $empty)[0])));
        self::assertSame(0, $empty->reads);
    }

    /** @dataProvider providers */
    public function testDynamicInputsFollowTheirBranchAndLoopScope(bool $mysql): void
    {
        $access = $this->recording($mysql);
        $input = (object)['value' => ' 10 '];
        $access->branch(flag: true, input: $input, p: 9);
        $access->branch(flag: false, input: $input, p: 9);
        $access->computed($input);
        $access->loop(items: [(object)['id' => 1, 'extra' => 2], (object)['id' => 3, 'extra' => 4]], fallback: $input);
        $access->loop(items: [], fallback: $input);
        self::assertCount(5, $this->calls);
        self::assertSame($mysql ? ['input__value' => ' 10 '] : null, $this->calls[0][1]);
        self::assertSame($mysql ? null : ['p' => 9], $this->calls[1][1]);
        self::assertSame($mysql ? ['clean' => '10'] : null, $this->calls[2][1]);
        self::assertSame($mysql ? [1, 2, 3, 4] : [1, 3], array_values($this->calls[3][1]));
        foreach (array_keys($this->calls[3][1]) as $key) {
            self::assertSame(1, substr_count($this->calls[3][0], ':' . $key));
        }
        self::assertSame($mysql ? ['fallback__value' => ' 10 '] : null, $this->calls[4][1]);
    }

    /** @return iterable<string, array{bool}> */
    public static function providers(): iterable
    {
        yield 'standard' => [false];
        yield 'mysql' => [true];
    }

    /** @dataProvider providers */
    public function testBackslashSelectsTheSqlAndItsBindingsTogether(bool $mysql): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
<mapper namespace="Test\Generated\AmbiguousSlash">
  <select id="backslash" resultType="array">SELECT 'a\' --2 + ' + #{p}</select>
</mapper>
XML);
        self::assertSame(['p' => 'p'], $mapping->statement('backslash')->sql->keys);
        foreach ((new StubGenerator())->write($mapping, dirname(__DIR__, 2) . '/var/generated') as $file) {
            require_once $file;
        }
        $clients = new ClientRegistry();
        $clients->register('default', fn() => $this->recordingClient($mysql));
        (new \Test\Generated\AmbiguousSlash\AmbiguousSlashDataAccess($clients))->backslash(7);
        self::assertSame([$mysql ? ["SELECT 'a\\' --2 + ' + :p", ['p' => 7]] : ["SELECT 'a\\'", null]], $this->calls);
    }

    public function testMysqlDynamicInputsAndDeferredFiltersRespectEscapedQuotes(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
<mapper namespace="Test\Generated\MysqlEscaped">
  <select id="read" resultType="array" textSubstitution="identifier" globalFilter="tenant = #{user.id}">
    SELECT <foreach collection="items" item="entry" separator=",">
      'it\'s  #{fake} -- x' AS label, #{entry.id} AS value
    </foreach>
    FROM sample WHERE name = 'isn\'t  this' AND ${col} = #{user.id} ORDER BY id
  </select>
  <select id="plain" resultType="array" textSubstitution="identifier">
    SELECT 'it\'s  ${fake}' AS label, ${col} AS value
  </select>
</mapper>
XML, dialect: SqlDialect::MySql);
        foreach ((new StubGenerator())->write($mapping, dirname(__DIR__, 2) . '/var/generated') as $file) {
            require_once $file;
        }
        $clients = new ClientRegistry();
        $clients->register('default', fn() => $this->recordingClient(true));
        $access = new \Test\Generated\MysqlEscaped\MysqlEscapedDataAccess($clients);
        $access->read(items: [['id' => 31]], user: ['id' => 9], col: 'id');
        $access->plain(col: 'name');
        [$sql, $bindings] = $this->calls[0];
        self::assertSame([31, 9], array_values($bindings));
        self::assertStringContainsString("'it\\'s  #{fake} -- x' AS label, :" . array_key_first($bindings), $sql);
        self::assertStringContainsString("name = 'isn\\'t  this' AND id = :user__id", $sql);
        self::assertMatchesRegularExpression('/AND tenant = :user__id\s+ORDER BY id$/', $sql);
        self::assertSame('SELECT \'it\\\'s  ${fake}\' AS label, name AS value', $this->calls[1][0]);
    }

    public function testMysqlOptionalFiltersSeeTheSameLiteralsAsTheSqlPlanner(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
<mapper namespace="Test\Generated\MysqlSoftDelete" softDeleteColumn="deleted_at">
  <select id="search" resultType="array" withDeletedParam="all">
    SELECT 'it\'s ORDER BY x' AS label, id FROM sample WHERE id = #{id} ORDER BY id
  </select>
</mapper>
XML, dialect: SqlDialect::MySql);
        foreach ((new StubGenerator())->write($mapping, dirname(__DIR__, 2) . '/var/generated') as $file) {
            require_once $file;
        }
        $clients = new ClientRegistry();
        $clients->register('default', fn() => $this->recordingClient(true));
        $access = new \Test\Generated\MysqlSoftDelete\MysqlSoftDeleteDataAccess($clients);
        $access->search(id: 3, all: false);
        self::assertSame(["SELECT 'it\\'s ORDER BY x' AS label, id FROM sample WHERE id = :id AND deleted_at IS NULL ORDER BY id", ['id' => 3]], $this->calls[0]);
    }

    public function testMysqlProjectionAndKeysetIgnoreMarkersAndOrderInsideTheSameLiteral(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
<mapper namespace="Test\Generated\MysqlOptions" interface="Test\Integration\MysqlOptionsRepository">
  <projection id="Fields"><field name="id" column="id"/></projection>
  <pagination id="Page" mode="keyset"><field name="id" column="id" dir="asc"/></pagination>
  <select id="search" resultType="array" projection="Fields" pagination="Page">
    SELECT 'it\'s ORDER BY x /*projection*/' AS label, /*projection*/ FROM sample
  </select>
</mapper>
XML, dialect: SqlDialect::MySql);
        foreach ((new StubGenerator())->write($mapping, dirname(__DIR__, 2) . '/var/generated') as $file) {
            require_once $file;
        }
        $clients = new ClientRegistry();
        $clients->register('default', fn() => $this->recordingClient(true));
        $access = new \Test\Generated\MysqlOptions\MysqlOptionsDataAccess($clients);
        $access->search(
            (new \Test\Generated\MysqlOptions\Fields())->selectId(),
            (new \Test\Generated\MysqlOptions\Page())->afterId(9)->limit(3),
        );
        [$sql, $bind] = $this->calls[0];
        self::assertStringStartsWith("SELECT 'it\\'s ORDER BY x /*projection*/' AS label, id AS \"id\" FROM sample WHERE ", $sql);
        self::assertStringEndsWith(' ORDER BY id ASC LIMIT 3', $sql);
        self::assertSame([9], array_values($bind));
    }

    /** @dataProvider providers */
    public function testAutomaticSelectChoosesQuotingOnceForSqlAndSoftDelete(bool $mysql): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
<mapper namespace="Test\Generated\AutomaticOptions" softDeleteColumn="deleted">
  <select id="search" resultType="array" withDeletedParam="all">
    SELECT 'a\' AS label, id FROM sample --2 ORDER BY x' AS label, id FROM sample WHERE id = #{p}
  </select>
</mapper>
XML);
        foreach ((new StubGenerator())->write($mapping, dirname(__DIR__, 2) . '/var/generated') as $file) {
            require_once $file;
        }
        $clients = new ClientRegistry();
        $client = $this->recordingClient($mysql, expectSingleChoice: true);
        $clients->register('default', static fn() => $client);
        (new \Test\Generated\AutomaticOptions\AutomaticOptionsDataAccess($clients))->search(p: 3, all: false);
        self::assertSame($mysql
            ? ["SELECT 'a\\' AS label, id FROM sample --2 ORDER BY x' AS label, id FROM sample WHERE id = :p\nAND deleted IS NULL", ['p' => 3]]
            : ["SELECT 'a\\' AS label, id FROM sample WHERE deleted IS NULL", null],
            $this->calls[0],
        );
    }
}
