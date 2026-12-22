<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use PHPUnit\Framework\TestCase;
use Test\Support\ProjectRoot;

interface OwnerMutations
{
    public function attach(int $id): int;
    public function remove(RecordOwner $owner): int;
    public function byChild(RecordChild $child): int;
    public function byTenant(int $tenant): int;
}

interface SharedIdMutations
{
    public function attach(RecordOwner $owner, RecordChild $child): int;
    public function remove(int $id): int;
}

final class CodegenOrphanRemovalByOwnerTest extends TestCase
{
    public static function ownerArguments(): iterable
    {
        yield 'owner field' => ['remove', '#{owner.id}', null];
        yield 'implicit owner' => ['remove', '#{id}', null];
        yield 'owner column' => ['remove', '#{owner_ref}', null, true];
        yield 'unmapped column' => ['remove', '#{owner_ref}', "unsupported parameter 'owner_ref'"];
        yield 'child' => ['byChild', '#{child.id}', "must not use child parameter 'child'"];
        yield 'missing property' => ['remove', '#{owner.typo}', "unknown owner property 'typo'"];
        yield 'unknown scalar' => ['byTenant', '#{tenant}', "unsupported parameter 'tenant'"];
        yield 'missing member' => ['remove', '<if test="owner != null">1</if>', "must use owner property for 'owner'"];
        yield 'nested column' => ['remove', '#{owner.owner_ref}', "unknown owner property 'owner_ref'", true];
    }

    /** @dataProvider ownerArguments */
    public function testBothOwnerOperationsAcceptOnlyOwnerArguments(
        string $method, string $expression, ?string $reason, bool $withWriteMap = false,
    ): void {
        foreach (['orphanRemovalByOwner', 'unlinkByOwner'] as $operation) {
            $xml = $this->ownerMapping($operation, $method, $expression, $withWriteMap);
            try {
                (new MappingCompiler())->validateXml($xml);
                self::assertNull($reason);
            } catch (MappingException $error) {
                self::assertNotNull($reason, $error->getMessage());
                self::assertStringContainsString("{$operation} statement '{$method}'", $error->description);
                self::assertStringContainsString($reason, $error->description);
                self::assertSame($method, $error->statementId);
                self::assertSame(9, $error->xmlLine);
            }
        }
    }

    public function testUnlinkAssociationAlsoAcceptsUpdateButOrphanRemovalRequiresDelete(): void
    {
        $compiler = new MappingCompiler();
        $unlink = $this->ownerMapping('unlinkByOwner', 'remove', '#{owner.id}', kind: 'update');
        $compiler->validateXml($unlink);
        $compiler->validateXml(str_replace('<collection ', '<association ', $unlink));
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage("orphanRemovalByOwner statement 'remove' must reference a <delete>");
        $compiler->validateXml($this->ownerMapping('orphanRemovalByOwner', 'remove', '#{owner.id}', kind: 'update'));
    }

    public function testUnlinkByOwnerCanUseTheOwnerIdEvenIfTheChildHasAnId(): void
    {
        $xml = str_replace(
            [OwnerMutations::class, 'VALUES (#{id})'],
            [SharedIdMutations::class, 'VALUES (#{owner.id}, #{child.id})'],
            $this->ownerMapping('unlinkByOwner', 'remove', '#{id}'),
        );
        $compiler = new MappingCompiler();
        $compiler->validateXml($xml);
        $plan = $compiler->compileXml($xml)->writes->operations['Owner']->relations->updateAfter[0]->operation;
        self::assertFalse($plan->needsChild);
        self::assertSame(['id' => ['child' => false, 'property' => 'id']], $plan->arguments);
    }

    public function testMalformedPathsAreRejectedBeforeOwnerBinding(): void
    {
        foreach (['orphanRemovalByOwner', 'unlinkByOwner'] as $operation) {
            foreach (['#{}' => 'placeholder', '#{owner.id.part}' => 'too deep'] as $expression => $reason) {
                try {
                    (new MappingCompiler())->validateXml($this->ownerMapping($operation, 'remove', $expression));
                    self::fail("Accepted {$expression} for {$operation}");
                } catch (MappingException $error) {
                    self::assertStringContainsString($reason, $error->description);
                    self::assertSame('remove', $error->statementId);
                    self::assertSame(9, $error->xmlLine);
                }
            }
        }
    }

    private function ownerMapping(
        string $operation, string $method, string $expression, bool $withWriteMap = false, string $kind = 'delete',
    ): string {
        $options = $operation === 'unlinkByOwner' ? 'ownership="link" link="attach"' : 'ownership="owned" orphanRemoval="true"';
        $write = $withWriteMap ? 'writeMap="OwnerWrite"' : '';
        $sql = $kind === 'update' ? 'UPDATE records SET active = 0' : 'DELETE FROM records';
        return <<<XML
            <mapper namespace="App\Records" interface="Test\Unit\OwnerMutations">
              <resultMap id="Child" type="Test\Unit\RecordChild"><id property="id" column="child_id"/></resultMap>
              <resultMap id="Owner" type="Test\Unit\RecordOwner">
                <id property="id" column="owner_id"/>
                <collection property="children" resultMap="Child" {$options} {$operation}="{$method}"/>
              </resultMap>
              <writeMap id="OwnerWrite" type="\\Test\Unit\RecordOwner"><field property="id" column="owner_ref"/></writeMap>
              <insert id="attach">INSERT INTO records VALUES (#{id})</insert>
              <{$kind} id="{$method}" {$write}>{$sql} WHERE owner_ref = {$expression}</{$kind}>
            </mapper>
            XML;
    }

    public function testOrphanRemovalByOwnerRejectsChildParams(): void
    {
        $parser = new MappingCompiler();
        $path = ProjectRoot::path('tests/fixtures/xml/ownership/orphan-removal-by-owner-invalid.xml');

        $this->assertFileExists($path);
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('orphanRemovalByOwner statement');

        $parser->validateFile($path);
    }

    public function testOrphanRemovalByOwnerRejectsUnsupportedScalarParam(): void
    {
        $parser = new MappingCompiler();
        $path = ProjectRoot::path('tests/fixtures/xml/ownership/orphan-removal-by-owner-unsupported-param.xml');

        $this->assertFileExists($path);
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage("unsupported parameter 'tenantId'");

        $parser->validateFile($path);
    }
}
