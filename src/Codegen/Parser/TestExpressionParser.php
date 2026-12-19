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
        return SqlExpression::operation($kind, $offset, $left, $this->unary($tokens));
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
        $tokens->advance();
        if ($type === '(') {
            $inner = $this->parseOr($tokens);
            $tokens->expect(')');
            return SqlExpression::operation(ExpressionKind::Group, $offset, $inner);
        }
        return SqlExpression::operation(ExpressionKind::Not, $offset, $this->unary($tokens));
    }
}
