<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use Archetype\Mapping\Mapper;
use Archetype\Mapping\Select;
use Archetype\Sql\SqlDialect;
use PHPUnit\Framework\TestCase;
use Test\Support\ProjectRoot;

final class CodegenSqlPlaceholderValidationTest extends TestCase
{
    /** @dataProvider joinedPlaceholders */
    public function testDynamicFragmentsCannotChangeTheParameterName(string $sql, string $name, ?SqlDialect $dialect = null): void
    {
        $xml = '<mapper namespace="Test\Broken"><select id="pick" resultType="array">SELECT '
            . $sql . ' AS second</select></mapper>';
        try {
            (new MappingCompiler())->validateXml($xml, dialect: $dialect);
            self::fail('Expected a bad parameter boundary');
        } catch (MappingException $error) {
            self::assertSame('pick', $error->statementId);
            self::assertStringContainsString($name, $error->getMessage());
        }
    }

    public static function joinedPlaceholders(): iterable
    {
        yield 'SQLite namespace' => ['#{id}<if test="flag">::int</if>', '#{id}'];
        yield 'split SQLite namespace' => ['#{id}<trim>:</trim><trim>:</trim>int', '#{id}', SqlDialect::Sqlite];
        yield 'SQLite suffix after a skipped block' => ['#{id}<if test="flag"> + 1</if>(arg)', '#{id}'];
        yield 'SQLite suffix in a loop delimiter' => ['<foreach collection="ids" separator="(arg), ">#{item}</foreach>', '#{item}'];
        yield 'repeated' => ['#{id} AS first, #{id}<if test="id != null">suffix</if>', '#{id}'];
        yield 'omitted' => ['#{id}<if test="flag"> + 1 </if>AS', '#{id}'];
        yield 'sibling blocks' => ['<if test="a">#{id}</if><if test="b">Я</if>', '#{id}'];
        yield 'bind emits no text' => ['#{id}<bind name="n" value="1"/>suffix + #{n}', '#{id}'];
        yield 'choice' => ['#{user.id}<choose><when test="flag"> + 1</when><otherwise>tmp</otherwise></choose>', '#{user.id}'];
        yield 'dollar in identifier' => [
            '#{user.id}<choose><when test="flag"> + 1</when><otherwise>$tmp</otherwise></choose>', '#{user.id}', SqlDialect::PgSql,
        ];
        yield 'omitted choice' => ['#{id}<choose><when test="flag"> + </when></choose>1', '#{id}'];
        yield 'colon before marker' => ['<if test="flag">:</if>#{id}', '#{id}'];
        yield 'path suffix' => ['<if test="flag">#{user}</if>.id', '#{user}'];
        yield 'static trim' => ['#{id}<trim>  suffix  </trim>', '#{id}'];
        yield 'dynamic trim' => ['<trim suffixOverrides=","><if test="flag">#{id},</if></trim>suffix', '#{id}'];
        yield 'removed prefix' => ['#{id}<trim prefixOverrides="OR">OR <if test="flag">suffix</if></trim>', '#{id}'];
        yield 'removed suffix' => ['<trim suffixOverrides=",">#{id}<choose><when test="a">,</when><otherwise>,</otherwise></choose></trim>suffix', '#{id}'];
        yield 'trailing space in trim' => ['<trim>#{id}<if test="a"> + 1</if> <if test="b"> + 2</if></trim>suffix', '#{id}'];
        yield 'leading space in trim' => ['#{id}<trim><if test="a"> + 1</if> <if test="b">suffix</if></trim>', '#{id}'];
        yield 'trailing space in loop' => ['<foreach collection="ids" close="suffix">#{item}<if test="a"> + 1</if> <if test="b"> + 2</if></foreach>', '#{item}'];
        yield 'split path' => ['#{user}.<if test="flag">id</if>', '#{user}'];
        yield 'outer trim exposes a parameter' => ['<trim suffixOverrides=","><trim>#{id},<if test="a">1</if></trim></trim>suffix', '#{id}'];
        yield 'outer trim exposes a word' => ['#{id}<trim prefixOverrides=","><trim><choose><when test="a">,</when><otherwise> + </otherwise></choose>suffix</trim></trim>', '#{id}'];
        yield 'prefix on an inner clause' => ['<trim suffixOverrides=","><where><if test="flag">#{id}</if>,</where></trim>suffix', '#{id}'];
        yield 'multiword override' => ['<trim suffixOverrides="AND X">#{id} AND <if test="flag">X</if></trim>suffix', '#{id}'];
        yield 'where' => ['<where><if test="flag">id = #{id}</if></where>ORDER BY id', '#{id}'];
        yield 'set' => ['<set>id = #{id},</set>WHERE id = 1', '#{id}'];
        yield 'empty list' => ['<foreach collection="ids" open="(" close=")" empty="#{fallback}">#{item}</foreach>AS', '#{fallback}'];
        yield 'skipped list' => ['#{id}<foreach collection="ids" open=" + " close=" ">#{item}</foreach>AS', '#{id}'];
        yield 'loop separator' => ['<foreach collection="ids" separator="OR "> #{item} </foreach>', '#{item}'];
        yield 'path through the first item' => ['#{id}<foreach collection="ids" separator="name" close=")">.</foreach>', '#{id}'];
        yield 'loop close' => ['<foreach collection="ids" close="suffix"><if test="item">#{item}</if></foreach>', '#{item}'];
        yield 'nested loops' => ['<foreach collection="items"><foreach collection="item">#{item}</foreach>suffix</foreach>', '#{item}'];
        yield 'many optional delimiters' => ['#{id}' . str_repeat('<if test="flag"> + 1 </if>', 64) . 'suffix', '#{id}'];
    }

    public function testOnlyReachableNeighboursAreChecked(): void
    {
        $xml = <<<'XML'
<mapper namespace="Test\Delimited">
  <select id="pick" resultType="array">
    SELECT <choose><when test="flag">#{id}</when><otherwise>NULL</otherwise></choose><if test="flag">::int</if> AS n,
    #{id}<choose><when test="flag"> + </when><otherwise> - </otherwise></choose>1,
    <if test="flag">#{id}</if> <if test="flag">AS n</if>
  </select>
</mapper>
XML;
        self::assertNotNull((new MappingCompiler())->compileXml($xml, dialect: SqlDialect::PgSql)->select('pick')->sql->primary->nodes);
    }

    public function testACastMaySpanMultipleMandatoryFragments(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
<mapper namespace="Test\Delimited">
  <select id="pick" resultType="array">SELECT #{id}<trim>:</trim><trim>:</trim>int</select>
</mapper>
XML, dialect: SqlDialect::PgSql);
        self::assertSame('SELECT :id::int', $mapping->select('pick')->sql->primary->sql);
    }

    public function testAnAlwaysEmptyIterationCannotExposeItsOpeningText(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
<mapper namespace="Test\Delimited">
  <select id="pick" resultType="array">
    SELECT #{id}<foreach collection="ids" open="suffix" empty="+ 1">/* no code */</foreach>
  </select>
</mapper>
XML);
        self::assertNotNull($mapping->select('pick')->sql->primary->nodes);
    }

    public function testPrefixOverrideCannotRemoveTheEndOfAClause(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
<mapper namespace="Test\Delimited">
  <select id="pick" resultType="array">
    SELECT #{id}<trim prefixOverrides="val">+ <choose><when test="flag">other_val</when><otherwise>val</otherwise></choose></trim>ue FROM items
  </select>
</mapper>
XML);
        self::assertNotNull($mapping->select('pick')->sql->primary->nodes);
    }

    public function testManyOptionalCommentsCannotHideABadBoundary(): void
    {
        $body = '';
        for ($i = 0; $i < 64; ++$i) {
            $body .= '<if test="flag' . $i . '"> /* note ' . $i . ' */ </if>';
        }
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('#{id}');
        (new MappingCompiler())->validateXml('<mapper namespace="Test\Broken"><select id="pick" resultType="array">'
            . 'SELECT <trim>#{id}' . $body . '</trim>suffix</select></mapper>');
    }

    /** @dataProvider trimmedParameters */
    public function testTrimCannotTurnAParameterIntoAColumn(string $override, string $body): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('prefixOverrides');
        (new MappingCompiler())->compileXml(<<<XML
<mapper namespace="Test\Broken">
  <select id="pick" resultType="array">
    SELECT #{id} AS first, <trim prefixOverrides="{$override}">{$body}</trim> AS second FROM (SELECT 91 AS id)
  </select>
</mapper>
XML);
    }

    public static function trimmedParameters(): iterable
    {
        yield ['AND :', 'AND #{id}'];
        yield [':', '<if test="id != null">#{id}</if>'];
    }

    /** @dataProvider trimmedPaths */
    public function testSuffixOverrideCannotShortenAParameterPath(string $body): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('suffixOverrides');
        (new MappingCompiler())->compileXml(<<<XML
<mapper namespace="Test\Broken">
  <select id="pick" resultType="array">
    SELECT #{scope.id} AS first, <trim suffixOverrides=".id">{$body}</trim> AS second
  </select>
</mapper>
XML);
    }

    public static function trimmedPaths(): iterable
    {
        yield 'static' => ['#{scope.id}'];
        yield 'conditional' => ['<if test="scope != null">#{scope.id}</if>'];
    }

    /** @dataProvider rawParameters */
    public function testNamedMarkersInMapperSqlMustDeclareTheirOwnInputs(string $statement, string $name): void
    {
        try {
            (new MappingCompiler())->compileXml('<mapper namespace="Test\Broken">' . $statement . '</mapper>');
            self::fail('Expected a raw named parameter to be rejected');
        } catch (MappingException $error) {
            self::assertSame('pick', $error->statementId);
            self::assertStringContainsString(':' . $name, $error->getMessage());
            self::assertStringContainsString('#{' . $name . '}', $error->getMessage());
        }
    }

    public static function rawParameters(): iterable
    {
        $select = '<select id="pick" resultType="array">SELECT ';
        yield 'mixed' => [$select . ':extra + #{id}</select>', 'extra'];
        yield 'only marker' => [$select . ':extra</select>', 'extra'];
        yield 'coinciding name' => [$select . '#{id} + :id</select>', 'id'];
        yield 'split at a dynamic tag' => [$select . ':<if test="flag">extra</if></select>', 'extra'];
        yield 'conditional' => [$select . '1 <if test="flag"> + :extra</if></select>', 'extra'];
        yield 'loop' => [$select . '<foreach collection="ids">#{item} + :x</foreach></select>', 'x'];
        yield 'empty SQL' => [$select . '<foreach collection="ids" empty=":x">#{item}</foreach></select>', 'x'];
        yield 'loop delimiter' => [$select . '<foreach collection="ids" separator=", :x, ">#{item}</foreach></select>', 'x'];
        yield 'marker split across iterations' => [$select . '<foreach collection="ids" separator=":">extra</foreach></select>', 'extra'];
        yield 'loop must stand alone' => [$select . '1:<foreach collection="ids" open=":">kind</foreach></select>', 'kind'];
        yield 'last item meets close' => [$select . '<foreach collection="ids" open=":" separator="," close="extra">:</foreach></select>', 'extra'];
        yield 'trim prefix' => [$select . '<trim prefix=":x +">1</trim></select>', 'x'];
        yield 'select key' => ['<insert id="pick">INSERT INTO items VALUES (1)<selectKey>SELECT :x</selectKey></insert>', 'x'];
        yield 'global filter' => ['<select id="pick" resultType="array" globalFilter="id = :x">SELECT 1</select>', 'x'];
    }

    /** @dataProvider invalidWriteInputs */
    public function testUnboundUpdateInputsAreRejectedBeforeGeneration(string $expression, ?SqlDialect $dialect, string $hint): void
    {
        $xml = <<<XML
<mapper namespace="Test\Broken">
  <sql id="conversion">{$expression}</sql>
  <update id="save">UPDATE sample SET original = #{v}, converted = <include refid="conversion"/> WHERE id = #{key}</update>
</mapper>
XML;
        try {
            (new MappingCompiler())->compileXml($xml, dialect: $dialect);
            self::fail('The driver would receive a parameter without a value');
        } catch (MappingException $error) {
            self::assertSame('save', $error->statementId);
            self::assertSame('conversion', $error->fragmentId);
            self::assertStringContainsString($hint, $error->getMessage());
        }
    }

    public static function invalidWriteInputs(): iterable
    {
        foreach ([null, SqlDialect::Sqlite] as $dialect) {
            $mode = $dialect?->value ?? 'auto';
            yield "{$mode} namespace" => ['#{v}::int', $dialect, $dialect === null ? '--dialect pg' : 'CAST'];
            yield "{$mode} suffix" => ['#{v}(arg)', $dialect, '#{v}'];
            yield "{$mode} positional" => ['?', $dialect, '#{value}'];
            yield "{$mode} numbered" => ['?2', $dialect, "'?2'"];
        }
        yield 'mysql positional' => ['?', SqlDialect::MySql, '#{value}'];
        yield 'pg positional' => ['?', SqlDialect::PgSql, '??'];
        yield 'pg operator requires a fixed dialect' => ['col ?? #{v}', null, '--dialect pg'];
    }

    public function testQuotedAndCommentedQuestionMarksDoNotRequireInputs(): void
    {
        $xml = <<<'XML'
<mapper namespace="Test\Literals">
  <select id="pick" resultType="array">
    SELECT '?2', '#{v}(x)', #{v} AS [?] /* ? #{v}::int */ --2 + ?3 + #{v}::int
  </select>
</mapper>
XML;
        $plan = (new MappingCompiler())->compileXml($xml, dialect: SqlDialect::Sqlite)->select('pick')->sql->primary;
        self::assertSame(['v' => 'v'], $plan->bindings);
        self::assertStringContainsString("SELECT '?2', '#{v}(x)', :v AS [?]", $plan->sql);
    }

    /** @dataProvider rawFragmentMarkers */
    public function testRawMarkerKeepsItsSqlFragmentOrigin(string $marker): void
    {
        try {
            (new MappingCompiler())->validateXml(str_replace('MARKER', $marker, <<<'XML'
<mapper namespace="Test\Broken">
  <sql id="bad">MARKER</sql>
  <select id="pick" resultType="array">SELECT ':quoted', <include refid="bad"/> + #{id}</select>
</mapper>
XML));
            self::fail('Missing input');
        } catch (MappingException $error) {
            self::assertSame('bad', $error->fragmentId);
            self::assertSame(2, $error->xmlLine);
            self::assertSame('pick', $error->statementId);
            self::assertStringContainsString($marker, $error->getMessage());
            self::assertStringContainsString('#{extra}', $error->getMessage());
        }
    }

    public static function rawFragmentMarkers(): iterable
    {
        foreach ([':extra', '@extra', '$extra', '#extra'] as $marker) {
            yield $marker => [$marker];
        }
    }

    /** @dataProvider driverOnlyNames */
    public function testInvalidMapperNamesSuggestAValidInput(string $sql, string $name): void
    {
        try {
            (new MappingCompiler())->compileXml('<mapper namespace="Test\Raw"><select id="pick" resultType="array">'
                . 'SELECT #{id} AS first, ' . $sql . ' AS second</select></mapper>');
            self::fail('An unbound driver parameter was accepted');
        } catch (MappingException $error) {
            self::assertStringContainsString(':' . $name, $error->getMessage());
            self::assertStringContainsString('#{value}', $error->getMessage());
            self::assertStringNotContainsString('#{' . $name . '}', $error->getMessage());
        }
    }

    public static function driverOnlyNames(): iterable
    {
        yield 'numeric' => [':1', '1'];
        yield 'non-ASCII' => [':имя', 'имя'];
        yield 'conditional' => [':<if test="id != null">9x</if>', '9x'];
    }

    /** @dataProvider sqliteParameters */
    public function testSqliteMarkersRequireMapperInputs(string $statement, string $marker, string $input): void
    {
        $xml = '<mapper namespace="Test\Markers">' . $statement . '</mapper>';
        foreach ([SqlDialect::Sqlite, null] as $dialect) {
            try {
                (new MappingCompiler())->compileXml($xml, dialect: $dialect);
                self::fail('SQLite would read an unbound ' . $marker . ' as NULL');
            } catch (MappingException $error) {
                self::assertSame('pick', $error->statementId);
                self::assertStringContainsString($marker, $error->getMessage());
                self::assertStringContainsString('#{' . $input . '}', $error->getMessage());
                if ($dialect === null && $marker[0] !== ':') {
                    self::assertStringContainsString('SQLite', $error->getMessage());
                    self::assertStringContainsString('--dialect', $error->getMessage());
                } else {
                    self::assertStringNotContainsString('--dialect', $error->getMessage());
                }
            }
        }
    }

    public static function sqliteParameters(): iterable
    {
        $select = '<select id="pick" resultType="array">SELECT ';
        foreach (['@example', '$example', '#example'] as $marker) {
            yield $marker => [$select . '#{id} AS a, ' . $marker . ' + #{id} AS b</select>', $marker, 'example'];
            yield 'split ' . $marker => [$select . $marker[0] . '<if test="flag">example</if></select>', $marker, 'example'];
        }
        yield 'same key' => [$select . '#{id} + @id</select>', '@id', 'id'];
        yield 'colon before a dollar' => [$select . ':$</select>', ':$', 'value'];
        yield 'colon and a dollar split' => [$select . ':<if test="flag">$</if></select>', ':$', 'value'];
        yield 'numeric' => [$select . '$1</select>', '$1', 'value'];
        yield 'non-ASCII' => [$select . '@имя</select>', '@имя', 'value'];
        yield 'dollar tag' => [$select . '$tag$text$tag$</select>', '$tag$text$tag$', 'value'];
        yield 'empty tag' => [$select . '$$text$$</select>', '$$text$$', 'value'];
        yield 'namespace' => [$select . '$::extra</select>', '$::extra', 'value'];
        yield 'namespace before a branch' => [$select . '@::<if test="flag">extra</if></select>', '@::', 'value'];
        yield 'Tcl suffix' => [$select . '$name::part(idx)</select>', '$name::part(idx)', 'value'];
        $identifier = '<select id="pick" resultType="array" textSubstitution="identifier">SELECT ';
        yield 'variable name' => [$identifier . '@${field}</select>', '@${field}', 'value'];
        yield 'variable after a branch' => [$identifier . '<if test="flag">@</if>${field}</select>', '@${field}', 'value'];
        yield 'dollar before substitution' => [$identifier . '$${field}</select>', '$${field}', 'value'];
        yield 'trim' => [$select . '<trim suffixOverrides=",">@,</trim>extra</select>', '@extra', 'extra'];
        yield 'loop' => [$select . '<foreach collection="ids" separator=", $">extra</foreach></select>', '$extra', 'extra'];
        yield 'empty' => [$select . '<foreach collection="ids" empty="@extra">#{item}</foreach></select>', '@extra', 'extra'];
        yield 'selectKey' => ['<insert id="pick">INSERT INTO t VALUES (1)<selectKey>SELECT $x</selectKey></insert>', '$x', 'x'];
        yield 'filter' => ['<select id="pick" resultType="array" globalFilter="id = @x">SELECT 1</select>', '@x', 'x'];
    }

    public function testUpsertDirectiveLimitsSqliteParameterChecks(): void
    {
        $xml = <<<'XML'
<mapper namespace="Test\MyTags">
  <insert id="save" upsert="mysql" upsertConflict="id">INSERT INTO tags(id) VALUES (@tag)</insert>
</mapper>
XML;
        $compiler = new MappingCompiler();
        foreach ([null, SqlDialect::MySql, SqlDialect::MariaDb] as $target) {
            $variant = $compiler->compileXml($xml, dialect: $target)->dml('save')->sql->primary;
            self::assertStringContainsString('VALUES (@tag)', $variant->sql);
            self::assertSame([], $variant->bindings);
        }
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('#{tag}');
        $compiler->compileXml(str_replace('"mysql"', '"pg"', $xml));
    }

    public function testMySqlHashCommentAndMapperPlaceholderRemainDistinct(): void
    {
        $xml = <<<'XML'
<mapper namespace="Test\Hash">
  <select id="pick" resultType="array">SELECT #{id} #comment @x $y</select>
</mapper>
XML;
        foreach ([SqlDialect::MySql, SqlDialect::MariaDb] as $target) {
            $plan = (new MappingCompiler())->compileXml($xml, dialect: $target)->select('pick')->sql->primary;
            self::assertSame('SELECT :id', trim($plan->sql));
            self::assertSame(['id' => 'id'], $plan->bindings);
        }
    }

    public function testPostgresSubscriptsKeepTheirSliceBounds(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
<mapper namespace="Test\Slice">
  <select id="pick" resultType="array">
    SELECT (ARRAY[1,2,3])[1:2], (ARRAY[1,2,3])[1:array_length(ARRAY[7],1)], #{id}::int
  </select>
</mapper>
XML, dialect: SqlDialect::PgSql);
        $plan = $mapping->select('pick')->sql->primary;
        self::assertSame(['id' => 'id'], $plan->bindings);
        self::assertStringContainsString('[1:array_length(ARRAY[7],1)]', $plan->sql);
    }

    /** @dataProvider invalidAttributes */
    public function testAttributesAndXmlUseTheSameParameterRules(string $interface, string $name): void
    {
        try {
            (new MappingCompiler())->compileAttributes($interface);
            self::fail('Expected an invalid placeholder');
        } catch (MappingException $error) {
            self::assertStringContainsString($interface . '::pick()', $error->getMessage());
            self::assertStringContainsString($name, $error->getMessage());
        }
    }

    public static function invalidAttributes(): iterable
    {
        yield [JoinedParameterMethods::class, '#{id}'];
        yield [RawParameterMethods::class, '#{extra}'];
        yield [AtParameterMethods::class, '#{extra}'];
        yield [DollarParameterMethods::class, '#{extra}'];
        yield [PositionalParameterMethods::class, '#{value}'];
        yield [SqliteSuffixMethods::class, '#{id}'];
    }

    public function testPartialValidationUsesTheSameTargetAsCompilation(): void
    {
        $compiler = new MappingCompiler();
        foreach ([SqlDialect::MySql, SqlDialect::MariaDb] as $dialect) {
            $view = $compiler->validateAttributes(AtParameterMethods::class, $dialect);
            $compiled = $compiler->compileAttributes(AtParameterMethods::class, $dialect);
            self::assertSame('SELECT @extra + :id', $view->getStatement('pick')->sql);
            self::assertSame($view->getStatement('pick')->sql, $compiled->select('pick')->sql->primary->sql);
        }
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('$extra');
        $compiler->validateAttributes(DollarParameterMethods::class, SqlDialect::Sqlite);
    }

    /** @dataProvider dialectParameters */
    public function testOnlyActiveNamedMarkersAreRejected(string $sql, SqlDialect $literal, SqlDialect $active): void
    {
        $xml = '<mapper namespace="Test\Dialects"><select id="pick" resultType="array">SELECT ' . $sql . '</select></mapper>';
        $compiler = new MappingCompiler();
        $variant = $compiler->compileXml($xml, dialect: $literal)->select('pick')->sql->primary;
        self::assertSame(['id' => 'id'], $variant->bindings);
        foreach ([$active, null] as $dialect) {
            try {
                $compiler->compileXml($xml, dialect: $dialect);
                self::fail('Expected :extra to be active');
            } catch (MappingException $error) {
                self::assertStringContainsString('#{extra}', $error->getMessage());
            }
        }
    }

    public static function dialectParameters(): iterable
    {
        yield 'dash' => ['#{id} --2 + :extra', SqlDialect::PgSql, SqlDialect::MariaDb];
        yield 'hash' => ['#{id} # :extra', SqlDialect::MySql, SqlDialect::PgSql];
        yield 'brackets' => ['#{id}, [:extra]', SqlDialect::Sqlite, SqlDialect::PgSql];
        yield 'after mapper parameter' => ['#{id} --note :extra', SqlDialect::Sqlite, SqlDialect::MySql];
    }

    /** @dataProvider malformedPlaceholders */
    public function testMalformedPlaceholderIsRejectedDuringParsing(string $placeholder): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('placeholder');
        (new MappingCompiler())->validateXml('<mapper namespace="Test\Broken" textSubstitution="identifier">'
            . '<select id="find" resultType="array">SELECT ' . $placeholder . ' FROM posts</select></mapper>');
    }

    public static function malformedPlaceholders(): iterable
    {
        yield ['#{}'];
        yield ['#{123}'];
        yield ['#{a-b}'];
        yield ['#{id'];
        yield ['${name with spaces}'];
        yield ['${table'];
        yield ['#{outer#{inner}}'];
        yield ['#{id}0'];
        yield ['#{id}Я'];
        yield ['#{id}$tmp'];
        yield ['#{item.id}_alias'];
        yield ['#{item}.id'];
        yield [':#{id}'];
    }

    public function testRepeatedForeachPlaceholderCannotBecomeAnUnboundName(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('#{id}');
        (new MappingCompiler())->compileXml(<<<'XML'
<mapper namespace="Test\Broken">
  <select id="pick" resultType="array">
    <foreach collection="ids" item="id" separator=" UNION ALL ">
      SELECT #{id} AS first, #{id}suffix AS second
    </foreach>
  </select>
</mapper>
XML);
    }

    public function testCastOperatorsAndTextSubstitutionHaveIndependentBoundaries(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
<mapper namespace="Test\Delimited">
  <select id="pick" resultType="array" textSubstitution="identifier">
    SELECT #{id}::int AS ${prefix}suffix, '#{id}suffix' AS label /* :#{id} */
  </select>
</mapper>
XML, dialect: SqlDialect::PgSql);
        $statement = $mapping->select('pick')->sql->primary;
        self::assertSame("SELECT :id::int AS \${prefix}suffix, '#{id}suffix' AS label /* :#{id} */", $statement->sql);
        self::assertSame(['id' => 'id'], $statement->bindings);
        self::assertSame(['prefix'], $statement->textParams);
    }

    public function testAdjacentRawSubstitutionCanSupplyAnOperatorAfterABinding(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
<mapper namespace="Test\Delimited">
  <select id="add" resultType="array" textSubstitution="raw">
    SELECT #{id}${operation}1
  </select>
</mapper>
XML);
        $variant = $mapping->select('add')->sql->primary;
        self::assertSame('SELECT :id${operation}1', $variant->sql);
        self::assertSame(['id' => 'id'], $variant->bindings);
        self::assertSame(['operation'], $variant->textParams);
    }

    public function testPlaceholderBoundariesOnlyApplyToExecutableCodeOfTheTargetDialect(): void
    {
        $xml = <<<'XML'
<mapper namespace="Test\Comments">
  <select id="pick" resultType="array">
    <foreach collection="ids" item="id" separator=" UNION ALL ">
      SELECT #{id} AS n --2 + #{id}suffix
    </foreach>
  </select>
</mapper>
XML;
        $compiler = new MappingCompiler();
        foreach ([SqlDialect::PgSql, SqlDialect::Sqlite] as $target) {
            $sql = $compiler->compileXml($xml, dialect: $target)->select('pick')->sql->primary;
            $parts = $sql->fragments[0]->parts;
            self::assertCount(3, $parts);
            self::assertSame(['SELECT :', 'id', ' AS n'], [$parts[0], $parts[1]->path, $parts[2]]);
        }
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('#{id}');
        $compiler->compileXml($xml, dialect: SqlDialect::MySql);
    }

    /** @dataProvider reservedNames */
    public function testInvalidPhpVariablesCannotReachGeneratedMethods(string $input, string $name): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage($name);
        (new MappingCompiler())->validateXml('<mapper namespace="Test\Broken">'
            . '<select id="find" resultType="array">' . $input . '</select></mapper>');
    }

    public static function reservedNames(): iterable
    {
        yield ['SELECT #{this}', 'this'];
        yield ['SELECT #{_SERVER.id}', '_SERVER'];
        yield ['<bind name="GLOBALS" value="a"/> SELECT #{GLOBALS}', 'GLOBALS'];
        yield ['SELECT id FROM posts <if test="_GET != null">WHERE 1 = 1</if>', '_GET'];
        yield ['SELECT <foreach collection="_POST" item="v">#{v}</foreach>', '_POST'];
    }

    public function testOnlySqlCodeContributesParameters(): void
    {
        $mapper = (new MappingCompiler())->validateXml(<<<'XML'
<mapper namespace="Test\Literals">
  <select id="find" resultType="array">
    SELECT '#{name}' AS a, '${ignored}' AS b, "col#{x}" AS c, $tag$#{a.b.c}$tag$ AS d,
           #{name} AS value /* #{comment} ${comment} */
  </select>
</mapper>
XML, dialect: SqlDialect::PgSql);
        $statement = $mapper->getStatement('find');
        self::assertSame(['name'], $statement->inputs->params);
        self::assertSame([], $statement->inputs->textParams);
        self::assertSame(<<<'SQL'
SELECT '#{name}' AS a, '${ignored}' AS b, "col#{x}" AS c, $tag$#{a.b.c}$tag$ AS d, :name AS value /* #{comment} ${comment} */
SQL, $statement->sql);
    }

    public function testFilterLiteralsAreNotParametersOrStatementSeparators(): void
    {
        $mapper = (new MappingCompiler())->validateXml(<<<'XML'
<mapper namespace="Test\Filters" globalFilter="tag = ':abc; #{literal} ${literal}' AND id = #{id}">
  <select id="find" resultType="array">SELECT id FROM posts</select>
</mapper>
XML);
        $statement = $mapper->getStatement('find');
        self::assertSame(['id'], $statement->inputs->params);
        self::assertSame(["tag = ':abc; #{literal} \${literal}' AND id = :id"], ($statement->select->globalFilters ?? []));
    }

    public function testNestedSqlPlaceholderIsRejectedEvenWithoutInterface(): void
    {
        $parser = new MappingCompiler();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-sql-placeholder-invalid-nested-param.xml');

        $this->assertFileExists($path);
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('Property path is too deep');

        $parser->validateFile($path);
    }
}

#[Mapper('Test\JoinedParameter')]
interface JoinedParameterMethods
{
    #[Select('SELECT #{id}<if test="id != null">suffix</if>')]
    public function pick(int $id): array;
}

#[Mapper('Test\RawParameter')]
interface RawParameterMethods
{
    #[Select('SELECT :extra + #{id}')]
    public function pick(int $id): array;
}

#[Mapper('Test\AtParameter')]
interface AtParameterMethods
{
    #[Select('SELECT @extra + #{id}')]
    public function pick(int $id): array;
}

#[Mapper('Test\DollarParameter')]
interface DollarParameterMethods
{
    #[Select('SELECT $extra + #{id}')]
    public function pick(int $id): array;
}

#[Mapper('Test\PositionalParameter')]
interface PositionalParameterMethods
{
    #[Select('SELECT #{id}, ?2')]
    public function pick(int $id): array;
}

#[Mapper('Test\SqliteSuffix')]
interface SqliteSuffixMethods
{
    #[Select('SELECT #{id}, #{id}(arg)')]
    public function pick(int $id): array;
}

