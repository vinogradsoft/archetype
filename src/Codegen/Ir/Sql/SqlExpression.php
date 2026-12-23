<?php
declare(strict_types=1);

namespace Archetype\Codegen\Ir\Sql;

/** @internal Immutable expression node. Positions refer to the decoded attribute, before PHP generation. */
final readonly class SqlExpression
{
    /** @param list<self> $operands */
    private function __construct(
        public ExpressionKind $kind,
        public int $offset,
        public array $operands = [],
        public ?string $path = null,
        public string|int|float|bool|null $literal = null,
        public ?string $decimal = null,
    ) {}

    public static function literal(int $offset, string|int|bool|null $value): self
    {
        return new self(ExpressionKind::Literal, $offset, literal: $value);
    }

    /** Keep the exact fractional token independent of PHP precision and serialize_precision. */
    public static function decimal(int $offset, string $digits): self
    {
        // Only numeric text can reach a source-code literal. Reject arbitrary IR input too.
        if (preg_match('/^-?(?:0|[1-9][0-9]*)\.[0-9]+$/D', $digits) !== 1) {
            throw new \LogicException('Expected a decimal literal');
        }
        $value = (float)$digits;
        if (!is_finite($value) || ($value === 0.0 && strpbrk($digits, '123456789') !== false)) {
            throw new \OutOfRangeException('decimal out of range');
        }
        return new self(ExpressionKind::Literal, $offset, literal: $value, decimal: $digits);
    }

    public static function path(int $offset, string $path): self
    {
        return new self(ExpressionKind::Path, $offset, path: $path);
    }

    public static function operation(ExpressionKind $kind, int $offset, self ...$operands): self
    {
        $valid = match ($kind) {
            ExpressionKind::Literal, ExpressionKind::Path => false,
            ExpressionKind::Group, ExpressionKind::Not, ExpressionKind::IsNull, ExpressionKind::IsNotNull,
            ExpressionKind::Trim, ExpressionKind::Upper => count($operands) === 1,
            ExpressionKind::Concat => count($operands) >= 2,
            default => count($operands) === 2,
        };
        if (!$valid) {
            throw new \LogicException("Invalid operands for '{$kind->value}'");
        }
        return new self($kind, $offset, array_values($operands));
    }

    /** @return list<string> Unique paths in first-use order. */
    public function getParams(): array
    {
        return array_values(array_unique($this->paths()));
    }

    /** @return list<string> All uses, including multiple reads within one expression. */
    public function paths(): array
    {
        $paths = [];
        $this->collect($paths);
        return $paths;
    }

    /** @param list<string> $paths */
    private function collect(array &$paths): void
    {
        if ($this->path !== null) {
            $paths[] = $this->path;
        }
        foreach ($this->operands as $operand) {
            $operand->collect($paths);
        }
    }

    public function getDirectParam(): ?string
    {
        return $this->ungrouped()->path;
    }

    public function isNullLiteral(): bool
    {
        $expr = $this->ungrouped();
        return $expr->kind === ExpressionKind::Literal && $expr->literal === null;
    }

    private function ungrouped(): self
    {
        $expr = $this;
        while ($expr->kind === ExpressionKind::Group) {
            $expr = $expr->operands[0];
        }
        return $expr;
    }
}
