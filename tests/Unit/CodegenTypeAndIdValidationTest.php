<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Parser\MapperParseException;
use Archetype\Codegen\Parser\MapperXmlParser;
use PHPUnit\Framework\TestCase;

final class CodegenTypeAndIdValidationTest extends TestCase
{
    public function testStatementIdMustBeIdentifier(): void
    {
        $parser = new MapperXmlParser();
        $xml = <<<'XML'
<mapper namespace="App\Safe">
  <resultMap id="UserMap" type="stdClass">
    <id property="id" column="id"/>
  </resultMap>
  <select id="bad-id" resultMap="UserMap">
    SELECT 1
  </select>
</mapper>
XML;

        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage('Invalid select id');
        $parser->parseString($xml);
    }

    public function testResultMapTypeMustNotBeReserved(): void
    {
        $parser = new MapperXmlParser();
        $xml = <<<'XML'
<mapper namespace="App\Safe">
  <resultMap id="UserMap" type="int">
    <id property="id" column="id"/>
  </resultMap>
</mapper>
XML;

        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage('Invalid resultMap type');
        $parser->parseString($xml);
    }

    public function testEmbeddableMapTypeMustNotBeReserved(): void
    {
        $parser = new MapperXmlParser();
        $xml = <<<'XML'
<mapper namespace="App\Safe">
  <embeddableMap id="AddrMap" type="class"/>
</mapper>
XML;

        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage('Invalid embeddableMap type');
        $parser->parseString($xml);
    }

    public function testPropertyMapTypeMustNotBeReserved(): void
    {
        $parser = new MapperXmlParser();
        $xml = <<<'XML'
<mapper namespace="App\Safe">
  <propertyMap id="UserAccess" type="callable"/>
</mapper>
XML;

        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage('Invalid propertyMap type');
        $parser->parseString($xml);
    }

    public function testWriteMapTypeMustNotBeReserved(): void
    {
        $parser = new MapperXmlParser();
        $xml = <<<'XML'
<mapper namespace="App\Safe">
  <writeMap id="UserWrite" type="array">
    <field property="id" column="id"/>
  </writeMap>
</mapper>
XML;

        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage('Invalid writeMap type');
        $parser->parseString($xml);
    }

    public function testStatementIdsMustBeUniqueCaseInsensitivelyForGeneratedMethods(): void
    {
        $parser = new MapperXmlParser();
        $xml = <<<'XML'
<mapper namespace="App\Safe">
  <select id="findUser" resultType="array">
    SELECT 1
  </select>
  <select id="FindUser" resultType="array">
    SELECT 2
  </select>
</mapper>
XML;

        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage('Generated data-access method name collision');
        $parser->parseString($xml);
    }

    public function testStatementIdMustNotCollideWithGeneratedLazyLoaderMethodCaseInsensitively(): void
    {
        $parser = new MapperXmlParser();
        $xml = <<<'XML'
<mapper namespace="App\Safe">
  <resultMap id="UserMap" type="App\Entity\User">
    <id property="id" column="id"/>
    <association property="items" select="loaditems" column="id" lazy="true"/>
  </resultMap>
  <resultMap id="ItemMap" type="App\Entity\Item">
    <id property="id" column="id"/>
  </resultMap>
  <select id="loaditems" resultMap="ItemMap">
    SELECT id
    FROM items
    WHERE user_id = #{id}
  </select>
</mapper>
XML;

        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage('Generated mapper method name collision');
        $parser->parseString($xml);
    }

    public function testLazyLoaderMethodsMustBeUniqueCaseInsensitively(): void
    {
        $parser = new MapperXmlParser();
        $xml = <<<'XML'
<mapper namespace="App\Safe">
  <resultMap id="UserMap" type="App\Entity\User">
    <id property="id" column="id"/>
    <association property="fooBar" select="selectFooBarA" column="id" lazy="true"/>
    <association property="foobar" select="selectFoobarB" column="id" lazy="true"/>
  </resultMap>
  <resultMap id="ItemMap" type="App\Entity\Item">
    <id property="id" column="id"/>
  </resultMap>
  <select id="selectFooBarA" resultMap="ItemMap">
    SELECT id
    FROM items
    WHERE user_id = #{id}
  </select>
  <select id="selectFoobarB" resultMap="ItemMap">
    SELECT id
    FROM items
    WHERE user_id = #{id}
  </select>
</mapper>
XML;

        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage('Generated mapper method name collision');
        $parser->parseString($xml);
    }

    public function testEmbeddableTypesMustNotCollideForGeneratedObjectConstructorMethods(): void
    {
        $parser = new MapperXmlParser();
        $xml = <<<'XML'
<mapper namespace="App\Safe">
  <embeddableMap id="EmbA" type="App\Entity\User">
    <result property="name" column="name"/>
  </embeddableMap>
  <embeddableMap id="EmbB" type="App\Other\User">
    <result property="name" column="name"/>
  </embeddableMap>
</mapper>
XML;

        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage('Generated object-constructor method name collision');
        $parser->parseString($xml);
    }

    public function testStatementIdMustNotCollideWithDataAccessInfrastructureConstructor(): void
    {
        $parser = new MapperXmlParser();
        $xml = <<<'XML'
<mapper namespace="App\Safe">
  <select id="__construct" resultType="array">
    SELECT 1
  </select>
</mapper>
XML;

        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage('Generated data-access method name collision');
        $parser->parseString($xml);
    }

    public function testStatementIdMustNotCollideWithDataAccessResultCacheHelperMethods(): void
    {
        $parser = new MapperXmlParser();
        $xml = <<<'XML'
<mapper namespace="App\Safe">
  <select id="resultCacheKey" resultType="array" cacheTtl="30">
    SELECT 1
  </select>
</mapper>
XML;

        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage('Generated data-access method name collision');
        $parser->parseString($xml);
    }

    public function testStatementIdMustNotCollideWithDataAccessResultCacheTimestampHelperMethods(): void
    {
        $parser = new MapperXmlParser();
        $xml = <<<'XML'
<mapper namespace="App\Safe">
  <select id="resultCacheInvalidateNow" resultType="array" cacheTtl="30">
    SELECT 1
  </select>
</mapper>
XML;

        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage('Generated data-access method name collision');
        $parser->parseString($xml);
    }

    public function testStatementIdMustNotCollideWithDataAccessResultCacheTtlHelperMethods(): void
    {
        $parser = new MapperXmlParser();
        $xml = <<<'XML'
<mapper namespace="App\Safe">
  <select id="resultCacheResolveTtl" resultType="array" cacheTtl="30">
    SELECT 1
  </select>
</mapper>
XML;

        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage('Generated data-access method name collision');
        $parser->parseString($xml);
    }

    public function testStatementIdMustNotCollideWithDataAccessResultCacheApiMethods(): void
    {
        $parser = new MapperXmlParser();
        $xml = <<<'XML'
<mapper namespace="App\Safe">
  <select id="getUsersCached" resultType="array" cacheTtl="30">
    SELECT 1
  </select>
  <select id="l2QueryCacheRegions" resultType="array">
    SELECT 1
  </select>
</mapper>
XML;

        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage('Generated data-access method name collision');
        $parser->parseString($xml);
    }

    public function testStatementIdMustNotCollideWithDataAccessL2TransactionExecutorMethod(): void
    {
        $parser = new MapperXmlParser();
        $xml = <<<'XML'
<mapper namespace="App\Safe">
  <resultMap id="UserMap" type="App\Entity\User" cacheUsage="read_only" cacheRegion="users.entity">
    <id property="id" column="id"/>
  </resultMap>
  <select id="getUser" resultMap="UserMap">
    SELECT id
    FROM users
    WHERE id = #{id}
  </select>
  <update id="l2CacheTransactionExecutor">
    UPDATE users
    SET id = id
    WHERE id = #{id}
  </update>
</mapper>
XML;

        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage('Generated data-access method name collision');
        $parser->parseString($xml);
    }

    public function testStatementIdMustNotCollideWithMapperInfrastructureMethods(): void
    {
        $parser = new MapperXmlParser();
        $xml = <<<'XML'
<mapper namespace="App\Safe">
  <select id="setIdentityMap" resultType="array">
    SELECT 1
  </select>
</mapper>
XML;

        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage('Generated mapper method name collision');
        $parser->parseString($xml);
    }

    public function testStatementIdMustNotCollideWithMapperSnapshotGetInfrastructureMethod(): void
    {
        $parser = new MapperXmlParser();
        $xml = <<<'XML'
<mapper namespace="App\Safe">
  <resultMap id="UserMap" type="App\Entity\User">
    <id property="id" column="id"/>
  </resultMap>
  <select id="snapshotGet" resultMap="UserMap">
    SELECT id
    FROM users
    WHERE id = #{id}
  </select>
</mapper>
XML;

        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage('Generated mapper method name collision');
        $parser->parseString($xml);
    }

    public function testStatementIdMustNotCollideWithMapperL2CacheApiMethods(): void
    {
        $parser = new MapperXmlParser();
        $xml = <<<'XML'
<mapper namespace="App\Safe">
  <select id="getUsersCached" resultType="array" cacheTtl="30">
    SELECT 1
  </select>
  <select id="containsEntity" resultType="array">
    SELECT 1
  </select>
</mapper>
XML;

        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage('Generated mapper method name collision');
        $parser->parseString($xml);
    }

    public function testAttachStatementIdRemainsAllowedWhenIdentityInterfaceMethodIsSuppressed(): void
    {
        $parser = new MapperXmlParser();
        $xml = <<<'XML'
<mapper namespace="App\Safe">
  <resultMap id="UserMap" type="App\Entity\User">
    <id property="id" column="id"/>
  </resultMap>
  <select id="attach" resultType="array">
    SELECT 1
  </select>
</mapper>
XML;

        $mapper = $parser->parseString($xml);
        $this->assertSame('App\Safe', $mapper->getNamespace());
    }

    public function testStatementIdAttachCaseVariantCollidesWithGeneratedIdentityInterfaceMethod(): void
    {
        $parser = new MapperXmlParser();
        $xml = <<<'XML'
<mapper namespace="App\Safe">
  <resultMap id="UserMap" type="App\Entity\User">
    <id property="id" column="id"/>
  </resultMap>
  <select id="Attach" resultMap="UserMap">
    SELECT id
    FROM users
    WHERE id = #{id}
  </select>
</mapper>
XML;

        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage('Generated mapper method name collision');
        $parser->parseString($xml);
    }

    public function testCriteriaFieldNamesMustNotCollideForGeneratedMethodsCaseInsensitively(): void
    {
        $parser = new MapperXmlParser();
        $xml = <<<'XML'
<mapper namespace="App\Safe">
  <resultMap id="UserMap" type="App\Entity\User">
    <id property="id" column="id"/>
  </resultMap>
  <criteria id="UserCriteria" resultMap="UserMap">
    <field name="foo_bar" column="id" ops="eq"/>
    <field name="fooBar" column="id" ops="eq"/>
  </criteria>
</mapper>
XML;

        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage('Generated criteria method name collision');
        $parser->parseString($xml);
    }

    public function testProjectionFieldNamesMustNotCollideForGeneratedMethodsCaseInsensitively(): void
    {
        $parser = new MapperXmlParser();
        $xml = <<<'XML'
<mapper namespace="App\Safe">
  <resultMap id="UserMap" type="App\Entity\User">
    <id property="id" column="id"/>
  </resultMap>
  <projection id="UserProjection" resultMap="UserMap">
    <field name="foo_bar" column="id"/>
    <field name="fooBar" column="id"/>
  </projection>
</mapper>
XML;

        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage('Generated projection method name collision');
        $parser->parseString($xml);
    }

    public function testPaginationFieldNamesMustNotCollideForGeneratedMethodsCaseInsensitively(): void
    {
        $parser = new MapperXmlParser();
        $xml = <<<'XML'
<mapper namespace="App\Safe">
  <pagination id="CursorPage" mode="keyset">
    <field name="created_at" column="id" dir="ASC"/>
    <field name="createdAt" column="id" dir="ASC"/>
  </pagination>
</mapper>
XML;

        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage('Generated pagination method name collision');
        $parser->parseString($xml);
    }
}
