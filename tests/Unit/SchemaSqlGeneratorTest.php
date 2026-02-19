<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Schema\SchemaSqlGenerator;
use PHPUnit\Framework\TestCase;

final class SchemaSqlGeneratorTest extends TestCase
{
    public function testGenerateIncludesRollbackAndManualZones(): void
    {
        $from = [
            'driver' => 'pgsql',
            'tables' => [
                'users' => [
                    'columns' => [
                        'id' => ['type' => 'int', 'nullable' => false, 'default' => null],
                        'name' => ['type' => 'text', 'nullable' => false, 'default' => null],
                    ],
                    'primaryKey' => ['id'],
                    'foreignKeys' => [],
                    'indexes' => [],
                ],
            ],
        ];
        $to = [
            'driver' => 'pgsql',
            'tables' => [
                'users' => [
                    'columns' => [
                        'id' => ['type' => 'int', 'nullable' => false, 'default' => null],
                        'full_name' => ['type' => 'text', 'nullable' => false, 'default' => null],
                    ],
                    'primaryKey' => ['id'],
                    'foreignKeys' => [],
                    'indexes' => [],
                ],
            ],
        ];

        $result = (new SchemaSqlGenerator())->generate($from, $to);

        $this->assertNotEmpty($result['statements']);
        $this->assertNotEmpty($result['rollback']);
        $this->assertNotEmpty($result['manual']);
        $this->assertIsArray($result['rollbackPolicy'] ?? null);
        $this->assertSame('manual-only', $result['rollbackPolicy']['mode'] ?? null);
        $this->assertNotEmpty($result['rollbackPolicy']['reasons'] ?? []);
        $this->assertFalse($result['idempotent']);
        $this->assertNotEmpty($result['idempotencyWarnings']);
        $this->assertContains(
            'ALTER TABLE "users" DROP COLUMN IF EXISTS "name"',
            $result['statements']
        );

        $risk = $result['risk'] ?? null;
        $this->assertIsArray($risk);
        $this->assertSame('manual', $risk['up']['overall'] ?? null);
        $this->assertSame('manual', $risk['down']['overall'] ?? null);
        $this->assertGreaterThanOrEqual(1, (int)($risk['up']['summary']['manual'] ?? 0));
        $this->assertGreaterThanOrEqual(1, (int)($risk['down']['summary']['manual'] ?? 0));
        $this->assertSame(count($result['statements']), count($risk['up']['steps'] ?? []));
        $this->assertSame(count($result['rollback']), count($risk['down']['steps'] ?? []));
    }

    public function testGenerateMarksIndexOnlyDiffAsRecheckRisk(): void
    {
        $from = [
            'driver' => 'pgsql',
            'tables' => [
                'users' => [
                    'columns' => [
                        'id' => ['type' => 'int', 'nullable' => false, 'default' => null],
                        'name' => ['type' => 'text', 'nullable' => false, 'default' => null],
                    ],
                    'primaryKey' => ['id'],
                    'foreignKeys' => [],
                    'indexes' => [],
                ],
            ],
        ];
        $to = [
            'driver' => 'pgsql',
            'tables' => [
                'users' => [
                    'columns' => [
                        'id' => ['type' => 'int', 'nullable' => false, 'default' => null],
                        'name' => ['type' => 'text', 'nullable' => false, 'default' => null],
                    ],
                    'primaryKey' => ['id'],
                    'foreignKeys' => [],
                    'indexes' => [
                        'idx_users_name' => [
                            'columns' => ['name'],
                            'unique' => false,
                        ],
                    ],
                ],
            ],
        ];

        $result = (new SchemaSqlGenerator())->generate($from, $to);

        $risk = $result['risk'] ?? null;
        $this->assertIsArray($risk);
        $this->assertSame('recheck', $risk['up']['overall'] ?? null);
        $this->assertSame('recheck', $risk['down']['overall'] ?? null);
        $this->assertGreaterThanOrEqual(1, (int)($risk['up']['summary']['recheck'] ?? 0));
        $this->assertGreaterThanOrEqual(1, (int)($risk['down']['summary']['recheck'] ?? 0));
        $this->assertSame(0, (int)($risk['up']['summary']['manual'] ?? -1));
        $this->assertSame(0, (int)($risk['down']['summary']['manual'] ?? -1));
    }

    public function testGenerateRejectsUnsafeColumnTypeFromSnapshot(): void
    {
        $from = [
            'driver' => 'pgsql',
            'tables' => [],
        ];
        $to = [
            'driver' => 'pgsql',
            'tables' => [
                'users' => [
                    'columns' => [
                        'id' => ['type' => 'integer) ; DROP TABLE secret; --', 'nullable' => false, 'default' => null],
                    ],
                    'primaryKey' => ['id'],
                    'foreignKeys' => [],
                    'indexes' => [],
                ],
            ],
        ];

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Unsafe column type');

        (new SchemaSqlGenerator())->generate($from, $to);
    }

    public function testGenerateRejectsUnsafeAlterColumnTypeFromSnapshot(): void
    {
        $from = [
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
        ];
        $to = [
            'driver' => 'pgsql',
            'tables' => [
                'users' => [
                    'columns' => [
                        'id' => ['type' => 'integer) ; DROP TABLE secret; --', 'nullable' => false, 'default' => null],
                    ],
                    'primaryKey' => ['id'],
                    'foreignKeys' => [],
                    'indexes' => [],
                ],
            ],
        ];

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Unsafe column type');

        (new SchemaSqlGenerator())->generate($from, $to);
    }

    public function testGenerateRejectsUnsafeForeignKeyActionFromSnapshot(): void
    {
        $from = [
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
        ];
        $to = [
            'driver' => 'pgsql',
            'tables' => [
                'projects' => [
                    'columns' => [
                        'id' => ['type' => 'int', 'nullable' => false, 'default' => null],
                        'user_id' => ['type' => 'int', 'nullable' => false, 'default' => null],
                    ],
                    'primaryKey' => ['id'],
                    'foreignKeys' => [
                        'fk_projects_users' => [
                            'columns' => ['user_id'],
                            'refTable' => 'users',
                            'refColumns' => ['id'],
                            'onDelete' => 'CASCADE; DROP TABLE secret; --',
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
        ];

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Unsafe foreign key ON DELETE');

        (new SchemaSqlGenerator())->generate($from, $to);
    }

    public function testGenerateRejectsColumnTypeUsingClauseFromSnapshot(): void
    {
        $from = [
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
        ];
        $to = [
            'driver' => 'pgsql',
            'tables' => [
                'users' => [
                    'columns' => [
                        'id' => ['type' => 'integer USING (coalesce(id, 0))', 'nullable' => false, 'default' => null],
                    ],
                    'primaryKey' => ['id'],
                    'foreignKeys' => [],
                    'indexes' => [],
                ],
            ],
        ];

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Unsafe column type');

        (new SchemaSqlGenerator())->generate($from, $to);
    }

    public function testGenerateAllowsMysqlEnumLiteralContainingUsingKeyword(): void
    {
        $from = [
            'driver' => 'mysql',
            'tables' => [],
        ];
        $to = [
            'driver' => 'mysql',
            'tables' => [
                'users' => [
                    'columns' => [
                        'status' => ['type' => "enum('using','active')", 'nullable' => false, 'default' => null],
                    ],
                    'primaryKey' => [],
                    'foreignKeys' => [],
                    'indexes' => [],
                ],
            ],
        ];

        $result = (new SchemaSqlGenerator())->generate($from, $to);

        $this->assertCount(1, $result['statements']);
        $this->assertStringContainsString("enum('using','active')", $result['statements'][0]);
    }

    public function testUnsafeSchemaFragmentMessageDoesNotLeakRawPayload(): void
    {
        $from = [
            'driver' => 'pgsql',
            'tables' => [],
        ];
        $to = [
            'driver' => 'pgsql',
            'tables' => [
                'users' => [
                    'columns' => [
                        'id' => ['type' => 'integer) ; DROP TABLE secret; --', 'nullable' => false, 'default' => null],
                    ],
                    'primaryKey' => ['id'],
                    'foreignKeys' => [],
                    'indexes' => [],
                ],
            ],
        ];

        try {
            (new SchemaSqlGenerator())->generate($from, $to);
            $this->fail('Expected RuntimeException was not thrown.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Unsafe column type', $e->getMessage());
            $this->assertStringNotContainsString('DROP TABLE secret', $e->getMessage());
            $this->assertStringNotContainsString(';', $e->getMessage());
        }
    }

    public function testGenerateRejectsPostgresDefaultWithTopLevelCommaFromSnapshot(): void
    {
        $from = [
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
        ];
        $to = [
            'driver' => 'pgsql',
            'tables' => [
                'users' => [
                    'columns' => [
                        'id' => ['type' => 'int', 'nullable' => false, 'default' => '0, DROP COLUMN audit_log'],
                    ],
                    'primaryKey' => ['id'],
                    'foreignKeys' => [],
                    'indexes' => [],
                ],
            ],
        ];

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Unsafe column default');

        (new SchemaSqlGenerator())->generate($from, $to);
    }

    public function testGenerateRejectsMysqlDefaultExpressionWithTopLevelCommaFromSnapshot(): void
    {
        $from = [
            'driver' => 'mysql',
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
        ];
        $to = [
            'driver' => 'mysql',
            'tables' => [
                'users' => [
                    'columns' => [
                        'id' => ['type' => 'int', 'nullable' => false, 'default' => '(0), DROP COLUMN profile_id'],
                    ],
                    'primaryKey' => ['id'],
                    'foreignKeys' => [],
                    'indexes' => [],
                ],
            ],
        ];

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Unsafe column default');

        (new SchemaSqlGenerator())->generate($from, $to);
    }

    public function testGenerateRejectsMysqlDefaultOnUpdateClauseFromSnapshot(): void
    {
        $from = [
            'driver' => 'mysql',
            'tables' => [
                'users' => [
                    'columns' => [
                        'updated_at' => ['type' => 'timestamp', 'nullable' => false, 'default' => null],
                    ],
                    'primaryKey' => [],
                    'foreignKeys' => [],
                    'indexes' => [],
                ],
            ],
        ];
        $to = [
            'driver' => 'mysql',
            'tables' => [
                'users' => [
                    'columns' => [
                        'updated_at' => [
                            'type' => 'timestamp',
                            'nullable' => false,
                            'default' => '(CURRENT_TIMESTAMP) ON UPDATE CURRENT_TIMESTAMP',
                        ],
                    ],
                    'primaryKey' => [],
                    'foreignKeys' => [],
                    'indexes' => [],
                ],
            ],
        ];

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Unsafe column default');

        (new SchemaSqlGenerator())->generate($from, $to);
    }

    public function testGenerateAllowsPostgresArrayDefaultWithCommaInsideBrackets(): void
    {
        $from = [
            'driver' => 'pgsql',
            'tables' => [
                'users' => [
                    'columns' => [
                        'tags' => ['type' => 'text[]', 'nullable' => false, 'default' => null],
                    ],
                    'primaryKey' => [],
                    'foreignKeys' => [],
                    'indexes' => [],
                ],
            ],
        ];
        $to = [
            'driver' => 'pgsql',
            'tables' => [
                'users' => [
                    'columns' => [
                        'tags' => ['type' => 'text[]', 'nullable' => false, 'default' => 'ARRAY[1,2]'],
                    ],
                    'primaryKey' => [],
                    'foreignKeys' => [],
                    'indexes' => [],
                ],
            ],
        ];

        $result = (new SchemaSqlGenerator())->generate($from, $to);

        $this->assertNotEmpty($result['statements']);
        $this->assertStringContainsString('SET DEFAULT ARRAY[1,2]', implode("\n", $result['statements']));
    }

    public function testGenerateRejectsColumnTypeWithTopLevelCommaFromSnapshot(): void
    {
        $from = [
            'driver' => 'pgsql',
            'tables' => [],
        ];
        $to = [
            'driver' => 'pgsql',
            'tables' => [
                'users' => [
                    'columns' => [
                        'id' => ['type' => 'int, DROP COLUMN shadow', 'nullable' => false, 'default' => null],
                    ],
                    'primaryKey' => ['id'],
                    'foreignKeys' => [],
                    'indexes' => [],
                ],
            ],
        ];

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Unsafe column type');

        (new SchemaSqlGenerator())->generate($from, $to);
    }

    public function testGenerateRejectsControlCharacterInTableIdentifierFromSnapshot(): void
    {
        $from = [
            'driver' => 'pgsql',
            'tables' => [],
        ];
        $to = [
            'driver' => 'pgsql',
            'tables' => [
                "users\narchive" => [
                    'columns' => [
                        'id' => ['type' => 'int', 'nullable' => false, 'default' => null],
                    ],
                    'primaryKey' => ['id'],
                    'foreignKeys' => [],
                    'indexes' => [],
                ],
            ],
        ];

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Unsafe identifier');

        (new SchemaSqlGenerator())->generate($from, $to);
    }

    public function testGenerateRejectsControlCharacterInColumnIdentifierFromSnapshot(): void
    {
        $from = [
            'driver' => 'pgsql',
            'tables' => [],
        ];
        $to = [
            'driver' => 'pgsql',
            'tables' => [
                'users' => [
                    'columns' => [
                        "id\tx" => ['type' => 'int', 'nullable' => false, 'default' => null],
                    ],
                    'primaryKey' => [],
                    'foreignKeys' => [],
                    'indexes' => [],
                ],
            ],
        ];

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Unsafe identifier');

        (new SchemaSqlGenerator())->generate($from, $to);
    }

    public function testGenerateRejectsEmptyIdentifierFromSnapshot(): void
    {
        $from = [
            'driver' => 'pgsql',
            'tables' => [],
        ];
        $to = [
            'driver' => 'pgsql',
            'tables' => [
                '' => [
                    'columns' => [
                        'id' => ['type' => 'int', 'nullable' => false, 'default' => null],
                    ],
                    'primaryKey' => [],
                    'foreignKeys' => [],
                    'indexes' => [],
                ],
            ],
        ];

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Unsafe identifier');

        (new SchemaSqlGenerator())->generate($from, $to);
    }
}
