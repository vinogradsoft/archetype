<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Tool\SchemaOptions;
use Archetype\Tool\SchemaTool;
use Archetype\Tool\ToolException;
use PHPUnit\Framework\TestCase;

final class SchemaToolJsonInputLimitTest extends TestCase
{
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
        $file = tempnam(sys_get_temp_dir(), 'schema_json_limit_');
        if ($file === false) {
            self::fail('Failed to create temp file');
        }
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
