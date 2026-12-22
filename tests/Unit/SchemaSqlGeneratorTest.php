<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Schema\SchemaDiffer;
use Archetype\Schema\SchemaSqlGenerator;
use PHPUnit\Framework\TestCase;

final class SchemaSqlGeneratorTest extends TestCase
{
    public function testEmptyMetadataInOneSnapshotPreservesKnownDriverAndSchema(): void
    {
        $known = ['driver' => 'pgsql', 'schema' => 'weather', 'tables' => []];
        $unknown = [
            'driver' => '',
            'schema' => '',
            'tables' => ['notes' => ['columns' => ['id' => ['type' => 'integer', 'nullable' => false]]]],
        ];

        $generator = new SchemaSqlGenerator();
        $up = $generator->generate($known, $unknown);
        $down = $generator->generate($unknown, $known);
        self::assertSame(['CREATE TABLE IF NOT EXISTS "notes" ("id" integer NOT NULL)'], $up['statements']);
        self::assertSame(['DROP TABLE IF EXISTS "notes"'], $up['rollback']);
        self::assertSame($up['statements'], $down['rollback']);
        self::assertSame($up['rollback'], $down['statements']);
        foreach ([$up, $down] as $sql) {
            self::assertSame('pgsql', $sql['driver']);
            self::assertSame('weather', $sql['schema']);
            self::assertSame($sql['statements'], array_column($sql['risk']['up']['steps'], 'statement'));
            self::assertSame($sql['rollback'], array_column($sql['risk']['down']['steps'], 'statement'));
        }
    }

    public function testSchemaDefaultsToTargetUnlessExplicitlyOverridden(): void
    {
        $from = ['driver' => 'mysql', 'schema' => 'before', 'tables' => []];
        $to = ['schema' => 'after', 'tables' => []];
        $generator = new SchemaSqlGenerator();
        self::assertSame('after', $generator->generate($from, $to)['schema']);
        self::assertSame('weather', $generator->generate($from, $to, schema: 'weather')['schema']);
    }

    /** @dataProvider integerTypes */
    public function testColumnTypeComparisonAgreesWithBothSqlDirections(string $driver, string $type, bool $same): void
    {
        $table = static fn(string $type): array => ['notes' => ['columns' => ['id' => ['type' => $type, 'nullable' => false]]]];
        $from = ['driver' => $driver, 'tables' => $table($type)];
        $to = ['tables' => $table('integer')];
        $differ = new SchemaDiffer();
        $generator = new SchemaSqlGenerator();
        $diff = $differ->diff($from, $to);
        [$sql, $changes] = $generator->generateWithChanges($from, $to);
        self::assertSame($diff, $differ->describe($changes));
        self::assertSame($sql, $generator->generate($from, $to));
        self::assertSame($same, $diff['changes'] === []);
        self::assertSame($same, $sql['statements'] === []);
        self::assertSame($same, $sql['rollback'] === []);
    }

    public static function integerTypes(): iterable
    {
        yield 'MySQL int' => ['mysql', 'int', true];
        yield 'MariaDB default integer display width' => ['mysql', 'int(11)', true];
        yield 'PostgreSQL int alias' => ['pgsql', 'INT', true];
        yield 'PostgreSQL has no integer display width' => ['pgsql', 'int(11)', false];
        yield 'unsigned' => ['mysql', 'int unsigned', false];
        yield 'bigger range' => ['mysql', 'bigint', false];
        yield 'smaller range' => ['pgsql', 'smallint', false];
    }

    public function testMySqlOnlyDropsAnExistingPrimaryKey(): void
    {
        $columns = [
            'id' => ['type' => 'integer', 'nullable' => false],
            'station_id' => ['type' => 'integer', 'nullable' => false],
        ];
        $snapshot = static fn(array $key): array => [
            'driver' => 'mysql',
            'tables' => ['notes' => ['columns' => $columns, 'primaryKey' => $key]],
        ];
        $generator = new SchemaSqlGenerator();
        $add = $generator->generate($snapshot([]), $snapshot(['id']));
        self::assertSame(['ALTER TABLE `notes` ADD PRIMARY KEY (`id`)'], $add['statements']);
        self::assertSame(['ALTER TABLE `notes` DROP PRIMARY KEY'], $add['rollback']);

        $replace = $generator->generate($snapshot(['id']), $snapshot(['station_id', 'id']));
        self::assertSame(['ALTER TABLE `notes` DROP PRIMARY KEY, ADD PRIMARY KEY (`station_id`, `id`)'], $replace['statements']);
        self::assertSame(['ALTER TABLE `notes` DROP PRIMARY KEY, ADD PRIMARY KEY (`id`)'], $replace['rollback']);
    }

    public function testACommaInOneColumnDoesNotTurnItIntoACompositeKey(): void
    {
        $columns = array_fill_keys(['a,b', 'a', 'b'], ['type' => 'integer', 'nullable' => false]);
        $from = ['driver' => 'pgsql', 'tables' => ['notes' => ['columns' => $columns, 'primaryKey' => ['a,b']]]];
        $to = $from;
        $to['tables']['notes']['primaryKey'] = ['a', 'b'];

        $diff = (new SchemaDiffer())->diff($from, $to);
        self::assertSame(['~ primary key notes: ["a,b"] -> ["a","b"]'], $diff['changes']);
        $sql = (new SchemaSqlGenerator())->generate($from, $to);
        self::assertContains('ALTER TABLE "notes" ADD PRIMARY KEY ("a", "b")', $sql['statements']);
        self::assertContains('ALTER TABLE "notes" ADD PRIMARY KEY ("a,b")', $sql['rollback']);
    }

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
