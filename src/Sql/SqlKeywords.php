<?php
declare(strict_types=1);

namespace Archetype\Sql;

/** @internal Roles shared by clause recognition and portable, unquoted name validation. */
final class SqlKeywords
{
    public const array DISJUNCTIONS = ['OR' => true, 'XOR' => true, '||' => true];
    public const array SET_OPERATORS = ['UNION' => 'setOperator', 'INTERSECT' => 'setOperator', 'EXCEPT' => 'setOperator'];
    public const array STATEMENTS = ['SELECT' => true, 'UPDATE' => true, 'INSERT' => true, 'DELETE' => true];
    public const array CLAUSES = [
        'WHERE' => 'where', 'LIMIT' => 'limit', 'HAVING' => 'having', 'RETURNING' => 'returning',
    ] + self::SET_OPERATORS;

    public const array OPERAND_PREFIXES = [
        'FROM' => true, 'SET' => true, 'ON' => true, 'DISTINCT' => true, 'AS' => true, 'JOIN' => true,
        'USING' => true, 'IN' => true, 'ESCAPE' => true, 'WHEN' => true, 'INTO' => true, 'BY' => true,
        'AND' => true, 'NOT' => true, 'IS' => true, 'LIKE' => true, 'BETWEEN' => true, 'COLLATE' => true,
        'THEN' => true, 'ELSE' => true, 'CASE' => true,
    ] + self::DISJUNCTIONS + self::STATEMENTS;

    public const array PHRASE_STARTS = [
        'GROUP' => true, 'ORDER' => true, 'FOR' => true, 'LOCK' => true, 'FETCH' => true,
    ];
    public const array WINDOW_WORDS = ['WINDOW' => true, 'OVER' => true];

    // The order of MySQL modifiers matters when parsing an UPDATE target.
    public const array MYSQL_UPDATE_MODIFIERS = ['LOW_PRIORITY' => true, 'IGNORE' => true];
    public const array TARGET_MODIFIERS = ['ONLY' => true] + self::MYSQL_UPDATE_MODIFIERS;
}
