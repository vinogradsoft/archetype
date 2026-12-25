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

    private function writeEmptySnapshot(string $driver = 'pgsql', string $schema = 'public'): string
    {
        $file = tempnam(sys_get_temp_dir(), 'schema_');
        file_put_contents($file, json_encode([
            'driver' => $driver,
            'schema' => $schema,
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
                toMapping: [self::mappingFixtureDir()],
                json: true,
            ));
            self::assertContains('+ table users', $result->diff['changes']);
        } finally {
            @unlink($from);
        }
    }

    /** @dataProvider snapshotDirections */
    public function testPlanAndSqlDiffUseTheSnapshotInBothDirections(
        string $driver,
        string $schema,
        string $quote,
        bool $addTables,
    ): void
    {
        $snapshot = $this->writeEmptySnapshot($driver, $schema);
        $planFile = tempnam(sys_get_temp_dir(), 'plan_');
        $mapping = self::mappingFixtureDir();
        $inputs = $addTables
            ? ['from' => $snapshot, 'toMapping' => [$mapping]]
            : ['fromMapping' => [$mapping], 'to' => $snapshot];
        try {
            $tool = new SchemaTool();
            $diff = $tool->execute(new SchemaOptions(...$inputs, action: 'diff', sql: true));
            $plan = $tool->execute(new SchemaOptions(...$inputs, action: 'plan', out: $planFile));
            $migration = $plan->plan['migration'];
            self::assertSame($driver, $migration['driver']);
            self::assertSame($schema, $migration['schema']);
            self::assertSame([$mapping], $migration['source'][$addTables ? 'toMapping' : 'fromMapping']);
            self::assertSame([], $migration['source'][$addTables ? 'fromMapping' : 'toMapping']);
            self::assertSame($driver, $diff->sqlDiff['driver']);
            self::assertSame($schema, $diff->sqlDiff['schema']);
            self::assertSame('manual-only', $migration['rollbackPolicy']['mode']);
            self::assertSame($diff->sqlDiff['up']['statements'], $migration['up']['statements']);
            self::assertSame($diff->sqlDiff['down']['statements'], $migration['down']['statements']);

            $create = $migration[$addTables ? 'up' : 'down']['statements'];
            $drop = $migration[$addTables ? 'down' : 'up']['statements'];
            self::assertSame(str_replace('"', $quote, [
                'CREATE INDEX "idx_comments_post_id" ON "comments" ("post_id")',
                'CREATE INDEX "idx_users_status_email" ON "users" ("status", "email")',
                'CREATE UNIQUE INDEX "uidx_users_email" ON "users" ("email")',
            ]), array_slice($create, 3));
            self::assertCount(3, $drop);
            foreach (['comments', 'posts', 'users'] as $i => $table) {
                $name = $quote . $table . $quote;
                self::assertStringStartsWith("CREATE TABLE IF NOT EXISTS {$name} (", $create[$i]);
                self::assertSame("DROP TABLE IF EXISTS {$name}", $drop[$i]);
            }
            $verified = $tool->execute(new SchemaOptions(...$inputs, action: 'plan', out: $planFile, verify: true));
            self::assertTrue($verified->planInfo['verified']);
            self::assertSame($migration['checksum'], $verified->planInfo['expectedChecksum']);
        } finally {
            unlink($snapshot);
            unlink($planFile);
        }
    }

    public static function snapshotDirections(): iterable
    {
        yield 'PostgreSQL to XML' => ['pgsql', 'weather', '"', true];
        yield 'XML to PostgreSQL' => ['pgsql', 'weather', '"', false];
        yield 'MySQL to XML' => ['mysql', 'stations', '`', true];
        yield 'XML to MySQL' => ['mysql', 'stations', '`', false];
    }

    public function testVerifyRejectsAChangedSchemaEvenWithIdenticalSql(): void
    {
        $snapshot = $this->writeEmptySnapshot('pgsql', 'weather');
        $out = tempnam(sys_get_temp_dir(), 'plan_');
        $input = ['action' => 'plan', 'from' => $snapshot, 'toMapping' => [self::mappingFixtureDir()], 'out' => $out];
        try {
            $tool = new SchemaTool();
            $tool->execute(new SchemaOptions(...$input));
            $this->expectException(ToolException::class);
            $this->expectExceptionMessage('Plan mismatch');
            $tool->execute(new SchemaOptions(...$input, schema: 'other', verify: true));
        } finally {
            unlink($snapshot);
            unlink($out);
        }
    }

    public function testTwoMappingsCanBeComparedWithoutADriver(): void
    {
        $empty = self::noSchemaFixtureDir();
        try {
            $tool = new SchemaTool();
            $inputs = ['fromMapping' => [$empty], 'toMapping' => [self::mappingFixtureDir()]];
            $result = $tool->execute(new SchemaOptions(...$inputs, action: 'diff'));
            self::assertContains('+ table users', $result->diff['changes']);
            self::assertNull($result->sqlDiff);

            $sql = $tool->execute(new SchemaOptions(...$inputs, action: 'diff', sql: true, db: 'pg'));
            self::assertSame('pgsql', $sql->sqlDiff['driver']);
            self::assertContains('DROP TABLE IF EXISTS "users"', $sql->sqlDiff['down']['statements']);
            self::assertCount(6, $sql->sqlDiff['up']['statements']);
        } finally {
            unlink($empty . '/no-meta.xml');
            rmdir($empty);
        }
    }

    /** @dataProvider mappingDrivers */
    public function testExplicitDriverAllowsAnEmptyPlanForEqualMappings(string $db, string $driver): void
    {
        $dir = self::mappingFixtureDir();
        $result = (new SchemaTool())->execute(new SchemaOptions(
            action: 'plan', db: $db, schema: 'weather', fromMapping: [$dir], toMapping: [$dir], json: true,
        ));
        $migration = $result->plan['migration'];
        self::assertSame($driver, $migration['driver']);
        self::assertSame('weather', $migration['schema']);
        self::assertSame([], $migration['up']['statements']);
        self::assertSame([], $migration['down']['statements']);
        self::assertSame([], $result->sqlDiff['up']['manual']);
        self::assertSame(['mode' => 'auto', 'reasons' => []], $migration['rollbackPolicy']);
    }

    public static function mappingDrivers(): iterable
    {
        yield ['pg', 'pgsql'];
        yield ['mysql', 'mysql'];
    }

    /** @dataProvider missingDriverActions */
    public function testTwoMappingsNeedAnExplicitDriverForSql(string $action): void
    {
        $dir = self::mappingFixtureDir();
        try {
            (new SchemaTool())->execute(new SchemaOptions(
                action: $action, fromMapping: [$dir], toMapping: [$dir], sql: $action === 'diff', json: true,
            ));
            self::fail('SQL generation succeeded without a driver.');
        } catch (ToolException $error) {
            self::assertSame(ToolException::EXIT_INVALID_INPUT, $error->exitCode());
            self::assertStringContainsString('--db', $error->getMessage());
        }
    }

    public static function missingDriverActions(): iterable
    {
        yield ['plan'];
        yield ['diff'];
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
            fromMapping: ['/some/dir'],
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
            toMapping: ['/some/dir'],
        ));
    }

    /** @dataProvider actionsWithoutMappings */
    public function testUnsupportedActionsRejectMappingInputBeforeConnecting(string $action): void
    {
        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('Mapping input is supported only for diff and plan');
        $tool = new SchemaTool(sys_get_temp_dir());
        $tool->execute(new SchemaOptions(
            action: $action,
            from: '/some/file.json',
            toMapping: [self::mappingFixtureDir()],
        ));
    }

    public static function actionsWithoutMappings(): iterable
    {
        yield ['apply'];
        yield ['export'];
        yield ['status'];
    }

    public function testVerifyChainCannotSilentlyIgnoreMappingInputs(): void
    {
        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('Cannot combine --verify-chain with mapping input');
        (new SchemaTool())->execute(new SchemaOptions(
            action: 'plan', verifyChain: '/some/plans', fromMapping: [self::mappingFixtureDir()],
        ));
    }

    public function testNonexistentMappingPathFails(): void
    {
        $from = $this->writeEmptySnapshot();
        try {
            $this->expectException(ToolException::class);
            $this->expectExceptionMessage('Input path not found: /nonexistent/dir/xyz');
            $tool = new SchemaTool(sys_get_temp_dir());
            $tool->execute(new SchemaOptions(
                action: 'diff',
                from: $from,
                toMapping: ['/nonexistent/dir/xyz'],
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
                toMapping: [$dir],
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
