<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Tool\SchemaOptions;
use Archetype\Tool\SchemaTool;
use Archetype\Tool\ToolException;
use PHPUnit\Framework\TestCase;

/** @group security */
final class SchemaToolJsonInputTest extends TestCase
{
    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $path) {
            unlink($path);
        }
        parent::tearDown();
    }

    public function testExplicitlyEmptySchemaCanDescribeTableRemoval(): void
    {
        $from = $this->writeFile('{"driver":"pgsql","tables":{"items":{"columns":{"id":{"type":"int","nullable":false}}}}}');
        $to = $this->writeFile('{"driver":"pgsql","tables":{}}');
        $result = (new SchemaTool())->execute(new SchemaOptions(action: 'diff', from: $from, to: $to));

        self::assertSame(['- table items'], $result->diff['changes']);
    }

    /** @dataProvider invalidSnapshotProvider */
    public function testMalformedSnapshotCannotGenerateMigration(string $json, string $key): void
    {
        $from = $this->writeFile('{"driver":"pgsql","tables":{"items":{"columns":{"id":{"type":"int","nullable":false}}}}}');
        $to = $this->writeFile($json);

        try {
            (new SchemaTool())->execute(new SchemaOptions(action: 'diff', from: $from, to: $to, sql: true));
            self::fail('An incomplete snapshot must not produce SQL.');
        } catch (ToolException $error) {
            self::assertSame(ToolException::EXIT_INVALID_INPUT, $error->exitCode());
            self::assertStringContainsString($key, $error->getMessage());
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function invalidSnapshotProvider(): iterable
    {
        yield 'missing tables' => ['{"driver":"pgsql"}', 'tables'];
        yield 'null tables' => ['{"tables":null}', 'tables'];
        yield 'invalid driver' => ['{"driver":false,"tables":{}}', 'driver'];
        yield 'absent columns' => ['{"tables":{"items":{}}}', 'tables.items'];
        yield 'invalid type' => ['{"tables":{"items":{"columns":{"id":{"type":[],"nullable":false}}}}}', 'columns.id'];
        yield 'invalid nullability' => ['{"tables":{"items":{"columns":{"id":{"type":"int","nullable":"true"}}}}}', 'columns.id'];
        yield 'invalid primary key' => ['{"tables":{"items":{"columns":{},"primaryKey":[null]}}}', 'primaryKey'];
        yield 'invalid index' => ['{"tables":{"items":{"columns":{},"indexes":{"idx":{"columns":["x"],"unique":1}}}}}', 'idx.unique'];
        yield 'invalid foreign key' => ['{"tables":{"items":{"columns":{},"foreignKeys":{"fk":{"columns":["x"]}}}}}', 'fk.refTable'];
    }

    public function testSnapshotJsonSizeLimitRejectsLargeInputBeforeDecode(): void
    {
        $this->withEnv('ARCHETYPE_SCHEMA_MAX_JSON_BYTES', '100', function (): void {
            $fromFile = $this->writeFile('{"driver":"pgsql","tables":{},"pad":"' . str_repeat('x', 200) . '"}');
            $toFile = $this->writeSnapshot([
                'driver' => 'pgsql',
                'tables' => [],
            ]);

            $tool = new SchemaTool(dirname(__DIR__, 2));

            try {
                $tool->execute(new SchemaOptions(
                    action: 'diff',
                    from: $fromFile,
                    to: $toFile,
                ));
                self::fail('Expected ToolException was not thrown');
            } catch (ToolException $e) {
                self::assertSame(ToolException::EXIT_INVALID_INPUT, $e->exitCode());
                self::assertStringContainsString('Snapshot JSON is too large', $e->getMessage());
            }
        });
    }

    public function testManualApprovalPlanJsonSizeLimitRejectsLargeInput(): void
    {
        $this->withEnv('ARCHETYPE_SCHEMA_MAX_JSON_BYTES', '4096', function (): void {
            $fromFile = $this->writeSnapshot([
                'driver' => 'pgsql',
                'tables' => [
                    'users' => [
                        'columns' => [
                            'id' => ['type' => 'int', 'nullable' => false, 'default' => null],
                            'name' => ['type' => 'text', 'nullable' => true, 'default' => null],
                        ],
                        'primaryKey' => ['id'],
                        'foreignKeys' => [],
                        'indexes' => [],
                    ],
                ],
            ]);
            $toFile = $this->writeSnapshot([
                'driver' => 'pgsql',
                'tables' => [
                    'users' => [
                        'columns' => [
                            'id' => ['type' => 'int', 'nullable' => false, 'default' => null],
                            'full_name' => ['type' => 'text', 'nullable' => true, 'default' => null],
                        ],
                        'primaryKey' => ['id'],
                        'foreignKeys' => [],
                        'indexes' => [],
                    ],
                ],
            ]);

            $planFile = $this->writeFile(str_repeat('x', 8192));

            $tool = new SchemaTool(dirname(__DIR__, 2));

            try {
                $tool->execute(new SchemaOptions(
                    action: 'apply',
                    from: $fromFile,
                    to: $toFile,
                    dryRun: true,
                    failOnUnapprovedManual: true,
                    manualApprovalPlan: $planFile,
                ));
                self::fail('Expected ToolException was not thrown');
            } catch (ToolException $e) {
                self::assertSame(ToolException::EXIT_APPROVAL_BLOCK, $e->exitCode());
                self::assertStringContainsString('Plan JSON is too large', $e->getMessage());
            }
        });
    }

    /**
     * @param array<string,mixed> $snapshot
     */
    private function writeSnapshot(array $snapshot): string
    {
        return $this->writeFile((string)json_encode($snapshot));
    }

    private function writeFile(string $content): string
    {
        $file = tempnam(sys_get_temp_dir(), 'schema_json_');
        if ($file === false) {
            self::fail('Failed to create temp file');
        }
        $this->files[] = $file;
        if (file_put_contents($file, $content) === false) {
            self::fail('Failed to write temp file');
        }
        return $file;
    }

    /**
     * @param callable():void $fn
     */
    private function withEnv(string $name, string $value, callable $fn): void
    {
        $prev = getenv($name);
        putenv($name . '=' . $value);
        try {
            $fn();
        } finally {
            if ($prev === false) {
                // Unset
                putenv($name);
            } else {
                putenv($name . '=' . $prev);
            }
        }
    }
}
