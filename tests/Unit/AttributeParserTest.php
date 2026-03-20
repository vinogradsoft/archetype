<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Parser\AttributeParser;
use PHPUnit\Framework\TestCase;
use Test\Fixtures\Interfaces\ClientOverrideRepository;
use Test\Fixtures\Interfaces\DynamicSqlRepository;
use Test\Fixtures\Interfaces\NoMapperRepository;
use Test\Fixtures\Interfaces\ResultMapOnNonSelectRepository;
use Test\Fixtures\Interfaces\ResultMapWithoutSelectRepository;
use Test\Fixtures\Interfaces\ScalarReturnRepository;
use Test\Fixtures\Interfaces\SimpleUserRepository;
use Test\Fixtures\Interfaces\TextParamRepository;

final class AttributeParserTest extends TestCase
{
    private AttributeParser $parser;

    protected function setUp(): void
    {
        $this->parser = new AttributeParser();
    }

    public function testParsesSimpleSelect(): void
    {
        $mapper = $this->parser->parse(SimpleUserRepository::class);

        $this->assertSame('App\User', $mapper->getNamespace());
        $this->assertSame(SimpleUserRepository::class, $mapper->getInterface());

        $stmt = $mapper->getStatement('getById');
        $this->assertNotNull($stmt);
        $this->assertSame(StatementIr::KIND_SELECT, $stmt->getKind());
        $this->assertSame('SELECT * FROM users WHERE id = #{id}', $stmt->getSql());
    }

    public function testParsesInsertUpdateDelete(): void
    {
        $mapper = $this->parser->parse(SimpleUserRepository::class);

        $insert = $mapper->getStatement('create');
        $this->assertNotNull($insert);
        $this->assertSame(StatementIr::KIND_INSERT, $insert->getKind());

        $update = $mapper->getStatement('updateName');
        $this->assertNotNull($update);
        $this->assertSame(StatementIr::KIND_UPDATE, $update->getKind());

        $delete = $mapper->getStatement('delete');
        $this->assertNotNull($delete);
        $this->assertSame(StatementIr::KIND_DELETE, $delete->getKind());
    }

    public function testExtractsParamsFromSql(): void
    {
        $mapper = $this->parser->parse(SimpleUserRepository::class);

        $stmt = $mapper->getStatement('create');
        $this->assertNotNull($stmt);
        $paramNames = $stmt->getParamNames();
        $this->assertContains('name', $paramNames);
        $this->assertContains('email', $paramNames);
    }

    public function testExtractsTextParams(): void
    {
        $mapper = $this->parser->parse(TextParamRepository::class);

        $stmt = $mapper->getStatement('getById');
        $this->assertNotNull($stmt);
        $this->assertContains('tableName', $stmt->getTextParams());
        $this->assertContains('id', $stmt->getParamNames());
    }

    public function testClientOverrideOnStatement(): void
    {
        $mapper = $this->parser->parse(ClientOverrideRepository::class);

        $defaultStmt = $mapper->getStatement('getByIdDefault');
        $this->assertNotNull($defaultStmt);
        $this->assertSame('primary', $defaultStmt->getClient());

        $replicaStmt = $mapper->getStatement('getByIdReplica');
        $this->assertNotNull($replicaStmt);
        $this->assertSame('replica', $replicaStmt->getClient());
    }

    public function testResultMapReference(): void
    {
        $mapper = $this->parser->parse(SimpleUserRepository::class);

        $stmt = $mapper->getStatement('getById');
        $this->assertNotNull($stmt);
        $this->assertSame('UserMap', $stmt->getResultMapId());
    }

    public function testResultTypeOnSelect(): void
    {
        $mapper = $this->parser->parse(SimpleUserRepository::class);

        $stmt = $mapper->getStatement('findByEmail');
        $this->assertNotNull($stmt);
        $this->assertSame('App\User\User', $stmt->getSelectResultType());
    }

    public function testReturnTypeFromInterface(): void
    {
        $mapper = $this->parser->parse(ScalarReturnRepository::class);

        $countStmt = $mapper->getStatement('countUsers');
        $this->assertNotNull($countStmt);
        $this->assertSame('int', $countStmt->getReturnType());

        $existsStmt = $mapper->getStatement('userExists');
        $this->assertNotNull($existsStmt);
        $this->assertSame('bool', $existsStmt->getReturnType());

        $nameStmt = $mapper->getStatement('getUserName');
        $this->assertNotNull($nameStmt);
        $this->assertSame('string', $nameStmt->getReturnType());
    }

    public function testNullableReturnType(): void
    {
        $mapper = $this->parser->parse(SimpleUserRepository::class);

        $stmt = $mapper->getStatement('findByEmail');
        $this->assertNotNull($stmt);
        $this->assertTrue($stmt->returnAllowsNull());
    }

    public function testResultMapOnNonSelectThrows(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('#[ResultMap]');

        $this->parser->parse(ResultMapOnNonSelectRepository::class);
    }

    public function testResultMapWithoutStatementThrows(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('#[ResultMap]');

        $this->parser->parse(ResultMapWithoutSelectRepository::class);
    }

    public function testMissingMapperAttributeThrows(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('#[Mapper]');

        $this->parser->parse(NoMapperRepository::class);
    }

    public function testMethodWithoutAttributeSkipped(): void
    {
        $mapper = $this->parser->parse(SimpleUserRepository::class);

        $this->assertNull($mapper->getStatement('customMethod'));
    }

    public function testDynamicSqlInAttribute(): void
    {
        $mapper = $this->parser->parse(DynamicSqlRepository::class);

        $stmt = $mapper->getStatement('search');
        $this->assertNotNull($stmt);
        $this->assertTrue($stmt->isDynamic());
        $this->assertNotNull($stmt->getSqlNodes());
        $this->assertNotEmpty($stmt->getSqlNodes());
    }

    public function testDefaultClient(): void
    {
        $mapper = $this->parser->parse(SimpleUserRepository::class);

        $stmt = $mapper->getStatement('getById');
        $this->assertNotNull($stmt);
        $this->assertSame('default', $stmt->getClient());
    }
}
