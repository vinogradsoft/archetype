<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\GeneratedFiles;
use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\Parser\MapperXmlParser;
use Archetype\Database\Client;
use Archetype\Database\ClientRegistry;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClasses;

final class FieldSetItem
{
    public int $id = 7;
    public int $tenant = 42;
    public ?string $title = null;
    public string $note = 'text';
    public int $quantity = 0;
    public bool $active = false;
    public int $version = 3;
}

interface FieldSetRepository
{
    public function updateItem(FieldSetItem $item, array $fields): void;
}

interface ScopedFieldSetRepository
{
    public function updateItem(FieldSetItem $item, array $fields, int $actorId, int $tenantId): void;
}

final class CodegenFieldSetTest extends TestCase
{
    private const string UPDATE = <<<'XML'
        UPDATE   items
        <set>
            <if test="fields.note"> note = #{item.note}, </if>
            <if test="(fields.title)"> title = #{item.title}, </if>
            <if test="fields.active"> active = #{item.active}, </if>
            <if test="((fields.quantity))"> quantity   = #{item.quantity}, </if>
            <if test="fields.version"> version = #{item.version} + 1 </if>
        </set>
        WHERE id = #{item.id} AND version = #{item.version} AND kind = 'two  spaces'
        XML;

    public function testAllMasksKeepXmlOrderAndOnlyBindSelectedValues(): void
    {
        $item = new FieldSetItem();
        $keys = ['note', 'title', 'active', 'quantity', 'version'];
        $client = $this->createMock(Client::class);
        $client->expects(self::exactly(31))->method('update')->willReturnCallback(
            static function (string $sql, array $bind) use (&$actual): array {
                $actual = [$sql, $bind];
                return ['rowCount' => 1];
            }
        );
        [$data, $code] = $this->generate(self::UPDATE, $client);
        self::assertStringNotContainsString('normalizeSql(', $code);
        self::assertStringNotContainsString('applySet(', $code);
        self::assertSame(count($keys), substr_count($code, 'array_key_exists('));

        for ($mask = 1; $mask < 32; ++$mask) {
            $fields = ['unknown' => true];
            $parts = [];
            $values = [];
            foreach ($keys as $bit => $key) {
                if (($mask & (1 << $bit)) === 0) {
                    continue;
                }
                $fields[$key] = $bit % 2 ? false : null;
                $parts[] = "$key = :item__$key" . ($key === 'version' ? ' + 1' : '');
                $values['item__' . $key] = $item->$key;
            }
            $values['item__id'] = $item->id;
            $values['item__version'] = $item->version;
            $data->updateItem($item, array_reverse($fields));
            self::assertSame([
                'UPDATE items SET ' . implode(', ', $parts)
                    . " WHERE id = :item__id AND version = :item__version AND kind = 'two  spaces'",
                $values,
            ], $actual, "mask $mask");
        }
    }

    public function testHeadAndTailBindingsSurroundUnpaddedAssignments(): void
    {
        $client = $this->createMock(Client::class);
        $client->expects(self::once())->method('update')->with(
            'UPDATE items JOIN tenants ON tenants.id = :item__tenant SET title = :item__title,note = :item__note WHERE id = :item__id',
            self::identicalTo(['item__tenant' => 42, 'item__title' => null, 'item__note' => 'text', 'item__id' => 7])
        )->willReturn(['rowCount' => 1]);
        [$data] = $this->generate(<<<'XML'
            UPDATE items JOIN tenants ON tenants.id = #{item.tenant}
            <set>
                <if test="fields.title">title = #{item.title},</if>
                <if test="fields.note">note = #{item.note},</if>
            </set>
            WHERE id = #{item.id}
            XML, $client);
        $data->updateItem(new FieldSetItem(), ['note' => false, 'title' => null]);
    }

    public function testQuotedValuesUseTheGeneralSqlRendererAndStillTestKeyPresence(): void
    {
        $client = $this->createMock(Client::class);
        $client->expects(self::once())->method('update')->with(
            "UPDATE items SET note = 'a  b,',title = :item__title WHERE id = :item__id",
            self::identicalTo(['item__title' => null, 'item__id' => 7])
        )->willReturn(['rowCount' => 1]);
        [$data, $code] = $this->generate(<<<'XML'
            UPDATE items
            <set>
                <if test="fields.note">note = 'a  b,',</if>
                <if test="fields.title">title = #{item.title},</if>
            </set>
            WHERE id = #{item.id}
            XML, $client);
        self::assertStringContainsString('applySet(', $code);
        $data->updateItem(new FieldSetItem(), ['title' => false, 'note' => null]);
    }

    public function testCommentAfterLastFieldDoesNotHideItsComma(): void
    {
        $client = $this->createMock(Client::class);
        $client->expects(self::once())->method('update')->with(
            'UPDATE items SET note = :item__note /* note */ WHERE id = :item__id',
            self::identicalTo(['item__note' => 'text', 'item__id' => 7])
        )->willReturn(['rowCount' => 1]);
        [$data] = $this->generate(
            'UPDATE items <set><if test="fields.note">note = #{item.note}, /* note */</if></set> WHERE id = #{item.id}',
            $client
        );
        $data->updateItem(new FieldSetItem(), ['note' => true]);
    }

    public function testCompiledSetKeepsAuditAndTenantBindings(): void
    {
        $client = $this->createMock(Client::class);
        $client->expects(self::once())->method('update')->with(
            'UPDATE items SET note = :item__note, updated_by = :actorId WHERE id = :item__id AND tenant_id = :tenantId',
            self::identicalTo(['item__note' => 'text', 'item__id' => 7, 'actorId' => 11, 'tenantId' => 42])
        )->willReturn(['rowCount' => 1]);
        [$data, $code] = $this->generate(
            'UPDATE items <set><if test="fields.note">note = #{item.note},</if></set> WHERE id = #{item.id}',
            $client,
            ScopedFieldSetRepository::class,
            'tenantColumn="tenant_id" tenantParam="tenantId" auditUpdatedByColumn="updated_by" auditActorParam="actorId"'
        );
        self::assertStringNotContainsString('applySet(', $code);
        $data->updateItem(new FieldSetItem(), ['note' => true], 11, 42);
    }

    public function testCompoundConditionsAreNotFieldMasks(): void
    {
        $client = $this->createMock(Client::class);
        $client->expects(self::once())->method('update')->with(
            'UPDATE items SET note = :item__note WHERE id = :item__id',
            self::identicalTo(['item__note' => 'text', 'item__id' => 7])
        )->willReturn(['rowCount' => 1]);
        [$data, $code] = $this->generate(<<<'XML'
            UPDATE items
            <set>
                <if test="fields.title and fields.active">title = #{item.title},</if>
                <if test="fields.quantity == 1">quantity = #{item.quantity},</if>
                <if test="!fields.disabled">note = #{item.note},</if>
            </set>
            WHERE id = #{item.id}
            XML, $client);
        self::assertStringContainsString('applySet(', $code);
        $data->updateItem(new FieldSetItem(), ['title' => true, 'active' => false, 'quantity' => 2]);
    }

    public function testEmptyOrUnknownOnlyMasksNeverReachTheDriver(): void
    {
        $client = $this->createMock(Client::class);
        $client->expects(self::never())->method('update');
        foreach ([self::UPDATE, str_replace('note =', '`note` =', self::UPDATE)] as $xml) {
            [$data] = $this->generate($xml, $client);
            foreach ([[], ['other' => true]] as $fields) {
                try {
                    $data->updateItem(new FieldSetItem(), $fields);
                    self::fail('A mask must select at least one assignment');
                } catch (\InvalidArgumentException $e) {
                    self::assertSame('No fields selected for SET', $e->getMessage());
                }
            }
        }
    }

    public function testAnEmptyFieldAssignmentFailsDuringGeneration(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Empty SET assignment for fields.note');
        $this->generate(str_replace('note = #{item.note}', '', self::UPDATE), $this->createMock(Client::class));
    }

    private function generate(
        string $update,
        Client $client,
        string $interface = FieldSetRepository::class,
        string $attributes = ''
    ): array {
        $prefix = 'Fields' . substr(hash('sha256', $interface . $attributes . $update), 0, 12);
        $draft = (new MapperXmlParser())->parseDraft(
            '<mapper namespace="Test\Integration\Generated" interface="' . $interface . '" ' . $attributes . '>'
            . '<update id="updateItem">' . $update . '</update></mapper>'
        );
        $draft->mapper->setClassPrefix($prefix);
        $mapping = (new MappingCompiler())->compileDraft($draft);
        $path = "Test/Integration/Generated/{$prefix}DataAccess.php";
        $code = (new StubGenerator())->generate($mapping)->all()[$path];
        $output = new GeneratedFiles();
        $output->add($prefix, [$path => $code]);
        GeneratedClasses::load($output);
        $registry = new ClientRegistry();
        $registry->register('default', static fn() => $client);
        $class = $mapping->mapper->getNamespace() . '\\' . $prefix . 'DataAccess';
        return [new $class($registry), $code];
    }
}
