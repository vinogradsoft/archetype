<?php
declare(strict_types=1);

namespace Test\Unit;

use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use PHPUnit\Framework\TestCase;

/** @group architecture */
final class SqlKeywordCoverageTest extends TestCase
{
    // Both the role and the spelling matter. Keep this review list independent of production constants.
    private const array ROLES = [
        'SqlBoundSelect::parse' => 'AND AS FROM SELECT WHERE',
        'SqlBoundUpdate::matchesRead' => 'EXCEPT FROM INTERSECT JOIN LIMIT ORDER SELECT UNION WHERE',
        'SqlBoundUpdate::parse' => 'AND SET UPDATE WHERE',
        'SqlBoundUpdate::tokens' => 'FROM UPDATE',
        'SqlBoundaries::EXPECT_OPERAND' => 'AND AS BETWEEN BY CASE COLLATE DELETE DISTINCT ELSE ESCAPE FROM IN INSERT '
            . 'INTO IS JOIN LIKE NOT ON OR SELECT SET THEN UPDATE USING WHEN XOR',
        'SqlBoundaries::PHRASES' => 'BY CONFLICT DUPLICATE FETCH FIRST FOR GROUP IN KEY LOCK MODE NEXT NO ON ORDER SHARE UPDATE',
        'SqlBoundaries::STRUCTURAL' => 'DELETE EXCEPT FETCH FOR FROM GROUP HAVING INSERT INTERSECT LIMIT LOCK '
            . 'OFFSET ON OR ORDER OVER RETURNING SELECT SET UNION UPDATE WHERE WINDOW XOR',
        'SqlBoundaries::clausePositions' => 'ALL AS CONFLICT DISTINCT FROM GROUP INSERT JOIN LIMIT OFFSET ON OR ORDER OVER SET UPDATE WHERE WINDOW',
        'SqlBoundaries::windowName' => 'OFFSET',
        'SqlClauses::appendConjunct' => 'WHERE',
        'SqlClauses::appendOrderByClauses' => 'BY ORDER',
        'SqlClauses::appendPageBounds' => 'LIMIT OFFSET',
        'SqlClauses::appendReturningClause' => 'RETURNING',
        'SqlClauses::appendSetAssignment' => 'SET',
        'SqlClauses::applyInsertPolicy' => 'DEFAULT INSERT INTO ROW SELECT SET VALUE VALUES',
        'SqlClauses::applyKeyset' => 'BY ORDER WHERE',
        'SqlClauses::applyProjection' => 'BY GROUP',
        'SqlClauses::assertKeysetSource' => 'EXCEPT FETCH INTERSECT LIMIT OFFSET ORDER UNION',
        'SqlClauses::assertPredicate' => 'EXCEPT INTERSECT UNION',
        'SqlClauses::conflictInsertionPoint' => 'CONFLICT ON',
        'SqlClauses::hasDisjunction' => 'OR XOR',
        'SqlClauses::insertConjunct' => 'AND WHERE',
        'SqlClauses::insertOrder' => 'BY ORDER',
        'SqlClauses::joinConditions' => 'AND',
        'SqlClauses::withBounds' => 'LIMIT OFFSET',
        'SqlDml::insertColumns' => 'DEFAULT ON RETURNING SELECT VALUE VALUES WITH',
        'SqlDml::parse' => 'DELETE INSERT UPDATE USING WITH',
        'SqlDml::target' => 'AS DELETE FROM INSERT INTO ONLY SELECT UPDATE WITH',
        'SqlFragments::applySet' => 'SET',
        'SqlFragments::applyWhere' => 'AND OR WHERE',
        'SqlIdentifiers::BARE_VALUES' => 'CURRENT_CATALOG CURRENT_DATE CURRENT_ROLE CURRENT_SCHEMA CURRENT_TIME CURRENT_TIMESTAMP '
            . 'CURRENT_USER FALSE LOCALTIME LOCALTIMESTAMP NULL SESSION_USER SYSTEM_USER TRUE UNKNOWN USER UTC_DATE UTC_TIME UTC_TIMESTAMP',
        'SqlIdentifiers::RESERVED' => 'ALL AND ANY AS ASC BETWEEN BY CASE COLLATE DEFAULT DELETE DESC DISTINCT DIV ELSE END ESCAPE '
            . 'EXCEPT EXISTS FETCH FIRST FOR FROM GLOB GROUP HAVING ILIKE IN INSERT INTERSECT INTO IS ISNULL JOIN LAST LIKE LIMIT LOCK '
            . 'MATCH MOD NOT NOTNULL NULLS OFFSET ON OR ORDER OVER REGEXP RETURNING RLIKE SELECT SET SOME TABLE THEN UNION UPDATE USING '
            . 'VALUES WHEN WHERE WINDOW WITH XOR',
        'SqlIdentifiers::UNQUALIFIED' => 'CURRENT_CATALOG CURRENT_DATE CURRENT_ROLE CURRENT_SCHEMA CURRENT_TIME CURRENT_TIMESTAMP '
            . 'CURRENT_USER FALSE IGNORE LOCALTIME LOCALTIMESTAMP LOW_PRIORITY NULL ONLY SESSION_USER SYSTEM_USER TRUE UNKNOWN USER '
            . 'UTC_DATE UTC_TIME UTC_TIMESTAMP',
        'SqlIdentifiers::formatList' => 'AS ASC DESC FIRST LAST NULLS',
        'SqlKeywords::CLAUSES' => 'EXCEPT HAVING INTERSECT LIMIT RETURNING UNION WHERE',
        'SqlKeywords::DISJUNCTIONS' => 'OR XOR',
        'SqlKeywords::MYSQL_UPDATE_MODIFIERS' => 'IGNORE LOW_PRIORITY',
        'SqlKeywords::OPERAND_PREFIXES' => 'AND AS BETWEEN BY CASE COLLATE DELETE DISTINCT ELSE ESCAPE FROM IN INSERT '
            . 'INTO IS JOIN LIKE NOT ON OR SELECT SET THEN UPDATE USING WHEN XOR',
        'SqlKeywords::PHRASE_STARTS' => 'FETCH FOR GROUP LOCK ORDER',
        'SqlKeywords::SET_OPERATORS' => 'EXCEPT INTERSECT UNION',
        'SqlKeywords::STATEMENTS' => 'DELETE INSERT SELECT UPDATE',
        'SqlKeywords::TARGET_MODIFIERS' => 'IGNORE LOW_PRIORITY ONLY',
        'SqlKeywords::WINDOW_WORDS' => 'OVER WINDOW',
    ];

    public function testEachGrammarRoleHasAnExplicitNameDecision(): void
    {
        $expected = self::ROLES;
        ksort($expected);
        $actual = $this->roles();
        self::assertSame($expected, $actual, 'Review SQL words in the changed role and the portable name tests');
        $words = array_unique(explode(' ', implode(' ', $actual)));
        self::assertEqualsCanonicalizing($words, array_keys(iterator_to_array(SqlIdentifierWordsTest::names())));
    }

    /** @return array<string, string> */
    private function roles(): array
    {
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $finder = new NodeFinder();
        $roles = [];
        foreach (glob(dirname(__DIR__, 2) . '/src/Sql/*.php') as $file) {
            $nodes = $parser->parse(file_get_contents($file));
            foreach ($finder->findInstanceOf($nodes, Node\Stmt\Class_::class) as $class) {
                $name = $class->name->toString();
                $type = new \ReflectionClass('Archetype\\Sql\\' . $name);
                foreach ($type->getConstants() as $role => $values) {
                    if (is_string($values) && preg_match('/^[A-Z_]+(?: [A-Z_]+)*$/D', $values)) {
                        $values = [$values];
                    }
                    if (is_array($values)) {
                        self::collect($roles, "$name::$role", array_merge(array_keys($values), array_values($values)));
                    }
                }
                foreach ($class->getMethods() as $method) {
                    $strings = $finder->findInstanceOf($method, Node\Scalar\String_::class);
                    self::collect($roles, "$name::{$method->name}", array_column($strings, 'value'));
                }
            }
        }
        ksort($roles);
        return $roles;
    }

    private static function collect(array &$roles, string $role, array $values): void
    {
        $words = [];
        foreach ($values as $text) {
            // Fast keyword prefilters use the same upper-case words in regex alternatives.
            if (is_string($text) && str_starts_with($text, '/') && str_ends_with($text, '/i')) {
                preg_match_all('/[A-Z][A-Z_]+/', $text, $matches);
                $text = implode(' ', $matches[0]);
            }
            // Complete tokens and multi-word clauses. Exclude punctuation, diagnostics and the E string prefix.
            if (is_string($text) && preg_match('/^[A-Z][A-Z0-9_]+(?: [A-Z][A-Z0-9_]+)*$/D', trim($text))) {
                foreach (explode(' ', trim($text)) as $word) {
                    $words[$word] = true;
                }
            }
        }
        if ($words !== []) {
            ksort($words);
            $roles[$role] = implode(' ', array_keys($words));
        }
    }
}
