<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use PHPUnit\Framework\TestCase;

final class CodegenResultMapCacheConfigTest extends TestCase
{
    public function testResultMapCacheConfigIsParsedWithExplicitRegion(): void
    {
        $parser = new MappingCompiler();
        $xml = <<<'XML'
<mapper namespace="App\Safe">
  <resultMap id="UserMap" type="App\Entity\User" cacheUsage="READ_ONLY" cacheRegion="users.entity">
    <id property="id" column="id"/>
  </resultMap>
</mapper>
XML;

        $mapper = $parser->validateXml($xml);
        $map = $mapper->getResultMap('UserMap');

        $this->assertNotNull($map);
        $this->assertTrue($map->hasCache());
        $this->assertSame(ResultMapIr::CACHE_USAGE_READ_ONLY, $map->getCacheUsage());
        $this->assertSame('users.entity', $map->getCacheRegion());
    }

    public function testResultMapCacheRegionDefaultsToTypeWhenNotProvided(): void
    {
        $parser = new MappingCompiler();
        $xml = <<<'XML'
<mapper namespace="App\Safe">
  <resultMap id="UserMap" type="App\Entity\User" cacheUsage="read-write">
    <id property="id" column="id"/>
  </resultMap>
</mapper>
XML;

        $mapper = $parser->validateXml($xml);
        $map = $mapper->getResultMap('UserMap');

        $this->assertNotNull($map);
        $this->assertSame(ResultMapIr::CACHE_USAGE_READ_WRITE, $map->getCacheUsage());
        $this->assertSame('App\Entity\User', $map->getCacheRegion());
    }

    public function testResultMapCacheRegionRequiresCacheUsage(): void
    {
        $parser = new MappingCompiler();
        $xml = <<<'XML'
<mapper namespace="App\Safe">
  <resultMap id="UserMap" type="App\Entity\User" cacheRegion="users.entity">
    <id property="id" column="id"/>
  </resultMap>
</mapper>
XML;

        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('cacheRegion requires cacheUsage');
        $parser->validateXml($xml);
    }

    public function testResultMapCacheUsageMustBeSupported(): void
    {
        $parser = new MappingCompiler();
        $xml = <<<'XML'
<mapper namespace="App\Safe">
  <resultMap id="UserMap" type="App\Entity\User" cacheUsage="strict">
    <id property="id" column="id"/>
  </resultMap>
</mapper>
XML;

        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('Unsupported cacheUsage');
        $parser->validateXml($xml);
    }

    public function testResultMapCacheUsageRequiresIdField(): void
    {
        $parser = new MappingCompiler();
        $xml = <<<'XML'
<mapper namespace="App\Safe">
  <resultMap id="UserMap" type="App\Entity\User" cacheUsage="read_only">
    <result property="username" column="username"/>
  </resultMap>
</mapper>
XML;

        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('with cacheUsage requires at least one <id>');
        $parser->validateXml($xml);
    }
}
