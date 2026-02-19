<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Tool\SchemaOptions;
use Archetype\Tool\SchemaTool;
use Archetype\Tool\ToolException;
use PHPUnit\Framework\TestCase;

final class SchemaToolLifecycleTest extends TestCase
{
    public function testManualStrictFailsForRenameCandidate(): void
    {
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

        $tool = new SchemaTool(dirname(__DIR__, 2));

        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('Manual migration zones detected');

        $tool->execute(new SchemaOptions(
            action: 'diff',
            from: $fromFile,
            to: $toFile,
            sql: true,
            manualStrict: true
        ));
    }

    public function testIdempotentStrictFailsForNonIdempotentDiff(): void
    {
        $fromFile = $this->writeSnapshot([
            'driver' => 'pgsql',
            'tables' => [
                'users' => [
                    'columns' => [
                        'id' => ['type' => 'int', 'nullable' => false, 'default' => null],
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
                        'email' => ['type' => 'text', 'nullable' => true, 'default' => null],
                    ],
                    'primaryKey' => ['id'],
                    'foreignKeys' => [],
                    'indexes' => [],
                ],
            ],
        ]);

        $tool = new SchemaTool(dirname(__DIR__, 2));

        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('Non-idempotent SQL diff');

        $tool->execute(new SchemaOptions(
            action: 'diff',
            from: $fromFile,
            to: $toFile,
            sql: true,
            idempotentStrict: true
        ));
    }

    /**
     * @param array<string,mixed> $snapshot
     */
    private function writeSnapshot(array $snapshot): string
    {
        $file = tempnam(sys_get_temp_dir(), 'schema_');
        if ($file === false) {
            $this->fail('Failed to create temp file');
        }
        if (file_put_contents($file, (string)json_encode($snapshot)) === false) {
            $this->fail('Failed to write snapshot file');
        }
        return $file;
    }
}
