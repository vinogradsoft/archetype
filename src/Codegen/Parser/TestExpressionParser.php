<?php
declare(strict_types=1);

namespace Archetype\Codegen\Parser;

use Archetype\Codegen\Ir\Sql\ExpressionKind;
use Archetype\Codegen\Ir\Sql\SqlExpression;

final class TestExpressionParser
{
    public function parse(string $expr): SqlExpression
    {
        $tokens = new ExpressionLexer($expr, bind: false);
        if ($tokens->token === 'end') {
            throw $tokens->error('Empty input');
        }
        $result = $this->parseOr($tokens);
        $tokens->expect('end');
        return $result;
    }

    private function parseOr(ExpressionLexer $tokens): SqlExpression
    {
        $left = $this->parseAnd($tokens);
        while ($tokens->token === 'or') {
            $offset = $tokens->offset;
            $tokens->advance();
            $left = SqlExpression::operation(ExpressionKind::Or, $offset, $left, $this->parseAnd($tokens));
        }
        return $left;
    }

    private function parseAnd(ExpressionLexer $tokens): SqlExpression
    {
        $left = $this->comparison($tokens);
        while ($tokens->token === 'and') {
            $offset = $tokens->offset;
            $tokens->advance();
            $left = SqlExpression::operation(ExpressionKind::And, $offset, $left, $this->comparison($tokens));
        }
        return $left;
    }

    private function comparison(ExpressionLexer $tokens): SqlExpression
    {
        $left = $this->unary($tokens);
        if (!in_array($tokens->token, ['==', '!=', '<', '<=', '>', '>='], true)) {
            return $left;
        }
        $offset = $tokens->offset;
        $kind = ExpressionKind::from($tokens->token);
        $tokens->advance();
        $right = $this->unary($tokens);
        // A loose PHP comparison with null would drop predicates for values such as 0 and false.
        $nullTest = match ($kind) {
            ExpressionKind::Equal => ExpressionKind::IsNull,
            ExpressionKind::NotEqual => ExpressionKind::IsNotNull,
            default => null,
        };
        if ($nullTest !== null) {
            if ($right->isNullLiteral()) {
                return SqlExpression::operation($nullTest, $offset, $left);
            }
            if ($left->isNullLiteral()) {
                return SqlExpression::operation($nullTest, $offset, $right);
            }
        }
        return SqlExpression::operation($kind, $offset, $left, $right);
    }

    private function unary(ExpressionLexer $tokens): SqlExpression
    {
        $offset = $tokens->offset;
        $type = $tokens->token;
        if ($type === 'literal') {
            return $tokens->takeLiteral();
        }
        if ($type === 'name') {
            return SqlExpression::path($offset, $tokens->takeName());
        }
        if ($type !== '(' && $type !== '!') {
            throw $tokens->error('Unexpected token');
        }
        $tokens->enterNesting();
        $tokens->advance();
        if ($type === '(') {
            $inner = $this->parseOr($tokens);
            $tokens->expect(')');
            $kind = ExpressionKind::Group;
        } else {
            $inner = $this->unary($tokens);
            $kind = ExpressionKind::Not;
        }
        $tokens->leaveNesting();
        return SqlExpression::operation($kind, $offset, $inner);
    }
}
