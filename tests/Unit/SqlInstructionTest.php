<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\Parser\SqlInstruction;
use Archetype\Mapping\Mapper;
use Archetype\Mapping\Select;
use Archetype\Mapping\Update;
use Archetype\Sql\SqlDialect;
use PHPUnit\Framework\TestCase;

#[Mapper('App\Instructions')]
interface InstructionQueries
{
    #[Select('SELECT 1 <if test="active">+ 1</if>')]
    public function withIf(bool $active): int;

    #[Select('SELECT <choose><when test="active">1</when><otherwise>0</otherwise></choose>')]
    public function withChoose(bool $active): int;

    #[Select('SELECT id FROM items <where>id = #{id}</where>')]
    public function withWhere(int $id): int;

    #[Update('UPDATE items <set>label = #{label},</set> WHERE id = #{id}')]
    public function withSet(string $label, int $id): int;

    #[Select('SELECT id FROM items <trim prefix="WHERE">id = #{id}</trim>')]
    public function withTrim(int $id): int;

    #[Select('SELECT id FROM items WHERE id IN <foreach collection="ids" open="(" close=")" separator=",">#{item}</foreach>')]
    public function withForeach(array $ids): array;

    #[Select('<bind name="clean" value="trim(label)"/>SELECT #{clean}')]
    public function withBind(string $label): string;
}

final class SqlInstructionTest extends TestCase
{
    public function testEachInstructionCanStartMarkupInAnAttribute(): void
    {
        $mapping = (new MappingCompiler())->compileAttributes(InstructionQueries::class);
        foreach (SqlInstruction::cases() as $instruction) {
            $method = 'with' . $instruction->name;
            $variant = $mapping->statement($method)->sql->primary;
            // Constant WHERE, SET and TRIM bodies are folded during compilation.
            match ($instruction) {
                SqlInstruction::Where, SqlInstruction::Trim => self::assertSame('SELECT id FROM items WHERE id = :id', $variant->sql),
                SqlInstruction::Set => self::assertSame('UPDATE items SET label = :label WHERE id = :id', $variant->sql),
                default => self::assertNotNull($variant->nodes, $method),
            };
            self::assertFalse(SqlInstruction::hasMarkup('SELECT a<' . $instruction->value . '_limit FROM items', null));
        }
    }

    public static function staticSql(): iterable
    {
        yield 'operators' => ['SELECT a < b, c <= d, e <> f, g & h FROM items', null];
        yield 'doubled quote' => ["SELECT 'it''s <if> & <bind/>'", null];
        yield 'quoted name' => ['SELECT "<where>" FROM items', null];
        yield 'comment' => ["SELECT 1 /* <set> */ -- <trim>\n", null];
        yield 'nested instructions only' => ['<when test="flag"><otherwise/>', null];
        yield 'XML fragment' => ['<include refid="scope"/>', null];
        yield 'PostgreSQL literal' => ['SELECT $sql$<foreach>$sql$', SqlDialect::PgSql];
        yield 'nested PostgreSQL comment' => ['SELECT 1 /* outer /* inner */ <if> */', SqlDialect::PgSql];
        yield 'SQLite identifier' => ['SELECT [<if>] FROM items', SqlDialect::Sqlite];
        yield 'MySQL comment' => ["SELECT 1 # <choose>\n", SqlDialect::MySql];
        yield 'MariaDB identifier' => ['SELECT `<if>` FROM items', SqlDialect::MariaDb];
    }

    /** @dataProvider staticSql */
    public function testOnlyAnOpeningTagInSqlCodeStartsMarkup(string $sql, ?SqlDialect $dialect): void
    {
        self::assertFalse(SqlInstruction::hasMarkup($sql, $dialect));
        self::assertTrue(SqlInstruction::hasMarkup($sql . "\n<if\ntest=\"active\">+ 1</if>", $dialect));
    }
}
