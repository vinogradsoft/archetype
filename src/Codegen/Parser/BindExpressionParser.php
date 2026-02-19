<?php
declare(strict_types=1);

namespace Archetype\Codegen\Parser;

use Archetype\Codegen\Ir\Sql\SqlBindExpr;

final class BindExpressionParser
{
    private string $input = '';
    private int $pos = 0;
    private int $len = 0;

    public function parse(string $input): SqlBindExpr
    {
        $this->input = $input;
        $this->pos = 0;
        $this->len = strlen($input);

        [$php, $params] = $this->parseExpression(null);
        $this->skipWhitespace();
        if (!$this->eof()) {
            throw new MapperParseException("Invalid bind expression near: " . $this->near());
        }
        $params = array_values(array_unique($params));
        return new SqlBindExpr($php, $params);
    }

    /**
     * @return array{0:string,1:string[]}
     */
    private function parseExpression(?string $stopChar): array
    {
        $terms = [];
        $params = [];
        $expectTerm = true;

        while (true) {
            $this->skipWhitespace();
            if ($this->eof() || ($stopChar !== null && $this->peek() === $stopChar)) {
                break;
            }

            if ($expectTerm) {
                [$term, $termParams] = $this->parseTerm();
                $terms[] = $term;
                $params = [...$params, ...$termParams];
                $expectTerm = false;
                continue;
            }

            $ch = $this->peek();
            if ($ch === '+' || $ch === '.') {
                $this->pos++;
                $expectTerm = true;
                continue;
            }

            throw new MapperParseException("Invalid bind expression near: " . $this->near());
        }

        if ($terms === []) {
            throw new MapperParseException('Empty bind expression');
        }
        if ($expectTerm) {
            throw new MapperParseException('Invalid bind expression: trailing operator');
        }

        $php = implode(' . ', $terms);
        return [$php, $params];
    }

    /**
     * @return array{0:string,1:string[]}
     */
    private function parseTerm(): array
    {
        $this->skipWhitespace();
        if ($this->eof()) {
            throw new MapperParseException('Invalid bind expression: expected term');
        }

        $ch = $this->peek();
        if ($ch === "'") {
            return [$this->parseStringLiteral(), []];
        }

        if ($ch === '-' || ctype_digit($ch)) {
            $number = $this->parseNumber();
            return [$number, []];
        }

        if ($this->isIdentStart($ch)) {
            $ident = $this->parseIdentifier();
            $lower = strtolower($ident);
            if ($lower === 'null' || $lower === 'true' || $lower === 'false') {
                return [$lower, []];
            }

            $this->skipWhitespace();
            if (!$this->eof() && $this->peek() === '(') {
                return $this->parseFunctionCall($ident);
            }

            return ['$' . str_replace('.', '->', $ident), [$ident]];
        }

        throw new MapperParseException("Invalid bind expression near: " . $this->near());
    }

    /**
     * @return array{0:string,1:string[]}
     */
    private function parseFunctionCall(string $name): array
    {
        $lower = strtolower($name);
        if (!in_array($lower, ['trim', 'upper'], true)) {
            throw new MapperParseException("Unsupported bind function: {$name}");
        }
        $this->pos++; // (
        [$expr, $params] = $this->parseExpression(')');
        $this->skipWhitespace();
        if ($this->eof() || $this->peek() !== ')') {
            throw new MapperParseException("Unterminated function call in bind expression near: " . $this->near());
        }
        $this->pos++; // )

        $php = $lower === 'trim'
            ? "trim({$expr})"
            : "strtoupper({$expr})";

        return [$php, $params];
    }

    private function parseStringLiteral(): string
    {
        $this->pos++;
        $value = '';
        while (!$this->eof()) {
            $ch = $this->input[$this->pos];
            if ($ch === "'") {
                if (($this->pos + 1) < $this->len && $this->input[$this->pos + 1] === "'") {
                    $value .= "'";
                    $this->pos += 2;
                    continue;
                }
                $this->pos++;
                return var_export($value, true);
            }
            $value .= $ch;
            $this->pos++;
        }

        throw new MapperParseException('Unterminated string literal in bind expression');
    }

    private function parseNumber(): string
    {
        $start = $this->pos;
        if ($this->peek() === '-') {
            $this->pos++;
        }
        while (!$this->eof() && ctype_digit($this->peek())) {
            $this->pos++;
        }
        if (!$this->eof() && $this->peek() === '.') {
            $this->pos++;
            while (!$this->eof() && ctype_digit($this->peek())) {
                $this->pos++;
            }
        }

        $value = substr($this->input, $start, $this->pos - $start);
        if ($value === '-' || $value === '' || $value === '-.') {
            throw new MapperParseException("Invalid number in bind expression near: " . $this->near());
        }
        return $value;
    }

    private function parseIdentifier(): string
    {
        $start = $this->pos;
        $this->pos++;
        while (!$this->eof()) {
            $ch = $this->peek();
            if ($this->isIdentPart($ch)) {
                $this->pos++;
                continue;
            }
            if ($ch === '.' && ($this->pos + 1) < $this->len) {
                $next = $this->input[$this->pos + 1];
                if ($this->isIdentStart($next)) {
                    $this->pos++;
                    continue;
                }
            }
            break;
        }
        return substr($this->input, $start, $this->pos - $start);
    }

    private function skipWhitespace(): void
    {
        while (!$this->eof() && ctype_space($this->peek())) {
            $this->pos++;
        }
    }

    private function isIdentStart(string $ch): bool
    {
        return ctype_alpha($ch) || $ch === '_';
    }

    private function isIdentPart(string $ch): bool
    {
        return ctype_alnum($ch) || $ch === '_';
    }

    private function peek(): string
    {
        return $this->input[$this->pos];
    }

    private function eof(): bool
    {
        return $this->pos >= $this->len;
    }

    private function near(): string
    {
        return substr($this->input, $this->pos, 16);
    }
}
