<?php
declare(strict_types=1);

namespace Archetype\Diagnostics;

use Archetype\Codegen\Analysis\SqlVisitor;
use Archetype\Codegen\Ir\Sql\ExpressionKind;
use Archetype\Codegen\Ir\Sql\SqlBindNode;
use Archetype\Codegen\Ir\Sql\SqlChooseNode;
use Archetype\Codegen\Ir\Sql\SqlExpression;
use Archetype\Codegen\Ir\Sql\SqlForeachNode;
use Archetype\Codegen\Ir\Sql\SqlIfNode;
use Archetype\Codegen\Ir\Sql\SqlNode;
use Archetype\Codegen\Ir\Sql\SqlSetNode;
use Archetype\Codegen\Ir\Sql\SqlTextNode;
use Archetype\Codegen\Ir\Sql\SqlTrimNode;
use Archetype\Codegen\Ir\Sql\SqlWhenNode;
use Archetype\Codegen\Ir\Sql\SqlWhereNode;

/**
 * @internal Selected fragments before evaluating tests or allocating per-iteration placeholders.
 * @extends SqlVisitor<array<string,mixed>>
 */
final class SqlNodeExplanation extends SqlVisitor
{
    /**
     * @param SqlNode[] $nodes
     * @return list<array<string,mixed>>
     */
    public static function describe(array $nodes): array
    {
        return (new self())->block($nodes);
    }

    /**
     * @param SqlNode[] $nodes
     * @return list<array<string,mixed>>
     */
    private function block(array $nodes): array
    {
        return array_values(array_map($this->visit(...), $nodes));
    }

    protected function text(SqlTextNode $node): array
    {
        return [
            'kind' => 'text', 'template' => $node->getSql(),
            'inputs' => $node->getParams(), 'textInputs' => $node->getTextParams(),
        ];
    }

    protected function bind(SqlBindNode $node): array
    {
        return [
            'kind' => 'bind', 'name' => $node->getName(),
            'expression' => self::expression($node->getExpr()), 'inputs' => $node->getExpr()->getParams(),
        ];
    }

    protected function condition(SqlIfNode|SqlWhenNode $node): array
    {
        return [
            'kind' => $node instanceof SqlIfNode ? 'if' : 'when',
            'test' => self::expression($node->getTest()), 'inputs' => $node->getTest()->getParams(),
            'children' => $this->block($node->getChildren()),
        ];
    }

    protected function choice(SqlChooseNode $node): array
    {
        return [
            'kind' => 'choose', 'when' => array_values(array_map($this->condition(...), $node->getWhens())),
            'otherwise' => $node->getOtherwise() === null ? null : $this->block($node->getOtherwise()),
        ];
    }

    protected function loop(SqlForeachNode $node): array
    {
        return [
            'kind' => 'foreach', 'collection' => $node->getCollection(),
            'item' => $node->getItem(), 'index' => $node->getIndex(),
            'open' => $node->getOpen(), 'separator' => $node->getSeparator(), 'close' => $node->getClose(),
            'emptyMode' => $node->getEmptyMode(),
            'empty' => $node->getEmptySql() === null ? null : $this->text($node->getEmptySql()),
            'children' => $this->block($node->getChildren()),
        ];
    }

    protected function clause(SqlSetNode|SqlWhereNode|SqlTrimNode $node): array
    {
        if ($node instanceof SqlTrimNode) {
            return [
                'kind' => 'trim', 'prefix' => $node->getPrefix(), 'suffix' => $node->getSuffix(),
                'prefixOverrides' => $node->getPrefixOverrides(), 'suffixOverrides' => $node->getSuffixOverrides(),
                'children' => $this->block($node->getChildren()),
            ];
        }
        return [
            'kind' => $node instanceof SqlSetNode ? 'set' : 'where',
            'children' => $this->block($node->getChildren()),
        ];
    }

    private static function expression(SqlExpression $expr): string
    {
        $args = array_map(self::expression(...), $expr->operands);
        return match ($expr->kind) {
            ExpressionKind::Path => (string)$expr->path,
            ExpressionKind::Literal => match (true) {
                is_string($expr->literal) => "'" . str_replace("'", "''", $expr->literal) . "'",
                $expr->literal === null => 'null',
                is_bool($expr->literal) => $expr->literal ? 'true' : 'false',
                default => $expr->decimal ?? (string)$expr->literal,
            },
            ExpressionKind::Trim, ExpressionKind::Upper => "{$expr->kind->value}({$args[0]})",
            ExpressionKind::Not => '!' . $args[0],
            ExpressionKind::IsNull, ExpressionKind::IsNotNull => "{$args[0]} {$expr->kind->value}",
            ExpressionKind::Group => "({$args[0]})",
            ExpressionKind::Concat => implode(' . ', $args),
            default => implode(' ' . $expr->kind->value . ' ', $args),
        };
    }
}
