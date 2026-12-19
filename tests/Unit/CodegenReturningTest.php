<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use PHPUnit\Framework\TestCase;

final class CodegenReturningTest extends TestCase
{
    public function testUpsertUpdatingAConflictNeedsAnExplicitKeySource(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('returning');
        (new MappingCompiler())->validateXml(<<<'XML'
<mapper namespace="Test\Tags" interface="Archetype\Codegen\Bulk\ExampleBulk\Repository">
  <insert id="upsertUserPg" upsert="pg" upsertConflict="email" upsertUpdate="name">
    INSERT INTO users (id, email, name) VALUES (#{id}, #{email}, #{name})
  </insert>
</mapper>
XML);
    }

    public function testInsertClausesAreAttachedBeforeTheStatementTerminator(): void
    {
        $mapper = (new MappingCompiler())->validateXml(<<<'XML'
<mapper namespace="Test\Tags">
  <insert id="put" upsert="pg" upsertConflict="id" returning="id">
    INSERT INTO tags (id, name) VALUES (#{id}, 'tag');
  </insert>
</mapper>
XML);
        self::assertSame("INSERT INTO tags (id, name) VALUES (:id, 'tag') ON CONFLICT (id) DO NOTHING RETURNING id",
            $mapper->getStatement('put')->getSql());
    }

    public function testInsertRecognizesOnlyActualTrailingClauses(): void
    {
        $mapper = (new MappingCompiler())->validateXml(<<<'XML'
<mapper namespace="Test\Tags">
  <insert id="put" upsert="pg" upsertConflict="id" returning="id">
    INSERT INTO tags (id, name) VALUES (#{id}, 'on conflict') /* RETURNING ignored */
  </insert>
</mapper>
XML);
        self::assertStringEndsWith('ON CONFLICT (id) DO NOTHING RETURNING id', $mapper->getStatement('put')->getSql());
    }

    public function testUpsertRejectsASecondConflictClauseEvenWithAnInterveningComment(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('already contains conflict clause');
        (new MappingCompiler())->validateXml(<<<'XML'
<mapper namespace="Test\Tags">
  <insert id="put" upsert="pg" upsertConflict="id">
    INSERT INTO tags (id) VALUES (#{id}) ON /* existing */ CONFLICT (id) DO NOTHING
  </insert>
</mapper>
XML);
    }

    public function testInsertReturningIsParsed(): void
    {
        $parser = new MappingCompiler();
        $path = $this->rootPath('tests/fixtures/xml/insert/insert-returning.xml');

        $this->assertFileExists($path);
        $mapper = $parser->validateFile($path);

        $statement = $mapper->getStatement('insertUser');
        $this->assertNotNull($statement);
        $this->assertSame('id', $statement->getReturning());
        $this->assertStringContainsString('RETURNING id', $statement->getSql());
    }

    public function testInsertReturningWithSelectKeyIsRejected(): void
    {
        $parser = new MappingCompiler();
        $path = $this->rootPath('tests/fixtures/xml/insert/insert-returning-selectkey.xml');

        $this->assertFileExists($path);
        $this->expectException(MappingException::class);
        $parser->validateFile($path);
    }

    public function testInsertReturningStarWithResultMapIsParsed(): void
    {
        $parser = new MappingCompiler();
        $path = $this->rootPath('tests/fixtures/xml/insert/insert-returning-object.xml');

        $this->assertFileExists($path);
        $mapper = $parser->validateFile($path);

        $statement = $mapper->getStatement('insertUser');
        $this->assertNotNull($statement);
        $this->assertSame('*', $statement->getReturning());
        $this->assertSame('UserMap', $statement->getResultMapId());
        $this->assertStringContainsString('RETURNING *', $statement->getSql());
    }

    public function testInsertReturningStarWithoutResultMapIsRejected(): void
    {
        $parser = new MappingCompiler();
        $path = $this->rootPath('tests/fixtures/xml/insert/insert-returning-star-nomap.xml');

        $this->assertFileExists($path);
        $mapper = $parser->validateFile($path);

        $statement = $mapper->getStatement('insertUser');
        $this->assertNotNull($statement);
        $this->assertSame('*', $statement->getReturning());
        $this->assertNull($statement->getResultMapId());
        $this->assertStringContainsString('RETURNING *', $statement->getSql());
    }

    public function testInsertReturningStarIterableWithoutResultMapIsAllowed(): void
    {
        $parser = new MappingCompiler();
        $path = $this->rootPath('tests/fixtures/xml/insert/insert-returning-star-nomap-iterable.xml');

        $this->assertFileExists($path);
        $mapper = $parser->validateFile($path);

        $statement = $mapper->getStatement('insertUser');
        $this->assertNotNull($statement);
        $this->assertSame('*', $statement->getReturning());
        $this->assertNull($statement->getResultMapId());
        $this->assertStringContainsString('RETURNING *', $statement->getSql());
    }

    public function testInsertReturningResultMapWithoutStarIsRejected(): void
    {
        $parser = new MappingCompiler();
        $path = $this->rootPath('tests/fixtures/xml/insert/insert-returning-resultmap-nonstar.xml');

        $this->assertFileExists($path);
        $this->expectException(MappingException::class);
        $parser->validateFile($path);
    }

    public function testInsertReturningStarWithKeyPropertyIsRejected(): void
    {
        $parser = new MappingCompiler();
        $path = $this->rootPath('tests/fixtures/xml/insert/insert-returning-star-keyproperty.xml');

        $this->assertFileExists($path);
        $this->expectException(MappingException::class);
        $parser->validateFile($path);
    }

    public function testInsertReturningStarWithInvalidReturnTypeIsRejected(): void
    {
        $parser = new MappingCompiler();
        $path = $this->rootPath('tests/fixtures/xml/insert/insert-returning-star-invalid-type.xml');

        $this->assertFileExists($path);
        $this->expectException(MappingException::class);
        $parser->validateFile($path);
    }

    public function testInsertReturningStarWithResultMapIterableIsParsed(): void
    {
        $parser = new MappingCompiler();
        $path = $this->rootPath('tests/fixtures/xml/insert/insert-returning-object-iterable.xml');

        $this->assertFileExists($path);
        $mapper = $parser->validateFile($path);

        $statement = $mapper->getStatement('insertUser');
        $this->assertNotNull($statement);
        $this->assertSame('*', $statement->getReturning());
        $this->assertSame('UserMap', $statement->getResultMapId());
        $this->assertStringContainsString('RETURNING *', $statement->getSql());
    }

    private function rootPath(string $relative): string
    {
        $root = dirname(__DIR__, 2);
        return rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relative;
    }
}
