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
        $this->assertSame(StatementIr::KIND_SELECT, $stmt->kind);
        $this->assertSame('SELECT * FROM users WHERE id = :id', $stmt->sql);
    }

    public function testParsesInsertUpdateDelete(): void
    {
        $mapper = $this->compiler->validateAttributes(SimpleUserRepository::class);

        $insert = $mapper->getStatement('create');
        $this->assertNotNull($insert);
        $this->assertSame(StatementIr::KIND_INSERT, $insert->kind);

        $update = $mapper->getStatement('updateName');
        $this->assertNotNull($update);
        $this->assertSame(StatementIr::KIND_UPDATE, $update->kind);

        $delete = $mapper->getStatement('delete');
        $this->assertNotNull($delete);
        $this->assertSame(StatementIr::KIND_DELETE, $delete->kind);
    }

    public function testExtractsParamsFromSql(): void
    {
        $mapper = $this->compiler->validateAttributes(SimpleUserRepository::class);

        $stmt = $mapper->getStatement('create');
        $this->assertNotNull($stmt);
        $paramNames = $stmt->inputs->params;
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
        self::assertSame('identifier', $stmt->textSubstitution);
        $this->assertContains('tableName', $stmt->inputs->textParams);
        $this->assertContains('id', $stmt->inputs->params);
    }

    public function testClientOverrideOnStatement(): void
    {
        $mapper = $this->compiler->validateAttributes(ClientOverrideRepository::class);

        $defaultStmt = $mapper->getStatement('getByIdDefault');
        $this->assertNotNull($defaultStmt);
        $this->assertSame('primary', $defaultStmt->client);

        $replicaStmt = $mapper->getStatement('getByIdReplica');
        $this->assertNotNull($replicaStmt);
        $this->assertSame('replica', $replicaStmt->client);
    }

    public function testStandaloneAttributesRejectUnknownResultMap(): void
    {
        try {
            $this->compiler->validateAttributes(UnknownAttributeMap::class);
            self::fail('Expected a missing result map.');
        } catch (MappingException $error) {
            self::assertSame(UnknownAttributeMap::class . '::read() Unknown resultMap id: UserMap', $error->getMessage());
            self::assertSame('read', $error->statementId);
            self::assertNull($error->xmlLine);
        }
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
        $this->expectExceptionMessage(InvalidAttributeResult::class . '::read() Select resultType');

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
        $this->assertSame('int', $stmt->select?->resultType);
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
        $this->assertTrue($stmt->signature->returnType->allowsNull ?? false);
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

    public function testMissingMapperArgumentIsReportedAtTheDeclaringInterface(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage(MissingMapperName::class . ' #[Mapper]');
        $this->compiler->validateAttributes(MissingMapperName::class);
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
        $this->assertNotNull($stmt->sqlNodes);
        $this->assertNotEmpty($stmt->sqlNodes);
        self::assertSame(['name', 'email'], $stmt->inputs->params);
    }

    public function testStaticAttributeSqlKeepsXmlMetacharactersAndNativeOperators(): void
    {
        $statement = $this->compiler->validateAttributes(ComparisonQuery::class)->getStatement('find');
        self::assertSame("SELECT '<if> & two' FROM posts /* <where> */ WHERE id < :id AND mask & 1 = 1", $statement->sql);
    }

    public function testDefaultClient(): void
    {
        $mapper = $this->compiler->validateAttributes(SimpleUserRepository::class);

        $stmt = $mapper->getStatement('getById');
        $this->assertNotNull($stmt);
        $this->assertSame('default', $stmt->client);
    }

    public function testInvalidControlTagIdentifiesTheMethod(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage(InvalidAttributeChoose::class . '::find() SQL text in <choose>');
        $this->compiler->validateAttributes(InvalidAttributeChoose::class);
    }

    public function testUnescapedDynamicSqlIdentifiesTheMethodWithoutInventingAnXmlLocation(): void
    {
        try {
            (new AttributeParser())->parseDraft(UnescapedDynamicSql::class);
            self::fail('Dynamic markup must follow XML escaping rules.');
        } catch (MappingException $error) {
            self::assertStringContainsString(UnescapedDynamicSql::class . '::read()', $error->description);
            self::assertStringContainsString('Failed to parse dynamic SQL', $error->description);
            self::assertSame('read', $error->statementId);
            self::assertNull($error->xmlLine);
        }
    }
}

#[Mapper]
interface MissingMapperName {}

#[Mapper('App\Unescaped')]
interface UnescapedDynamicSql
{
    #[Select('SELECT 1 <if test="active">WHERE 1 < 2</if>')]
    public function read(bool $active): int;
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
