<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use Archetype\Mapping\Mapper;
use Archetype\Mapping\ResultMap;
use Archetype\Mapping\Select;
use PHPUnit\Framework\TestCase;

final class PrimaryKeyLookupLinkerTest extends TestCase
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

    public function testKeyFollowsPropertyOrderAndRefreshFollowsMethodSignature(): void
    {
        $mapping = (new MappingCompiler())->compileXml(self::XML, LookupRepository::class);
        self::assertNull($mapping->statement('query')->lookup);
        self::assertSame(['value' => 'code', 'group' => 'groupId'], $mapping->statement('find')->lookup->bindings);
        $plan = $mapping->statement('find')->lookup;
        self::assertSame('find', $plan->statementId);
        self::assertSame(['code', 'groupId'], array_column($plan->arguments, 'property'));
        $code = (new StubGenerator())->generate($mapping)->all()['App/Lookup/LookupMapper.php'];
        self::assertStringContainsString('IdentityKey::encode([$value, $group])', $code);
        self::assertSame(1, substr_count($code, '$__lookupKey = '));
    }

    public function testMappedAliasWinsOnlyWhenItSelectsTheRequiredPhysicalColumn(): void
    {
        $xml = str_replace('SELECT group_id, code, name', 'SELECT group_id, code, name AS label, name', self::XML);
        $lookup = (new MappingCompiler())->compileXml($xml, LookupRepository::class)->select('find')->lookup;
        self::assertSame('name', $lookup->outputFor('name', 'name'));
        self::assertSame('label', $lookup->outputFor('name', 'code'));
        self::assertSame('label', $lookup->outputFor('name', null));
        self::assertNull($lookup->outputFor('owner_id', 'code'));
    }

    public function testUnmarkedSqlCannotRefreshOrShortCircuit(): void
    {
        $xml = str_replace(' lookup="primaryKey"', '', self::XML);
        $mapping = (new MappingCompiler())->compileXml($xml, LookupRepository::class);
        $plan = $mapping->statement('find')->lookup;
        self::assertNull($plan);
        $code = (new StubGenerator())->generate($mapping)->all()['App/Lookup/LookupMapper.php'];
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
        self::assertSame($interface->methods['byKey'], $stmt->signature);
        $sql = (new StubGenerator())->generate($mapping)->all()['App/Lookup/LookupDataAccess.php'];
        self::assertStringContainsString('WHERE group_id = :group AND code = :value', $sql);
        self::assertSame(['value' => 'code', 'group' => 'groupId'], $mapping->statement('byKey')->lookup->bindings);
    }

    public function testHybridCacheLookupUsesSignatureOrderWithoutEnablingPublicLookup(): void
    {
        $xml = strstr(self::XML, '<select', true) . '</mapper>';
        $mapping = (new MappingCompiler())->compileXml(
            $xml, AttributeCacheLookupRepository::class, hybrid: new Mapper('App\Lookup'),
        );
        $select = $mapping->statement('byKey');
        self::assertFalse($select->reuseIdentity);
        self::assertSame(['value' => 'code', 'group' => 'groupId'], $select->lookup->bindings);
        self::assertSame(['group_id', 'code'], array_column($select->lookup->arguments, 'column'));
        self::assertSame(['group', 'value'], array_column($select->lookup->arguments, 'paramName'));
        $code = (new StubGenerator())->generate($mapping)->all()['App/Lookup/LookupMapper.php'];
        self::assertStringNotContainsString('$__lookupKey', $code);
        self::assertStringNotContainsString('->registerLookup(', $code);
    }

    public function testOnlyTheActiveProfileDesignatesARowSource(): void
    {
        $xml = str_replace('</mapper>', <<<'XML'
          <select id="find" profile="pgsql" lookup="cache" resultMap="Pair">
            SELECT p.group_id, p.code, p.display_name AS name FROM archive.pairs p
             WHERE p.group_id = #{group} AND p.code = #{value}
          </select>
          <select id="find" profile="unselected" lookup="cache" resultMap="Pair">SELECT 1</select>
        </mapper>
        XML, self::XML);
        $compiler = new MappingCompiler();
        $default = $compiler->compileXml($xml, LookupRepository::class)->statement('find');
        self::assertTrue($default->reuseIdentity);
        self::assertNull($default->lookup->profile);
        $read = $compiler->compileXml($xml, LookupRepository::class, 'pgsql')->statement('find');
        self::assertFalse($read->reuseIdentity);
        self::assertSame('pgsql', $read->lookup->profile);
        self::assertSame('archive.pairs', $read->lookup->table);
        self::assertSame('display_name', $read->lookup->columns['name']);
        self::assertSame(['value' => 'code', 'group' => 'groupId'], $read->lookup->bindings);
    }

    public function testCacheRefreshAndTheSelectedStatementUseTheSameBinding(): void
    {
        $xml = file_get_contents(__DIR__ . '/../fixtures/xml/codegen/codegen-user-entity-cache-readwrite.xml');
        $xml = str_replace('lookup="primaryKey"', 'lookup="cache"', $xml);
        $mapping = (new MappingCompiler())->compileXml($xml);
        $read = $mapping->statement('getUser');
        self::assertFalse($read->reuseIdentity);
        $plan = $mapping->writes->operations['UserMap'];
        self::assertSame($read->lookup, $plan->refreshFor($plan->insert->client));
        self::assertNull($plan->refreshFor('other'));
        self::assertNull($plan->refreshFor(null));
        $other = (new MappingCompiler())->compileXml(str_replace('lookup="cache"', 'lookup="cache" client="replica"', $xml));
        $replica = $other->writes->operations['UserMap'];
        self::assertNull($replica->refreshFor($replica->insert->client));
        self::assertNull($replica->refreshFor($replica->update->client));
    }

    public function testCacheLookupNeedsACompleteUnfilteredKey(): void
    {
        $xml = str_replace('lookup="primaryKey"', 'lookup="cache"', self::XML);
        foreach ([
            ['id="query"', 'id="query" lookup="cache"'],
            ['id="query"', 'id="query" lookup="primaryKey"'],
            ['id="find"', 'id="find" globalFilter="enabled = 1"'],
            ['<mapper ', '<mapper softDeleteColumn="deleted_at" '],
            ['id="find"', 'id="find" stream="true"'],
            ['code = #{value} AND group_id = #{group}', 'code = #{value}'],
            ['code = #{value} AND group_id = #{group}', 'group_id = #{value} AND code = #{group}'],
            ['group_id = #{group}', 'group_id = #{value}'],
            ['SELECT group_id, code, name FROM pairs WHERE code', 'SELECT #{group} AS group_id, code, name FROM pairs WHERE code'],
            ['SELECT group_id, code, name FROM pairs WHERE code', 'SELECT group_id, code FROM pairs WHERE code'],
        ] as [$from, $to]) {
            try {
                (new MappingCompiler())->compileXml(str_replace($from, $to, $xml), LookupRepository::class);
                self::fail("Accepted invalid declaration with {$to}");
            } catch (MappingException $error) {
                self::assertSame('find', $error->statementId);
                self::assertStringContainsString('lookup', $error->description);
            }
        }
    }

    public function testVariadicParametersCannotSupplyOnePartOfAnEntityKey(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage("lookup on select 'find' requires scalar int or string key parameters");
        (new MappingCompiler())->validateXml(self::XML, VariadicLookupRepository::class);
    }

    /** @dataProvider unsupportedLookups */
    public function testRejectsUnsafeOptIn(string $from, string $to): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('lookup');
        (new MappingCompiler())->validateXml(str_replace($from, $to, self::XML), LookupRepository::class);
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

interface AttributeCacheLookupRepository
{
    #[Select('SELECT group_id, code, name FROM pairs WHERE code = #{value} AND group_id = #{group}', lookup: 'cache')]
    #[ResultMap('Pair')]
    public function byKey(int $group, string $value): ?LookupPair;
}
