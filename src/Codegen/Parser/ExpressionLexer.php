<?php
declare(strict_types=1);

namespace Archetype\Codegen\Parser;

use Archetype\Codegen\Analysis\PropertyPath;
use Archetype\Codegen\Ir\Sql\SqlExpression;
use Archetype\Codegen\MappingException;

/** @internal One-token lookahead. Bind allows signed numbers and uses a dot for concatenation. */
final class ExpressionLexer
{
    private const int MAX_NESTING = 64;
    private const string IDENTIFIER = '[A-Za-z_][A-Za-z0-9_]*+';
    // A dot belongs to a path only when followed by a member name. In bind it can also concatenate.
    private const string PATH = '/\G' . self::IDENTIFIER . '(?:\.' . self::IDENTIFIER . ')*+/';

    private int $cursor = 0;
    private int $nesting = 0;
    public private(set) int $offset;
    public private(set) string $token;
    private string $name = '';
    private ?SqlExpression $literal = null;

    public function __construct(private readonly string $input, private readonly bool $bind)
    {
        $this->advance();
    }

    public function advance(): void
    {
        $this->cursor += strspn($this->input, " \t\r\n\v\f", $this->cursor);
        $this->offset = $this->cursor;
        $this->literal = null;
        $ch = $this->input[$this->cursor] ?? '';
        if ($ch === '') {
            $this->token = 'end';
        } elseif ($ch === "'") {
            $this->token = 'literal';
            $this->literal = SqlExpression::literal($this->offset, $this->stringLiteral());
        } elseif (ctype_digit($ch) || ($this->bind && $ch === '-')) {
            $this->token = 'literal';
            $this->literal = DecimalLiteral::read($this->input, $this->cursor, $this->bind);
        } elseif ($ch === '(' || $ch === ')' || ($this->bind && ($ch === '+' || $ch === '.'))) {
            $this->token = $ch;
            ++$this->cursor;
        } elseif (!$this->bind && str_contains('!=<>', $ch)) {
            ++$this->cursor;
            if (($this->input[$this->cursor] ?? '') === '=') {
                $ch .= '=';
                ++$this->cursor;
            }
            if ($ch === '=') {
                throw $this->error('Invalid "="');
            }
            $this->token = $ch;
        } elseif (preg_match(self::PATH, $this->input, $match, offset: $this->cursor) === 1) {
            $this->identifier($match[0]);
        } else {
            throw $this->error("Unexpected character '{$ch}'");
        }
    }

    public function takeLiteral(): SqlExpression
    {
        $node = $this->literal ?? throw $this->error('Expected a literal');
        $this->advance();
        return $node;
    }

    public function takeName(): string
    {
        $name = $this->name;
        $this->expect('name');
        return $name;
    }

    public function expect(string $token): void
    {
        if ($this->token !== $token) {
            throw $this->error('Unexpected token');
        }
        $this->advance();
    }

    /** The XML depth limit does not apply to expressions inside attributes. */
    public function enterNesting(): void
    {
        if ($this->nesting >= self::MAX_NESTING) {
            throw $this->error('Nesting exceeds ' . self::MAX_NESTING . ' levels');
        }
        ++$this->nesting;
    }

    public function leaveNesting(): void
    {
        --$this->nesting;
    }

    public function error(string $message): MappingException
    {
        $kind = $this->bind ? 'bind' : 'test';
        return new MappingException("{$message} in {$kind} expression '{$this->input}' at offset {$this->offset}");
    }

    private function stringLiteral(): string
    {
        $start = ++$this->cursor;
        while (($quote = strpos($this->input, "'", $this->cursor)) !== false) {
            // Each pair escapes an apostrophe. An odd run also ends the literal.
            $count = strspn($this->input, "'", $quote);
            $this->cursor = $quote + $count;
            if ($count % 2 === 1) {
                $raw = substr($this->input, $start, $this->cursor - $start - 1);
                return str_replace("''", "'", $raw);
            }
        }
        throw $this->error('Unterminated string');
    }

    private function identifier(string $name): void
    {
        $this->cursor += strlen($name);
        $word = strtolower($name);
        if (!$this->bind && ($word === 'and' || $word === 'or')) {
            $this->token = $word;
        } elseif (in_array($word, ['null', 'true', 'false'], true)) {
            $this->token = 'literal';
            $this->literal = SqlExpression::literal($this->offset, $word === 'null' ? null : $word === 'true');
        } else {
            if (str_contains($name, '.')) {
                PropertyPath::split($name, $this->bind ? 'bind' : 'test expression');
            }
            $this->token = 'name';
            $this->name = $name;
        }
    }
}
