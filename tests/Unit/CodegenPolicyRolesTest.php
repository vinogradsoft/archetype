<?php
declare(strict_types=1);

namespace Test\Unit\PolicyRoles;

use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\SelectOptionsIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use Archetype\Codegen\Parser\AttributeParser;
use Archetype\Codegen\Parser\MapperDraft;
use Archetype\Codegen\Parser\MapperXmlParser;
use Archetype\Mapping\Insert;
use Archetype\Mapping\Mapper;
use Archetype\Policy\PolicyScopeProvider;
use Archetype\Policy\SqlPolicyScope;
use PHPUnit\Framework\TestCase;

interface BooleanReader
{
    public function run(bool $shared): array;
}

final class Scope implements PolicyScopeProvider
{
    public int $active = 1;

    public function providePolicyScope(): SqlPolicyScope
    {
        return SqlPolicyScope::none();
    }
}

interface ScopedReader
{
    public function run(Scope $shared): array;
}

interface Writer
{
    #[Insert('INSERT INTO items (id) VALUES (#{id})')]
    public function save(int $id, int $shared): void;
}

/** @group security */
final class CodegenPolicyRolesTest extends TestCase
{
    private const string TENANT = 'tenantColumn="org" tenantParam="shared"';
    private const string AUDIT = 'auditUpdatedByColumn="editor" auditActorParam="shared"';
    private const string DELETED = 'softDeleteColumn="deleted_at"';

    public static function conflicts(): iterable
    {
        $history = '<select id="run" resultType="array" withDeletedParam="shared">SELECT id FROM items</select>';
        $scope = '<select id="run" resultType="array" policyScopeParam="shared">SELECT id FROM items</select>';
        $insert = '<insert id="run">INSERT INTO items (id) VALUES (#{id})</insert>';
        $key = '<insert id="run">INSERT INTO items (id) VALUES (#{id})'
            . '<selectKey>SELECT id FROM items WHERE id = #{id}</selectKey></insert>';

        yield 'inferred signature' => [self::TENANT . ' ' . self::DELETED, $history, 'tenantParam', 'withDeletedParam'];
        yield 'boolean signature' => [
            self::TENANT . ' ' . self::DELETED, $history, 'tenantParam', 'withDeletedParam', BooleanReader::class,
        ];
        yield 'local bind' => [
            self::TENANT . ' ' . self::DELETED,
            '<select id="run" resultType="array" withDeletedParam="shared">'
            . '<bind name="first" value="1"/>SELECT id FROM items WHERE id >= #{first}</select>',
            'tenantParam', 'withDeletedParam',
        ];
        yield 'tenant and provider' => [self::TENANT, $scope, 'tenantParam', 'policyScopeParam'];
        yield 'flag and provider' => [
            self::DELETED, '<select id="run" resultType="array" withDeletedParam="shared" policyScopeParam="shared">'
            . 'SELECT id FROM items</select>', 'withDeletedParam', 'policyScopeParam',
        ];
        yield 'policy roles before a bind collision' => [
            self::TENANT, '<select id="run" resultType="array" policyScopeParam="shared">'
            . '<bind name="shared" value="1"/>SELECT id FROM items</select>', 'tenantParam', 'policyScopeParam',
        ];
        yield 'tenant and mapper filter' => [
            self::TENANT . ' globalFilter="active = #{shared}"',
            '<select id="run" resultType="array">SELECT id FROM items</select>', 'tenantParam', 'globalFilter',
        ];
        yield 'flag and statement filter' => [
            self::DELETED, '<select id="run" resultType="array" withDeletedParam="shared" applyGlobalFilter="false"'
            . ' globalFilter="active = #{shared}">SELECT id FROM items</select>', 'withDeletedParam', 'globalFilter',
        ];
        yield 'provider and filter object' => [
            'globalFilter="active = #{shared.active}"', $scope, 'policyScopeParam', 'globalFilter',
        ];
        yield 'implicit property on the provider' => [
            'globalFilter="active = #{active}"', $scope, 'policyScopeParam', 'globalFilter', ScopedReader::class,
        ];
        yield 'direct insert' => [self::TENANT . ' ' . self::AUDIT, $insert, 'tenantParam', 'auditActorParam'];
        yield 'direct update' => [
            self::TENANT . ' ' . self::AUDIT,
            '<update id="run">UPDATE items SET active = 1 WHERE id = #{id}</update>', 'tenantParam', 'auditActorParam',
        ];
        yield 'graph insert' => [
            self::TENANT . ' ' . self::AUDIT,
            '<resultMap id="Station" type="Test\Support\WeatherStation" insert="run"><id property="id" column="id"/></resultMap>'
            . $insert, 'tenantParam', 'auditActorParam',
        ];
        yield 'tenant and key filter' => [
            self::TENANT . ' globalFilter="active = #{shared.active}"', $key, 'tenantParam', 'globalFilter',
        ];
        yield 'creator and key filter' => [
            'auditCreatedByColumn="creator" auditActorParam="shared" globalFilter="active = #{shared}"',
            $key, 'auditActorParam', 'globalFilter',
        ];
    }

    /** @dataProvider conflicts */
    public function testConflictingRolesFailBeforePlanning(
        string $options, string $statement, string $first, string $second, ?string $interface = null,
    ): void {
        $xml = <<<XML
            <mapper namespace="Test\Generated\Roles" {$options}>
              {$statement}
            </mapper>
            XML;
        $draft = (new MapperXmlParser())->parseDraft($xml, $interface);
        $compiler = new MappingCompiler();
        foreach (['validateDraft', 'compileDraft'] as $method) {
            try {
                $compiler->$method($draft);
                self::fail("{$method} accepted one argument for {$first} and {$second}");
            } catch (MappingException $error) {
                self::assertSame('run', $error->statementId);
                self::assertSame(2, $error->xmlLine);
                self::assertSame(
                    "Statement 'run' uses parameter 'shared' for multiple policy roles ({$first}, {$second}). "
                    . 'Use a separate argument for each role.',
                    $error->description,
                );
            }
        }
    }

    public function testAttributeWriteInheritsTheXmlPoliciesAfterPartialValidation(): void
    {
        $xml = <<<'XML'
            <mapper namespace="Test\Generated\HybridRoles" tenantColumn="org" tenantParam="shared"
                    auditCreatedByColumn="creator" auditActorParam="shared"/>
            XML;
        $compiler = new MappingCompiler();
        $draft = (new MapperXmlParser())->parseDraft($xml, Writer::class);
        $compiler->validateDraft($draft);
        $mapper = new Mapper('Test\Generated\HybridRoles');
        (new AttributeParser())->collectInto($draft, Writer::class, $mapper);
        foreach ([
            fn() => $compiler->validateDraft($draft),
            fn() => $compiler->compileDraft($draft),
            fn() => $compiler->compileXml($xml, Writer::class, hybrid: $mapper),
        ] as $compile) {
            try {
                $compile();
                self::fail('Accepted a shared tenant and creator in an attributed INSERT');
            } catch (MappingException $error) {
                self::assertSame('save', $error->statementId);
                self::assertStringContainsString(Writer::class . '::save()', $error->description);
                self::assertStringContainsString('tenantParam', $error->description);
                self::assertStringContainsString('auditActorParam', $error->description);
            }
        }
    }

    public function testManualDraftChecksFilterArgumentsEvenWhenAbsentFromTheSqlBody(): void
    {
        $draft = new MapperDraft(new MapperIr('DraftRoles'));
        $draft->mapper->addStatement(new StatementIr(
            'select', 'read', 'SELECT id FROM items',
            select: new SelectOptionsIr(resultType: 'array', globalFilters: ['active = #{org}'], globalFilterParams: ['org']),
            tenantColumn: 'org', tenantParam: 'org',
        ));
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage("parameter 'org' for multiple policy roles (tenantParam, globalFilter)");
        (new MappingCompiler())->validateDraft($draft);
    }

    public function testOnlyActiveRolesWithinOneMethodReserveAnArgument(): void
    {
        $xml = <<<'XML'
            <mapper namespace="Test\Generated\IndependentRoles" tenantColumn="org" tenantParam="shared"
                    auditActorParam="shared" auditCreatedByColumn="creator" softDeleteColumn="deleted_at"
                    globalFilter="active = #{shared}">
              <select id="filtered" resultType="array" applyTenantScope="false">
                <bind name="first" value="1"/>SELECT id FROM items WHERE id >= #{first}
              </select>
              <select id="history" resultType="array" applyGlobalFilter="false" withDeletedParam="Shared">
                SELECT id FROM items WHERE org = #{shared}
              </select>
              <update id="edit">UPDATE items SET active = 1 WHERE id = #{id}</update>
              <insert id="add" applyTenantScope="false">
                <bind name="enabled" value="1"/>INSERT INTO items (id, active) VALUES (#{id}, #{enabled})
                <selectKey>SELECT last_insert_rowid()</selectKey>
              </insert>
            </mapper>
            XML;
        $mapping = (new MappingCompiler())->compileXml($xml);
        self::assertSame(['shared'], $mapping->statement('filtered')->parameterOrder);
        self::assertSame(['shared', 'Shared'], $mapping->statement('history')->parameterOrder);
        self::assertSame(['id', 'shared'], $mapping->statement('edit')->parameterOrder);
        self::assertSame(['id', 'shared'], $mapping->statement('add')->parameterOrder);
    }

    public static function localConflicts(): iterable
    {
        yield 'tenant' => [
            self::TENANT, '<select id="run" resultType="array"><bind name="shared" value="1"/>SELECT id FROM items</select>',
            "Bind name collides with policy parameter 'shared' in run",
        ];
        yield 'second filter input' => [
            'globalFilter="listed = #{listed} AND active = #{options.active}"',
            '<select id="run" resultType="array"><bind name="options" value="1"/>SELECT id FROM items</select>',
            "Bind name collides with policy parameter 'options.active' in run",
        ];
        yield 'key filter' => [
            self::TENANT . ' globalFilter="active = #{options.active}"',
            '<insert id="run"><bind name="options" value="1"/>INSERT INTO items (code) VALUES (#{code})'
            . '<selectKey>SELECT id FROM items WHERE code = #{code}</selectKey></insert>',
            "Bind 'options' is unavailable to selectKey in insert 'run'",
        ];
    }

    /** @dataProvider localConflicts */
    public function testDistinctRolesPreserveLocalBindDiagnostics(string $options, string $statement, string $message): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage($message);
        (new MappingCompiler())->compileXml('<mapper namespace="BoundRoles" ' . $options . '>' . $statement . '</mapper>');
    }
}
