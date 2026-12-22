<?php
declare(strict_types=1);

namespace Archetype\Codegen\Parser;

use Archetype\Codegen\Ir\Sql\ExpressionKind;
use Archetype\Codegen\Ir\Sql\SqlExpression;

final class BindExpressionParser
{
    public function parse(string $input): SqlExpression
    {
        $tokens = new ExpressionLexer($input, bind: true);
        $result = $this->expression($tokens);
        $tokens->expect('end');
        return $result;
    }

    private function expression(ExpressionLexer $tokens): SqlExpression
    {
        $terms = [$this->term($tokens)];
        $offset = $tokens->offset;
        while ($tokens->token === '.' || $tokens->token === '+') {
            $tokens->advance();
            $terms[] = $this->term($tokens);
        }
        return count($terms) === 1 ? $terms[0] : SqlExpression::operation(ExpressionKind::Concat, $offset, ...$terms);
    }

    private function term(ExpressionLexer $tokens): SqlExpression
    {
        $offset = $tokens->offset;
        if ($tokens->token === 'literal') {
            return $tokens->takeLiteral();
        }
        $name = $tokens->takeName();
        if ($tokens->token !== '(') {
            return SqlExpression::path($offset, $name);
        }
        $kind = match (strtolower($name)) {
            'upper' => ExpressionKind::Upper,
            'trim' => ExpressionKind::Trim,
            default => throw $tokens->error("Unsupported bind function: {$name}"),
        };
        $tokens->enterNesting();
        $tokens->advance();
        $argument = $this->expression($tokens);
        $tokens->expect(')');
        $tokens->leaveNesting();
        return SqlExpression::operation($kind, $offset, $argument);
    }
}
