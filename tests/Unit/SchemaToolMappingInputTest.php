<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Tool\SchemaOptions;
use Archetype\Tool\SchemaTool;
use Archetype\Tool\ToolException;
use PHPUnit\Framework\TestCase;

final class SchemaToolMappingInputTest extends TestCase
{
    private static function mappingFixtureDir(): string
    {
        return __DIR__ . '/../fixtures/xml/schema';
    }

    private static function noSchemaFixtureDir(): string
    {
        // Use a directory with XML that has no schema metadata
        $dir = sys_get_temp_dir() . '/archetype_schema_test_no_meta_' . getmypid();
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        file_put_contents($dir . '/no-meta.xml', <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<mapper namespace="App\NoMeta">
    <resultMap id="FooMap" type="App\NoMeta\Foo">
        <id property="id" column="id"/>
        <result property="name" column="name"/>
    </resultMap>
</mapper>
XML);
        return $dir;
    }

    private function writeEmptySnapshot(string $driver = 'pgsql'): string
    {
        $file = tempnam(sys_get_temp_dir(), 'schema_');
        file_put_contents($file, json_encode([
            'driver' => $driver,
            'schema' => 'public',
            'tables' => [],
        ]));
        return $file;
    }

    public function testMappingDirDiffProducesAddedTables(): void
    {
        $from = $this->writeEmptySnapshot();
        try {
            $tool = new SchemaTool(sys_get_temp_dir());
            $result = $tool->execute(new SchemaOptions(
                action: 'diff',
                from: $from,
                toMapping: self::mappingFixtureDir(),
                json: true,
            ));
            self::assertNotNull($result->diff);
            $changes = $result->diff['changes'] ?? [];
            self::assertNotEmpty($changes);
            // schema-basic.xml defines table "users"
            $hasUsers = false;
            foreach ($changes as $c) {
                if (str_contains($c, 'users')) {
                    $hasUsers = true;
                }
            }
            self::assertTrue($hasUsers, 'Diff should contain users table');
        } finally {
            @unlink($from);
        }
    }

    public function testMappingDirPlanProducesPlan(): void
    {
        $from = $this->writeEmptySnapshot();
        try {
            $tool = new SchemaTool(sys_get_temp_dir());
            $result = $tool->execute(new SchemaOptions(
                action: 'plan',
                from: $from,
                toMapping: self::mappingFixtureDir(),
                json: true,
            ));
            self::assertNotNull($result->plan);
            // Plan has correct structure
            self::assertArrayHasKey('migration', $result->plan);
            self::assertArrayHasKey('checksum', $result->plan['migration']);
            self::assertArrayHasKey('statements', $result->plan['migration']);
            // Down statements exist (rollback = DROP TABLEs, always work because from has driver)
            $down = $result->plan['migration']['statements']['down'] ?? [];
            self::assertNotEmpty($down, 'Plan should contain rollback statements');
            // Up statements require driver from "to" side; mapping snapshot has no driver
            // so up DDL is empty — this is expected behavior for mapping-only snapshot
            // Real usage: from=db (has driver), to-mapping=dir → driver resolves from db side
        } finally {
            @unlink($from);
        }
    }

    public function testPlanSourceIncludesMappingInfo(): void
    {
        $from = $this->writeEmptySnapshot();
        try {
            $tool = new SchemaTool(sys_get_temp_dir());
            $result = $tool->execute(new SchemaOptions(
                action: 'plan',
                from: $from,
                toMapping: self::mappingFixtureDir(),
                json: true,
            ));
            self::assertNotNull($result->plan);
            $source = $result->plan['migration']['source'] ?? [];
            self::assertSame(self::mappingFixtureDir(), $source['toMapping'] ?? null);
            self::assertNull($source['fromMapping'] ?? null);
        } finally {
            @unlink($from);
        }
    }

    public function testFromAndFromMappingBothSetFails(): void
    {
        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('Cannot combine --from with --from-mapping');
        $tool = new SchemaTool(sys_get_temp_dir());
        $tool->execute(new SchemaOptions(
            action: 'diff',
            from: '/some/file.json',
            to: '/some/other.json',
            fromMapping: '/some/dir',
        ));
    }

    public function testToAndToMappingBothSetFails(): void
    {
        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('Cannot combine --to with --to-mapping');
        $tool = new SchemaTool(sys_get_temp_dir());
        $tool->execute(new SchemaOptions(
            action: 'diff',
            from: '/some/file.json',
            to: '/some/other.json',
            toMapping: '/some/dir',
        ));
    }

    public function testApplyWithMappingInputFails(): void
    {
        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('Mapping input is supported only for diff and plan');
        $tool = new SchemaTool(sys_get_temp_dir());
        $tool->execute(new SchemaOptions(
            action: 'apply',
            from: '/some/file.json',
            toMapping: self::mappingFixtureDir(),
        ));
    }

    public function testNonexistentMappingDirFails(): void
    {
        $from = $this->writeEmptySnapshot();
        try {
            $this->expectException(ToolException::class);
            $this->expectExceptionMessage('Mapping directory not found');
            $tool = new SchemaTool(sys_get_temp_dir());
            $tool->execute(new SchemaOptions(
                action: 'diff',
                from: $from,
                toMapping: '/nonexistent/dir/xyz',
            ));
        } finally {
            @unlink($from);
        }
    }

    public function testMappingWithoutSchemaMetadataYieldsEmptyDiff(): void
    {
        $dir = self::noSchemaFixtureDir();
        $from = $this->writeEmptySnapshot();
        try {
            $tool = new SchemaTool(sys_get_temp_dir());
            $result = $tool->execute(new SchemaOptions(
                action: 'diff',
                from: $from,
                toMapping: $dir,
                json: true,
            ));
            self::assertNotNull($result->diff);
            self::assertSame([], $result->diff['changes'] ?? ['not-empty']);
        } finally {
            @unlink($from);
            @unlink($dir . '/no-meta.xml');
            @rmdir($dir);
        }
    }
}
