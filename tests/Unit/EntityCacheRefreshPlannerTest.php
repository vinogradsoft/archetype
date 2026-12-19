<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Generator\Planner\EntityCacheRefreshPlanner;
use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\Parser\MapperParseException;
use Archetype\Codegen\Parser\MapperXmlParser;
use Archetype\Mapping\Mapper;
use Archetype\Mapping\ResultMap;
use Archetype\Mapping\Select;
use PHPUnit\Framework\TestCase;

final class EntityCacheRefreshPlannerTest extends TestCase
{
    private const string XML = <<<'XML'
<mapper namespace="App\Lookup">
  <resultMap id="Pair" type="Test\Unit\LookupPair" cacheUsage="read_write">
    <id property="groupId" column="group_id" cast="int"/>
    <id property="code" column="code"/>
    <result property="name" column="name"/>
  </resultMap>
  <select id="query" resultMap="Pair">
    SELECT group_id, code, name FROM pairs WHERE group_id = #{groupId} AND code = #{code}
  </select>
  <select id="find" resultMap="Pair" lookup="primaryKey">
    SELECT group_id, code, name FROM pairs WHERE code = #{value} AND group_id = #{group}
  </select>
</mapper>
XML;

    public function testKeyFollowsIdOrderAndRefreshFollowsMethodSignature(): void
    {
        $mapping = (new MappingCompiler())->compileXml(self::XML, LookupRepository::class);
        self::assertSame([], $mapping->mapper->getStatement('query')->getPrimaryKeyBindings());
        self::assertSame(['group' => 'groupId', 'value' => 'code'], $mapping->mapper->getStatement('find')->getPrimaryKeyBindings());
        $plan = (new EntityCacheRefreshPlanner())->plan($mapping->mapper, $mapping->mapper->getResultMap('Pair'));
        self::assertSame('find', $plan->statementId);
        self::assertSame(['code', 'groupId'], array_column($plan->paramPropertyMap, 'property'));
        $code = (new StubGenerator())->generate($mapping)['App/Lookup/LookupMapper.php'];
        self::assertStringContainsString('IdentityKey::encode([$group, $value])', $code);
        self::assertSame(1, substr_count($code, '$__lookupKey = '));
    }

    public function testUnmarkedSqlCannotRefreshOrShortCircuit(): void
    {
        $xml = str_replace(' lookup="primaryKey"', '', self::XML);
        $mapping = (new MappingCompiler())->compileXml($xml, LookupRepository::class);
        $plan = (new EntityCacheRefreshPlanner())->plan($mapping->mapper, $mapping->mapper->getResultMap('Pair'));
        self::assertNull($plan);
        $code = (new StubGenerator())->generate($mapping)['App/Lookup/LookupMapper.php'];
        self::assertStringNotContainsString('$__lookupKey', $code);
    }

    public function testHybridSelectUsesSameLookupContract(): void
    {
        $xml = strstr(self::XML, '<select', true) . '</mapper>';
        $mapping = (new MappingCompiler())->compileXml(
            $xml, AttributeLookupRepository::class, hybrid: new Mapper('App\Lookup'),
        );
        $interface = $mapping->mapper->getInterface();
        $stmt = $mapping->mapper->getStatement('byKey');
        self::assertSame($interface->methods['byKey'], $stmt->getMethodSignature());
        $sql = (new StubGenerator())->generate($mapping)['App/Lookup/LookupDataAccess.php'];
        self::assertStringContainsString('WHERE group_id = :group AND code = :value', $sql);
        self::assertSame(['group' => 'groupId', 'value' => 'code'], $stmt->getPrimaryKeyBindings());
    }

    public function testVariadicParametersCannotSupplyOnePartOfAnEntityKey(): void
    {
        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage("lookup on select 'find' requires scalar int or string key parameters");
        (new MapperXmlParser())->parseString(self::XML, VariadicLookupRepository::class);
    }

    /** @dataProvider unsupportedLookups */
    public function testRejectsUnsafeOptIn(string $from, string $to): void
    {
        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage('lookup');
        (new MapperXmlParser())->parseString(str_replace($from, $to, self::XML), LookupRepository::class);
    }

    public static function unsupportedLookups(): iterable
    {
        $key = 'code = #{value} AND group_id = #{group}';
        foreach ([
            'extra literal' => $key . ' AND visible = 1',
            'or' => $key . ' OR 1 = 1',
            'partial key' => 'code = #{value}',
            'wrong column' => 'code = #{value} AND other_id = #{group}',
            'duplicate column' => 'code = #{value} AND code = #{group}',
            'duplicate binding' => 'code = #{value} AND group_id = #{value}',
            'comment' => 'code = #{value} /* AND group_id = #{group} */',
            'lock SQL' => $key . ' FOR UPDATE',
            'limit' => $key . ' LIMIT 0',
            'union' => $key . ' UNION SELECT group_id, code, name FROM pairs',
            'dynamic' => $key . ' <if test="group"> AND visible = 1</if>',
        ] as $why => $predicate) {
            yield $why => [$key, $predicate];
        }
        yield 'join' => ['FROM pairs WHERE code', 'FROM pairs JOIN flags USING (code) WHERE code'];
        yield 'projection' => ['SELECT group_id, code, name', 'SELECT group_id, code'];
        yield 'expression' => ['SELECT group_id, code, name', 'SELECT group_id, code, upper(name) AS name'];
        yield 'unknown' => ['lookup="primaryKey"', 'lookup="auto"'];
        yield 'other reader' => ['id="query"', 'id="query" client="secondary"'];
        yield 'tenant' => ['<mapper ', '<mapper tenantColumn="tenant_id" tenantParam="tenantId" '];
        yield 'soft delete' => ['<mapper ', '<mapper softDeleteColumn="deleted_at" '];
        yield 'global filter' => ['<mapper ', '<mapper globalFilter="enabled = 1" '];
        foreach (['client="replica"', 'lock="update"', 'readOnly="true"', 'noIdentity="true"',
            'stream="true"', 'cacheTtl="15"', 'policyScopeParam="scope"', 'globalFilter="enabled = 1"'] as $attr) {
            yield $attr => ['id="find"', 'id="find" ' . $attr];
        }
    }
}

final class LookupPair
{
    public int $groupId;
    public string $code;
    public string $name;
}

interface LookupRepository
{
    public function query(int $groupId, string $code): ?LookupPair;
    public function find(string $value, int $group): ?LookupPair;
}

interface VariadicLookupRepository
{
    public function query(int $groupId, string $code): ?LookupPair;
    public function find(string $value, int ...$group): ?LookupPair;
}

interface AttributeLookupRepository
{
    #[Select('SELECT group_id, code, name FROM pairs WHERE group_id = #{group} AND code = #{value}', lookup: 'primaryKey')]
    #[ResultMap('Pair')]
    public function byKey(string $value, int $group): ?LookupPair;
}
