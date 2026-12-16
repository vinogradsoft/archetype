<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Schema\SchemaSqlGenerator;
use PHPUnit\Framework\TestCase;

/** @group security */
final class SchemaSqlGeneratorIdentifierGuardFuzzTest extends TestCase
{
    public function testTableIdentifierGuardRejectsEmptyAndControlChars(): void
    {
        foreach ($this->invalidIdentifierSamples() as $label => $name) {
            $this->assertRejectsUnsafeIdentifier(
                fn (): array => (new SchemaSqlGenerator())->generate(
                    ['driver' => 'pgsql', 'tables' => []],
                    [
                        'driver' => 'pgsql',
                        'tables' => [
                            $name => [
                                'columns' => [
                                    'id' => ['type' => 'int', 'nullable' => false, 'default' => null],
                                ],
                                'primaryKey' => ['id'],
                                'foreignKeys' => [],
                                'indexes' => [],
                            ],
                        ],
                    ]
                ),
                "table:{$label}"
            );
        }
    }

    public function testColumnIdentifierGuardRejectsEmptyAndControlChars(): void
    {
        foreach ($this->invalidIdentifierSamples() as $label => $name) {
            $this->assertRejectsUnsafeIdentifier(
                fn (): array => (new SchemaSqlGenerator())->generate(
                    ['driver' => 'pgsql', 'tables' => []],
                    [
                        'driver' => 'pgsql',
                        'tables' => [
                            'users' => [
                                'columns' => [
                                    $name => ['type' => 'int', 'nullable' => false, 'default' => null],
                                ],
                                'primaryKey' => [],
                                'foreignKeys' => [],
                                'indexes' => [],
                            ],
                        ],
                    ]
                ),
                "column:{$label}"
            );
        }
    }

    public function testIndexIdentifierGuardRejectsEmptyAndControlChars(): void
    {
        foreach ($this->invalidIdentifierSamples() as $label => $name) {
            $this->assertRejectsUnsafeIdentifier(
                fn (): array => (new SchemaSqlGenerator())->generate(
                    [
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
                    ],
                    [
                        'driver' => 'pgsql',
                        'tables' => [
                            'users' => [
                                'columns' => [
                                    'id' => ['type' => 'int', 'nullable' => false, 'default' => null],
                                ],
                                'primaryKey' => ['id'],
                                'foreignKeys' => [],
                                'indexes' => [
                                    $name => [
                                        'columns' => ['id'],
                                        'unique' => false,
                                    ],
                                ],
                            ],
                        ],
                    ]
                ),
                "index:{$label}"
            );
        }
    }

    public function testForeignKeyIdentifierGuardRejectsEmptyAndControlChars(): void
    {
        foreach ($this->invalidIdentifierSamples() as $label => $name) {
            $this->assertRejectsUnsafeIdentifier(
                fn (): array => (new SchemaSqlGenerator())->generate(
                    [
                        'driver' => 'pgsql',
                        'tables' => [
                            'projects' => [
                                'columns' => [
                                    'id' => ['type' => 'int', 'nullable' => false, 'default' => null],
                                    'user_id' => ['type' => 'int', 'nullable' => false, 'default' => null],
                                ],
                                'primaryKey' => ['id'],
                                'foreignKeys' => [],
                                'indexes' => [],
                            ],
                            'users' => [
                                'columns' => [
                                    'id' => ['type' => 'int', 'nullable' => false, 'default' => null],
                                ],
                                'primaryKey' => ['id'],
                                'foreignKeys' => [],
                                'indexes' => [],
                            ],
                        ],
                    ],
                    [
                        'driver' => 'pgsql',
                        'tables' => [
                            'projects' => [
                                'columns' => [
                                    'id' => ['type' => 'int', 'nullable' => false, 'default' => null],
                                    'user_id' => ['type' => 'int', 'nullable' => false, 'default' => null],
                                ],
                                'primaryKey' => ['id'],
                                'foreignKeys' => [
                                    $name => [
                                        'columns' => ['user_id'],
                                        'refTable' => 'users',
                                        'refColumns' => ['id'],
                                        'onDelete' => 'CASCADE',
                                    ],
                                ],
                                'indexes' => [],
                            ],
                            'users' => [
                                'columns' => [
                                    'id' => ['type' => 'int', 'nullable' => false, 'default' => null],
                                ],
                                'primaryKey' => ['id'],
                                'foreignKeys' => [],
                                'indexes' => [],
                            ],
                        ],
                    ]
                ),
                "fk:{$label}"
            );
        }
    }

    /**
     * @return array<string,string>
     */
    private function invalidIdentifierSamples(): array
    {
        $samples = ['empty' => ''];
        for ($code = 0; $code <= 31; $code++) {
            $samples[sprintf('ctrl_0x%02X', $code)] = 'a' . chr($code) . 'b';
        }
        $samples['ctrl_0x7F'] = 'a' . chr(127) . 'b';

        return $samples;
    }

    /**
     * @param callable():array<string,mixed> $run
     */
    private function assertRejectsUnsafeIdentifier(callable $run, string $label): void
    {
        try {
            $run();
            $this->fail('Expected RuntimeException for identifier sample: ' . $label);
        } catch (\RuntimeException $e) {
            $this->assertSame(
                'Unsafe identifier in schema snapshot',
                $e->getMessage(),
                'Unexpected exception message for sample: ' . $label
            );
        }
    }
}
