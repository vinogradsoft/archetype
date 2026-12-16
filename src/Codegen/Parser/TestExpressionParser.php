<?php
declare(strict_types=1);

namespace Archetype\Codegen\Parser;

use Archetype\Codegen\Ir\Sql\SqlTestExpr;

final class TestExpressionParser
{
    private const string T_EOF = 'EOF';
    private const string T_IDENT = 'IDENT';
    private const string T_NUMBER = 'NUMBER';
    private const string T_STRING = 'STRING';
    private const string T_NULL = 'NULL';
    private const string T_TRUE = 'TRUE';
    private const string T_FALSE = 'FALSE';
    private const string T_AND = 'AND';
    private const string T_OR = 'OR';
    private const string T_NOT = 'NOT';
    private const string T_EQ = 'EQ';
    private const string T_NEQ = 'NEQ';
    private const string T_GT = 'GT';
    private const string T_GTE = 'GTE';
    private const string T_LT = 'LT';
    private const string T_LTE = 'LTE';
    private const string T_LPAREN = 'LPAREN';
    private const string T_RPAREN = 'RPAREN';

    /** @var array<int,array{type:string,value?:string}> */
    private array $tokens = [];
    private int $pos = 0;

    public function parse(string $expr): SqlTestExpr
    {
        $expr = trim($expr);
        if ($expr === '') {
            throw new MapperParseException('Empty test expression');
        }

        $this->tokens = $this->tokenize($expr);
        $this->pos = 0;

        [$php, $params] = $this->parseOr();
        $tok = $this->peek();
        if ($tok['type'] !== self::T_EOF) {
            throw new MapperParseException('Unexpected token in test expression');
        }

        $params = array_values(array_unique($params));
        // With a valid grammar, grouping alone leaves a bare parameter reference.
        $directParam = count($params) === 1 && array_all($this->tokens, static fn(array $token): bool =>
            in_array($token['type'], [self::T_IDENT, self::T_LPAREN, self::T_RPAREN, self::T_EOF], true)
        );
        return new SqlTestExpr($php, $params, $directParam);
    }

    /**
     * @return array{0:string,1:string[]}
     */
    private function parseOr(): array
    {
        [$left, $params] = $this->parseAnd();
        while ($this->match(self::T_OR)) {
            [$right, $rParams] = $this->parseAnd();
            $left = '(' . $left . ' || ' . $right . ')';
            $params = [...$params, ...$rParams];
        }
        return [$left, $params];
    }

    /**
     * @return array{0:string,1:string[]}
     */
    private function parseAnd(): array
    {
        [$left, $params] = $this->parseComparison();
        while ($this->match(self::T_AND)) {
            [$right, $rParams] = $this->parseComparison();
            $left = '(' . $left . ' && ' . $right . ')';
            $params = [...$params, ...$rParams];
        }
        return [$left, $params];
    }

    /**
     * @return array{0:string,1:string[]}
     */
    private function parseComparison(): array
    {
        [$left, $params] = $this->parseUnary();
        $tok = $this->peek();
        $op = match ($tok['type']) {
            self::T_EQ => '==',
            self::T_NEQ => '!=',
            self::T_GT => '>',
            self::T_GTE => '>=',
            self::T_LT => '<',
            self::T_LTE => '<=',
            default => null,
        };
        if ($op === null) {
            return [$left, $params];
        }
        $this->pos++;
        [$right, $rParams] = $this->parseUnary();
        $expr = '(' . $left . ' ' . $op . ' ' . $right . ')';
        return [$expr, [...$params, ...$rParams]];
    }

    /**
     * @return array{0:string,1:string[]}
     */
    private function parseUnary(): array
    {
        if ($this->match(self::T_NOT)) {
            [$expr, $params] = $this->parseUnary();
            return ['(!' . $expr . ')', $params];
        }
        return $this->parsePrimary();
    }

    /**
     * @return array{0:string,1:string[]}
     */
    private function parsePrimary(): array
    {
        $tok = $this->peek();
        switch ($tok['type']) {
            case self::T_LPAREN:
                $this->pos++;
                [$expr, $params] = $this->parseOr();
                $this->expect(self::T_RPAREN);
                return ['(' . $expr . ')', $params];
            case self::T_IDENT:
                $this->pos++;
                $name = $tok['value'] ?? '';
                return ['$' . str_replace('.', '->', $name), [$name]];
            case self::T_NULL:
                $this->pos++;
                return ['null', []];
            case self::T_TRUE:
                $this->pos++;
                return ['true', []];
            case self::T_FALSE:
                $this->pos++;
                return ['false', []];
            case self::T_NUMBER:
                $this->pos++;
                return [$tok['value'] ?? '0', []];
            case self::T_STRING:
                $this->pos++;
                return [var_export($tok['value'] ?? '', true), []];
            default:
                throw new MapperParseException('Unexpected token in test expression');
        }
    }

    private function match(string $type): bool
    {
        if ($this->peek()['type'] === $type) {
            $this->pos++;
            return true;
        }
        return false;
    }

    private function expect(string $type): void
    {
        $tok = $this->peek();
        if ($tok['type'] !== $type) {
            throw new MapperParseException('Unexpected token in test expression');
        }
        $this->pos++;
    }

    /**
     * @return array{type:string,value?:string}
     */
    private function peek(): array
    {
        return $this->tokens[$this->pos] ?? ['type' => self::T_EOF];
    }

    /**
     * @return array<int,array{type:string,value?:string}>
     */
    private function tokenize(string $expr): array
    {
        $tokens = [];
        $len = strlen($expr);
        $i = 0;

        while ($i < $len) {
            $ch = $expr[$i];
            if (ctype_space($ch)) {
                $i++;
                continue;
            }
            if ($ch === '(') {
                $tokens[] = ['type' => self::T_LPAREN];
                $i++;
                continue;
            }
            if ($ch === ')') {
                $tokens[] = ['type' => self::T_RPAREN];
                $i++;
                continue;
            }
            if ($ch === '!') {
                if ($i + 1 < $len && $expr[$i + 1] === '=') {
                    $tokens[] = ['type' => self::T_NEQ];
                    $i += 2;
                } else {
                    $tokens[] = ['type' => self::T_NOT];
                    $i++;
                }
                continue;
            }
            if ($ch === '=') {
                if ($i + 1 < $len && $expr[$i + 1] === '=') {
                    $tokens[] = ['type' => self::T_EQ];
                    $i += 2;
                    continue;
                }
                throw new MapperParseException('Invalid "=" in test expression');
            }
            if ($ch === '>') {
                if ($i + 1 < $len && $expr[$i + 1] === '=') {
                    $tokens[] = ['type' => self::T_GTE];
                    $i += 2;
                } else {
                    $tokens[] = ['type' => self::T_GT];
                    $i++;
                }
                continue;
            }
            if ($ch === '<') {
                if ($i + 1 < $len && $expr[$i + 1] === '=') {
                    $tokens[] = ['type' => self::T_LTE];
                    $i += 2;
                } else {
                    $tokens[] = ['type' => self::T_LT];
                    $i++;
                }
                continue;
            }
            if ($ch === "'") {
                $i++;
                $value = '';
                $closed = false;
                while ($i < $len) {
                    $c = $expr[$i];
                    if ($c === "'") {
                        if ($i + 1 < $len && $expr[$i + 1] === "'") {
                            $value .= "'";
                            $i += 2;
                            continue;
                        }
                        $i++;
                        $closed = true;
                        break;
                    }
                    $value .= $c;
                    $i++;
                }
                if (!$closed) {
                    throw new MapperParseException('Unterminated string in test expression');
                }
                $tokens[] = ['type' => self::T_STRING, 'value' => $value];
                continue;
            }
            if (ctype_digit($ch)) {
                $start = $i;
                $i++;
                while ($i < $len && (ctype_digit($expr[$i]) || $expr[$i] === '.')) {
                    $i++;
                }
                $num = substr($expr, $start, $i - $start);
                $tokens[] = ['type' => self::T_NUMBER, 'value' => $num];
                continue;
            }
            if (ctype_alpha($ch) || $ch === '_') {
                $start = $i;
                $i++;
                while ($i < $len) {
                    $c = $expr[$i];
                    if (ctype_alnum($c) || $c === '_') {
                        $i++;
                        continue;
                    }
                    if ($c === '.' && $i + 1 < $len && (ctype_alpha($expr[$i + 1]) || $expr[$i + 1] === '_')) {
                        $i++;
                        continue;
                    }
                    break;
                }
                $ident = substr($expr, $start, $i - $start);
                $lower = strtolower($ident);
                $type = match ($lower) {
                    'and' => self::T_AND,
                    'or' => self::T_OR,
                    'null' => self::T_NULL,
                    'true' => self::T_TRUE,
                    'false' => self::T_FALSE,
                    default => self::T_IDENT,
                };
                $tok = ['type' => $type];
                if ($type === self::T_IDENT) {
                    $tok['value'] = $ident;
                }
                $tokens[] = $tok;
                continue;
            }
            throw new MapperParseException('Unexpected character in test expression: ' . $ch);
        }

        $tokens[] = ['type' => self::T_EOF];
        return $tokens;
    }
}
