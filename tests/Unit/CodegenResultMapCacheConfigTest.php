<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Parser\MapperParseException;
use Archetype\Codegen\Parser\MapperXmlParser;
use PHPUnit\Framework\TestCase;

final class CodegenResultMapCacheConfigTest extends TestCase
{
    public function testResultMapCacheConfigIsParsedWithExplicitRegion(): void
    {
        $parser = new MapperXmlParser();
        $xml = <<<'XML'
<mapper namespace="App\Safe">
  <resultMap id="UserMap" type="App\Entity\User" cacheUsage="READ_ONLY" cacheRegion="users.entity">
    <id property="id" column="id"/>
  </resultMap>
</mapper>
XML;

        $mapper = $parser->parseString($xml);
        $map = $mapper->getResultMap('UserMap');

        $this->assertNotNull($map);
        $this->assertTrue($map->hasCache());
        $this->assertSame(ResultMapIr::CACHE_USAGE_READ_ONLY, $map->getCacheUsage());
        $this->assertSame('users.entity', $map->getCacheRegion());
    }

    public function testResultMapCacheRegionDefaultsToTypeWhenNotProvided(): void
    {
        $parser = new MapperXmlParser();
        $xml = <<<'XML'
<mapper namespace="App\Safe">
  <resultMap id="UserMap" type="App\Entity\User" cacheUsage="read-write">
    <id property="id" column="id"/>
  </resultMap>
</mapper>
XML;

        $mapper = $parser->parseString($xml);
        $map = $mapper->getResultMap('UserMap');

        $this->assertNotNull($map);
        $this->assertSame(ResultMapIr::CACHE_USAGE_READ_WRITE, $map->getCacheUsage());
        $this->assertSame('App\Entity\User', $map->getCacheRegion());
    }

    public function testResultMapCacheRegionRequiresCacheUsage(): void
    {
        $parser = new MapperXmlParser();
        $xml = <<<'XML'
<mapper namespace="App\Safe">
  <resultMap id="UserMap" type="App\Entity\User" cacheRegion="users.entity">
    <id property="id" column="id"/>
  </resultMap>
</mapper>
XML;

        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage('cacheRegion requires cacheUsage');
        $parser->parseString($xml);
    }

    public function testResultMapCacheUsageMustBeSupported(): void
    {
        $parser = new MapperXmlParser();
        $xml = <<<'XML'
<mapper namespace="App\Safe">
  <resultMap id="UserMap" type="App\Entity\User" cacheUsage="strict">
    <id property="id" column="id"/>
  </resultMap>
</mapper>
XML;

        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage('Unsupported cacheUsage');
        $parser->parseString($xml);
    }

    public function testResultMapCacheUsageRequiresIdField(): void
    {
        $parser = new MapperXmlParser();
        $xml = <<<'XML'
<mapper namespace="App\Safe">
  <resultMap id="UserMap" type="App\Entity\User" cacheUsage="read_only">
    <result property="username" column="username"/>
  </resultMap>
</mapper>
XML;

        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage('with cacheUsage requires at least one <id>');
        $parser->parseString($xml);
    }
}
