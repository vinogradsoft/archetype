<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Ir\InsertOptionsIr;
use Archetype\Codegen\Ir\SelectKeyIr;
use Archetype\Codegen\Ir\SelectOptionsIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Ir\UpdateOptionsIr;
use Archetype\Codegen\Ir\WriteOptionsIr;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use PHPUnit\Framework\TestCase;

final class StatementIrTest extends TestCase
{
    public static function invalidOptions(): iterable
    {
        $select = new SelectOptionsIr(lockMode: SelectOptionsIr::LOCK_SHARE);
        $insert = new InsertOptionsIr(returning: 'id');
        $update = new UpdateOptionsIr(optimisticLock: true);
        $write = new WriteOptionsIr(bulkParam: 'rows');
        yield 'unknown operation' => ['call', []];
        yield 'read with insert options' => ['select', ['insert' => $insert]];
        yield 'read with update options' => ['select', ['update' => $update]];
        yield 'read with write options' => ['select', ['write' => $write]];
        yield 'two result descriptions' => ['select', [
            'resultMapId' => 'UserMap', 'select' => new SelectOptionsIr(resultType: 'int'),
        ]];
        yield 'insert with lock' => ['insert', ['select' => $select]];
        yield 'insert with optimistic lock' => ['insert', ['update' => $update]];
        yield 'insert with scalar and map' => ['insert', ['resultMapId' => 'UserMap', 'insert' => $insert]];
        yield 'insert without returning' => ['insert', ['resultMapId' => 'UserMap']];
        yield 'assignment without map' => ['insert', ['insert' => new InsertOptionsIr(returning: '*', assignToParam: 'user')]];
        yield 'bulk with returning' => ['insert', ['write' => $write, 'insert' => $insert]];
        yield 'bulk with key' => ['insert', [
            'write' => $write, 'insert' => new InsertOptionsIr(new SelectKeyIr('SELECT 1')),
        ]];
        yield 'update with select options' => ['update', ['select' => $select]];
        yield 'update with insert options' => ['update', ['insert' => $insert]];
        yield 'update with result map' => ['update', ['resultMapId' => 'UserMap']];
        yield 'delete with select options' => ['delete', ['select' => $select]];
        yield 'delete with insert options' => ['delete', ['insert' => $insert]];
        yield 'delete with update options' => ['delete', ['update' => $update]];
        yield 'delete with result map' => ['delete', ['resultMapId' => 'UserMap']];
        yield 'delete with audit assignments' => ['delete', ['write' => new WriteOptionsIr(auditActorParam: 'actor')]];
    }

    /** @dataProvider invalidOptions */
    public function testInvalidOptionsCannotEnterTheDraft(string $kind, array $options): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new StatementIr($kind, 'change', 'SQL', ...$options);
    }

    public function testReturningRowsCanBeMappedAndAssignedByInsert(): void
    {
        $insert = new StatementIr(
            'insert', 'create', 'INSERT INTO users DEFAULT VALUES',
            resultMapId: 'UserMap', insert: new InsertOptionsIr(returning: '*', assignToParam: 'user'),
        );
        self::assertSame('UserMap', $insert->resultMapId);
        self::assertSame('user', $insert->insert->assignToParam);
        self::assertNotNull($insert->write);
        self::assertNull($insert->select);
        self::assertNull($insert->update);
    }

    public static function invalidXml(): iterable
    {
        yield 'select' => ['select', 'bulkParam="rows"', 'bulkParam'];
        yield 'insert' => ['insert', 'lock="share"', 'lock'];
        yield 'update' => ['update', 'returning="*"', 'returning'];
        yield 'delete' => ['delete', 'optimisticLock="true"', 'optimisticLock'];
        yield 'write argument' => ['delete', 'writeParam="item"', 'writeParam requires writeMap'];
        yield 'version' => ['update', 'versionProperty="version"', 'versionProperty requires optimisticLock'];
        yield 'map' => ['insert', 'resultMap="UserMap" returning="id"', 'resultMap is only allowed'];
    }

    /** @dataProvider invalidXml */
    public function testCompilerRejectsInvalidOptionsAtTheSource(string $kind, string $attributes, string $reason): void
    {
        $xml = <<<XML
            <mapper namespace="Test\Invalid">
              <{$kind} id="change" profile="local" {$attributes}>SELECT 1</{$kind}>
            </mapper>
            XML;
        try {
            (new MappingCompiler())->compileXml($xml, profile: 'local');
            self::fail('Cross-operation options reached planning.');
        } catch (MappingException $error) {
            self::assertSame('change', $error->statementId);
            self::assertSame('local', $error->statementProfile);
            self::assertSame(2, $error->xmlLine);
            self::assertStringContainsString($reason, $error->description);
        }
    }
}
