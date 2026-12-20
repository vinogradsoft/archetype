<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use PHPUnit\Framework\TestCase;

final class CodegenResultCacheValidationTest extends TestCase
{
    public function testCacheTtlIsRejectedForStreamSelect(): void
    {
        $parser = new MappingCompiler();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-user-cache-invalid-stream.xml');

        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('cacheTtl is not allowed with stream select');
        $parser->validateFile($path);
    }

    public function testCacheTtlIsRejectedForLockedSelect(): void
    {
        $parser = new MappingCompiler();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-user-cache-invalid-lock.xml');

        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('cacheTtl is not allowed with lock select');
        $parser->validateFile($path);
    }

    public function testCacheRegionRequiresCacheTtl(): void
    {
        $parser = new MappingCompiler();
        $xml = <<<'XML'
<mapper namespace="App\Safe">
  <select id="listUsers" resultType="array" cacheRegion="users.region">
    SELECT 1
  </select>
</mapper>
XML;

        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('cacheRegion requires cacheTtl');
        $parser->validateXml($xml);
    }

    public function testCacheModeRequiresCacheTtl(): void
    {
        $parser = new MappingCompiler();
        $xml = <<<'XML'
<mapper namespace="App\Safe">
  <select id="listUsers" resultType="array" cacheMode="refresh">
    SELECT 1
  </select>
</mapper>
XML;

        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('cacheMode requires cacheTtl');
        $parser->validateXml($xml);
    }

    public function testCacheModeMustBeSupported(): void
    {
        $parser = new MappingCompiler();
        $xml = <<<'XML'
<mapper namespace="App\Safe">
  <select id="listUsers" resultType="array" cacheTtl="30" cacheMode="aggressive">
    SELECT 1
  </select>
</mapper>
XML;

        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('Unsupported cacheMode');
        $parser->validateXml($xml);
    }

    public function testCacheModeParsesModePrefixAliases(): void
    {
        $parser = new MappingCompiler();
        $xml = <<<'XML'
<mapper namespace="App\Safe">
  <select id="listUsers" resultType="array" cacheTtl="30" cacheMode="MODE_GET">
    SELECT 1
  </select>
</mapper>
XML;

        $mapper = $parser->validateXml($xml);
        $statement = $mapper->getStatement('listUsers');

        $this->assertNotNull($statement);
        $this->assertSame('get', $statement->select?->resultCacheMode);
        $this->assertSame('App\Safe', $statement->select?->resultCacheRegion);
    }

    public function testCacheEvictRegionsRequireCacheEvictTrue(): void
    {
        $parser = new MappingCompiler();
        $xml = <<<'XML'
<mapper namespace="App\Safe">
  <update id="renameUser" cacheEvict="false" cacheEvictRegions="users.list">
    UPDATE users SET username = #{username} WHERE id = #{id}
  </update>
</mapper>
XML;

        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('cacheEvictRegions requires cacheEvict="true"');
        $parser->validateXml($xml);
    }

    public function testCacheEvictRegionsAreParsedForDmlStatements(): void
    {
        $parser = new MappingCompiler();
        $xml = <<<'XML'
<mapper namespace="App\Safe">
  <select id="listUsers" resultType="array" cacheTtl="30" cacheRegion="users.list">SELECT 1</select>
  <select id="details" resultType="array" cacheTtl="30" cacheRegion="users.detail">SELECT 1</select>
  <update id="renameUser" cacheEvictRegions="users.list, users.list, users.detail">
    UPDATE users SET username = #{username} WHERE id = #{id}
  </update>
</mapper>
XML;

        $mapper = $parser->validateXml($xml);
        $statement = $mapper->getStatement('renameUser');

        $this->assertNotNull($statement);
        $this->assertTrue($statement->write->cacheEvict);
        $this->assertSame(['users.list', 'users.detail'], ($statement->write->cacheEvictRegions ?? []));
    }

    public function testCacheEvictRegionsCannotSilentlyDoNothingWithoutCachedStatements(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage("Unknown cacheEvictRegions region 'missing'");
        (new MappingCompiler())->validateXml(<<<'XML'
<mapper namespace="App\Safe">
  <update id="rename" cacheEvictRegions="missing">UPDATE users SET username = #{name}</update>
</mapper>
XML);
    }

    public function testCacheEvictRegionsMustReferenceKnownQueryRegion(): void
    {
        $parser = new MappingCompiler();
        $xml = <<<'XML'
<mapper namespace="App\Safe">
  <select id="listUsers" resultType="array" cacheTtl="30" cacheRegion="users.list">
    SELECT 1
  </select>
  <update id="renameUser" cacheEvictRegions="users.typo">
    UPDATE users SET username = #{username} WHERE id = #{id}
  </update>
</mapper>
XML;

        $this->expectException(MappingException::class);
        $this->expectExceptionMessage("Unknown cacheEvictRegions region 'users.typo'");
        $parser->validateXml($xml);
    }

    private function rootPath(string $relative): string
    {
        $root = dirname(__DIR__, 2);
        return rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relative;
    }
}
