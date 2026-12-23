<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Schema\SchemaDiffer;
use Archetype\Schema\SchemaSqlGenerator;
use PHPUnit\Framework\TestCase;

final class SchemaSqlGeneratorTest extends TestCase
{
    public function testStatementAssessmentIgnoresSqlKeywordsInNamesAndDefaultValues(): void
    {
        $generator = new SchemaSqlGenerator();
        foreach (['pgsql', 'mysql'] as $driver) {
            $from = ['driver' => $driver, 'tables' => [
                'notes' => ['columns' => ['id' => ['type' => 'int', 'nullable' => false]]],
            ]];
            $to = $from;
            $to['tables']['notes']['columns']['old DROP COLUMN IF EXISTS name'] = ['type' => 'text', 'nullable' => true];
            $result = $generator->generate($from, $to);
            self::assertSame('recheck', $result['up']['risk']['overall']);
            self::assertFalse($result['up']['idempotent']);
            self::assertSame('manual', $result['down']['risk']['overall']);
            self::assertSame($driver === 'pgsql', $result['down']['idempotent']);
        }

        $from = ['driver' => 'pgsql', 'tables' => [
            'notes' => ['columns' => ['body' => ['type' => 'text', 'nullable' => true]]],
        ]];
        $to = $from;
        $to['tables']['notes']['columns']['body']['default'] = "'DROP COLUMN IF EXISTS memo'::text";
        $result = $generator->generate($from, $to);
        self::assertSame('recheck', $result['up']['risk']['overall']);
        self::assertFalse($result['up']['idempotent']);
        self::assertCount(1, $result['up']['idempotencyWarnings']);
        self::assertSame($result['up'], $generator->generate($to, $from)['down']);
    }

    /** @dataProvider mysqlLiterals */
    public function testMySqlTextDefaultsUseTheSameLiteralForCreateAddAndModify(
        string|array $input, string $value, ?string $sql = null,
    ): void
    {
        $empty = ['driver' => 'mysql', 'tables' => []];
        $base = ['tables' => ['places' => ['columns' => ['id' => ['type' => 'int', 'nullable' => false]]]]];
        $target = $old = $base;
        $target['tables']['places']['columns']['code'] = ['type' => 'varchar(80)', 'nullable' => true, 'default' => $input];
        $old['tables']['places']['columns']['code'] = ['type' => 'varchar(80)', 'nullable' => true, 'default' => 'before'];
        $sql ??= "_utf8mb4 X'" . bin2hex($value) . "'";
        $column = "`code` varchar(80) NULL DEFAULT {$sql}";
        $generator = new SchemaSqlGenerator();
        foreach ([
            [$empty, "CREATE TABLE IF NOT EXISTS `places` (`id` int NOT NULL, {$column})"],
            [$base, "ALTER TABLE `places` ADD COLUMN {$column}"],
            [$old, "ALTER TABLE `places` MODIFY COLUMN {$column}"],
        ] as [$from, $expected]) {
            $forward = $generator->generate($from, $target, 'mysql');
            self::assertSame([$expected], $forward['up']['statements']);
            self::assertSame($forward['up'], $generator->generate($target, $from, 'mysql')['down']);
        }
        $export = $target;
        $export['tables']['places']['columns']['code']['default'] = ['literal' => $value];
        self::assertSame([], (new SchemaDiffer())->diff($target, $export, 'mysql')['changes']);
        self::assertSame([], $generator->generate($target, $export, 'mysql')['up']['statements']);
    }

    public static function mysqlLiterals(): iterable
    {
        foreach (['', '007', '1e5', "O'Brien", 'x\\y', "room\\'s café", 'NOW', "ends\\", ' leading '] as $value) {
            yield $value => [$value, $value];
        }
        yield 'four byte UTF-8' => ['🍰', '🍰', '(CONVERT(0xf09f8db0 USING utf8mb4))'];
        yield 'actual question mark' => ['?', '?', '(CONVERT(0x3f USING utf8mb4))'];
        yield 'leading apostrophe' => ["'tis", "'tis"];
        yield 'opening parenthesis in a name' => ['area (north', 'area (north'];
        yield 'quoted empty XML default' => ["''", ''];
        yield 'SQL doubled apostrophe' => ["'O''Brien'", "O'Brien"];
        foreach (["'quoted'", "t\\'est", 'NULL', 'CURRENT_TIMESTAMP', 'now()', 'a,b', "x\n#;/*data*/"] as $value) {
            yield 'explicit ' . $value => [['literal' => $value], $value];
        }
    }

    public function testMySqlNoDefaultIsEquivalentToNullableSqlNullButNotToNullTextOrEmptyText(): void
    {
        $snapshot = static fn(array $definition): array => ['driver' => 'mysql', 'tables' => [
            'notes' => ['columns' => ['body' => $definition + ['type' => 'varchar(10)', 'nullable' => true]]],
        ]];
        $none = $snapshot([]);
        $null = $snapshot(['default' => 'NULL']);
        $generator = new SchemaSqlGenerator();
        $empty = ['tables' => []];
        self::assertStringNotContainsString('DEFAULT', $generator->generate($empty, $none)['up']['statements'][0]);
        self::assertStringContainsString('DEFAULT NULL', $generator->generate($empty, $null)['up']['statements'][0]);
        self::assertSame([], $generator->generate($none, $null)['up']['statements']);
        self::assertSame([], $generator->generate($null, $snapshot(['default' => null]))['down']['statements']);
        $text = $snapshot(['default' => ['literal' => 'NULL']]);
        $blank = $snapshot(['default' => '']);
        self::assertCount(1, $generator->generate($null, $text)['up']['statements']);
        self::assertCount(1, $generator->generate($text, $blank)['up']['statements']);
        self::assertCount(1, $generator->generate($none, $blank)['up']['statements']);
        self::assertSame('~ column notes.body default: NULL -> "NULL"', (new SchemaDiffer())->diff($null, $text)['changes'][0]);
    }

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
        self::assertSame(['CREATE TABLE IF NOT EXISTS "notes" ("id" integer NOT NULL)'], $up['up']['statements']);
        self::assertSame(['DROP TABLE IF EXISTS "notes"'], $up['down']['statements']);
        self::assertSame($up['up']['statements'], $down['down']['statements']);
        self::assertSame($up['down']['statements'], $down['up']['statements']);
        foreach ([$up, $down] as $sql) {
            self::assertSame('pgsql', $sql['driver']);
            self::assertSame('weather', $sql['schema']);
            self::assertSame($sql['up']['statements'], array_column($sql['up']['risk']['steps'], 'statement'));
            self::assertSame($sql['down']['statements'], array_column($sql['down']['risk']['steps'], 'statement'));
        }
        self::assertSame('safe', $up['up']['risk']['overall']);
        self::assertSame([1], array_column($up['up']['risk']['steps'], 'index'));
        self::assertSame('manual', $up['down']['risk']['overall']);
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
        $sql = $generator->generate($from, $to);
        self::assertSame($sql['down'], $generator->generate($to, $from)['up']);
        self::assertSame($same, $sql['up']['compatibility']['breaking'] === []);
        self::assertSame($same, $diff['changes'] === []);
        self::assertSame($same, $sql['up']['statements'] === []);
        self::assertSame($same, $sql['down']['statements'] === []);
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
        self::assertSame(['ALTER TABLE `notes` ADD PRIMARY KEY (`id`)'], $add['up']['statements']);
        self::assertSame(['ALTER TABLE `notes` DROP PRIMARY KEY'], $add['down']['statements']);
        self::assertFalse($add['down']['idempotent']);
        self::assertSame('drop_primary_key', $add['down']['risk']['steps'][0]['operation']);

        $replace = $generator->generate($snapshot(['id']), $snapshot(['station_id', 'id']));
        self::assertSame(['ALTER TABLE `notes` DROP PRIMARY KEY, ADD PRIMARY KEY (`station_id`, `id`)'], $replace['up']['statements']);
        self::assertSame(['ALTER TABLE `notes` DROP PRIMARY KEY, ADD PRIMARY KEY (`id`)'], $replace['down']['statements']);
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
        self::assertContains('ALTER TABLE "notes" ADD PRIMARY KEY ("a", "b")', $sql['up']['statements']);
        self::assertContains('ALTER TABLE "notes" ADD PRIMARY KEY ("a,b")', $sql['down']['statements']);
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

        $this->assertNotEmpty($result['up']['statements']);
        $this->assertNotEmpty($result['down']['statements']);
        $this->assertNotEmpty($result['up']['manual']);
        $this->assertIsArray($result['rollbackPolicy'] ?? null);
        $this->assertSame('manual-only', $result['rollbackPolicy']['mode'] ?? null);
        $this->assertNotEmpty($result['rollbackPolicy']['reasons'] ?? []);
        $this->assertFalse($result['up']['idempotent']);
        $this->assertNotEmpty($result['up']['idempotencyWarnings']);
        $this->assertContains(
            'ALTER TABLE "users" DROP COLUMN IF EXISTS "name"',
            $result['up']['statements']
        );

        $this->assertSame('manual', $result['up']['risk']['overall'] ?? null);
        $this->assertSame('manual', $result['down']['risk']['overall'] ?? null);
        $this->assertGreaterThanOrEqual(1, (int)($result['up']['risk']['summary']['manual'] ?? 0));
        $this->assertGreaterThanOrEqual(1, (int)($result['down']['risk']['summary']['manual'] ?? 0));
        $this->assertSame(count($result['up']['statements']), count($result['up']['risk']['steps'] ?? []));
        $this->assertSame(count($result['down']['statements']), count($result['down']['risk']['steps'] ?? []));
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

        $this->assertSame('recheck', $result['up']['risk']['overall'] ?? null);
        $this->assertSame('recheck', $result['down']['risk']['overall'] ?? null);
        $this->assertGreaterThanOrEqual(1, (int)($result['up']['risk']['summary']['recheck'] ?? 0));
        $this->assertGreaterThanOrEqual(1, (int)($result['down']['risk']['summary']['recheck'] ?? 0));
        $this->assertSame(0, (int)($result['up']['risk']['summary']['manual'] ?? -1));
        $this->assertSame(0, (int)($result['down']['risk']['summary']['manual'] ?? -1));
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

        $this->assertCount(1, $result['up']['statements']);
        $this->assertStringContainsString("enum('using','active')", $result['up']['statements'][0]);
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

        $this->assertNotEmpty($result['up']['statements']);
        $this->assertStringContainsString('SET DEFAULT ARRAY[1,2]', implode("\n", $result['up']['statements']));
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
