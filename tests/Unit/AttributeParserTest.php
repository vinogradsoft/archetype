<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use Archetype\Codegen\Parser\AttributeParser;
use Archetype\Codegen\Parser\MapperXmlParser;
use Archetype\Mapping\Mapper;
use Archetype\Mapping\ResultMap;
use Archetype\Mapping\Select;
use PHPUnit\Framework\TestCase;
use Test\Support\Interfaces\ClientOverrideRepository;
use Test\Support\Interfaces\DynamicSqlRepository;
use Test\Support\Interfaces\NoMapperRepository;
use Test\Support\Interfaces\ResultMapOnNonSelectRepository;
use Test\Support\Interfaces\ResultMapWithoutSelectRepository;
use Test\Support\Interfaces\ScalarReturnRepository;
use Test\Support\Interfaces\SimpleUserRepository;
use Test\Support\Interfaces\TextParamRepository;

final class AttributeParserTest extends TestCase
{
    private MappingCompiler $compiler;

    protected function setUp(): void
    {
        $this->compiler = new MappingCompiler();
    }

    public function testParsesSimpleSelect(): void
    {
        $mapper = $this->compiler->validateAttributes(SimpleUserRepository::class);

        $this->assertSame('App\User', $mapper->getNamespace());
        $this->assertSame(SimpleUserRepository::class, $mapper->getInterface()->name);

        $stmt = $mapper->getStatement('getById');
        $this->assertNotNull($stmt);
        $this->assertSame(StatementIr::KIND_SELECT, $stmt->getKind());
        $this->assertSame('SELECT * FROM users WHERE id = :id', $stmt->getSql());
    }

    public function testParsesInsertUpdateDelete(): void
    {
        $mapper = $this->compiler->validateAttributes(SimpleUserRepository::class);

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
        $mapper = $this->compiler->validateAttributes(SimpleUserRepository::class);

        $stmt = $mapper->getStatement('create');
        $this->assertNotNull($stmt);
        $paramNames = $stmt->getParamNames();
        $this->assertContains('name', $paramNames);
        $this->assertContains('email', $paramNames);
    }

    public function testTextParamsRequireAnExplicitMode(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('Text substitution requires textSubstitution');
        $this->compiler->validateAttributes(TextParamRepository::class);
    }

    public function testTextParamsInheritTheMapperMode(): void
    {
        $draft = (new MapperXmlParser())->parseDraft('<mapper namespace="App\Dynamic" textSubstitution="identifier"/>');
        (new AttributeParser())->collectInto($draft, TextParamRepository::class);
        $mapper = $this->compiler->validateDraft($draft);
        $stmt = $mapper->getStatement('getById');
        $this->assertNotNull($stmt);
        self::assertSame('identifier', $stmt->getTextSubstitution());
        $this->assertContains('tableName', $stmt->getTextParams());
        $this->assertContains('id', $stmt->getParamNames());
    }

    public function testClientOverrideOnStatement(): void
    {
        $mapper = $this->compiler->validateAttributes(ClientOverrideRepository::class);

        $defaultStmt = $mapper->getStatement('getByIdDefault');
        $this->assertNotNull($defaultStmt);
        $this->assertSame('primary', $defaultStmt->getClient());

        $replicaStmt = $mapper->getStatement('getByIdReplica');
        $this->assertNotNull($replicaStmt);
        $this->assertSame('replica', $replicaStmt->getClient());
    }

    public function testStandaloneAttributesRejectUnknownResultMap(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('Unknown resultMap id: UserMap');

        $this->compiler->validateAttributes(UnknownAttributeMap::class);
    }

    public function testClassNameIsNotAScalarResultType(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('Unsupported select resultType: App\User\User');

        $this->compiler->validateAttributes(AttributeClassResult::class);
    }

    public function testAttributeBindsMustMatchMethodParameters(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage("Unknown parameter 'missing'");

        $this->compiler->validateAttributes(InvalidAttributeBind::class);
    }

    public function testAttributeResultMustMatchMethodReturnType(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('resultType');

        $this->compiler->validateAttributes(InvalidAttributeResult::class);
    }

    public function testPlaceholderOrderDoesNotChangeTheMethodSignature(): void
    {
        $mapper = $this->compiler->validateAttributes(OrderedAttributeBinds::class);
        $statement = $mapper->getStatement('read');
        self::assertNotNull($statement);
        self::assertSame(['id', 'groupId'], $statement->getParamOrder());
    }

    public function testResultTypeOnSelect(): void
    {
        $mapper = $this->compiler->validateAttributes(SimpleUserRepository::class);

        $stmt = $mapper->getStatement('findByEmail');
        $this->assertNotNull($stmt);
        $this->assertSame('int', $stmt->getSelectResultType());
    }

    public function testReturnTypeFromInterface(): void
    {
        $mapper = $this->compiler->validateAttributes(ScalarReturnRepository::class);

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
        $mapper = $this->compiler->validateAttributes(SimpleUserRepository::class);

        $stmt = $mapper->getStatement('findByEmail');
        $this->assertNotNull($stmt);
        $this->assertTrue($stmt->returnAllowsNull());
    }

    public function testResultMapOnNonSelectThrows(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('#[ResultMap]');

        $this->compiler->validateAttributes(ResultMapOnNonSelectRepository::class);
    }

    public function testResultMapWithoutStatementThrows(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('#[ResultMap]');

        $this->compiler->validateAttributes(ResultMapWithoutSelectRepository::class);
    }

    public function testMissingMapperAttributeThrows(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('#[Mapper]');

        $this->compiler->validateAttributes(NoMapperRepository::class);
    }

    public function testMethodWithoutAttributeSkipped(): void
    {
        $mapper = $this->compiler->validateAttributes(SimpleUserRepository::class);

        $this->assertNull($mapper->getStatement('customMethod'));
    }

    public function testDynamicSqlInAttribute(): void
    {
        $mapper = $this->compiler->validateAttributes(DynamicSqlRepository::class);

        $stmt = $mapper->getStatement('search');
        $this->assertNotNull($stmt);
        $this->assertTrue($stmt->isDynamic());
        $this->assertNotNull($stmt->getSqlNodes());
        $this->assertNotEmpty($stmt->getSqlNodes());
        self::assertSame(['name', 'email'], $stmt->getParamNames());
    }

    public function testStaticAttributeSqlKeepsXmlMetacharactersAndNativeOperators(): void
    {
        $statement = $this->compiler->validateAttributes(ComparisonQuery::class)->getStatement('find');
        self::assertSame("SELECT '<if> & two' FROM posts /* <where> */ WHERE id < :id AND mask & 1 = 1", $statement->getSql());
    }

    public function testDefaultClient(): void
    {
        $mapper = $this->compiler->validateAttributes(SimpleUserRepository::class);

        $stmt = $mapper->getStatement('getById');
        $this->assertNotNull($stmt);
        $this->assertSame('default', $stmt->getClient());
    }

    public function testInvalidControlTagIdentifiesTheMethod(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage(InvalidAttributeChoose::class . '::find() SQL text in <choose>');
        $this->compiler->validateAttributes(InvalidAttributeChoose::class);
    }
}

#[Mapper(namespace: 'App\InvalidChoose')]
interface InvalidAttributeChoose
{
    #[Select('SELECT 1 <choose>WHERE 1 = 0<when test="flag">WHERE 1 = 1</when></choose>')]
    public function find(bool $flag): array;
}

#[Mapper(namespace: 'App\Comparison')]
interface ComparisonQuery
{
    #[Select("SELECT '<if> & two' FROM posts /* <where> */ WHERE id < #{id} AND mask & 1 = 1")]
    public function find(int $id): array;
}

#[Mapper(namespace: 'App\Unsupported')]
interface AttributeClassResult
{
    #[Select('SELECT id, name FROM users WHERE id = #{id}', resultType: 'App\User\User')]
    public function read(int $id): ?\App\User\User;
}

#[Mapper(namespace: 'App\MissingMap')]
interface UnknownAttributeMap
{
    #[Select('SELECT id, name FROM users WHERE id = #{id}')]
    #[ResultMap('UserMap')]
    public function read(int $id): ?\App\User\User;
}

#[Mapper(namespace: 'App\UnknownBind')]
interface InvalidAttributeBind
{
    #[Select('SELECT name FROM users WHERE id = #{missing}')]
    public function read(int $id): ?string;
}

#[Mapper(namespace: 'App\Mismatch')]
interface InvalidAttributeResult
{
    #[Select('SELECT name FROM users WHERE id = #{id}', resultType: 'string')]
    public function read(int $id): int;
}

#[Mapper(namespace: 'App\Ordered')]
interface OrderedAttributeBinds
{
    #[Select('SELECT name FROM users WHERE group_id = #{groupId} AND id = #{id}')]
    public function read(int $id, int $groupId): ?string;
}
