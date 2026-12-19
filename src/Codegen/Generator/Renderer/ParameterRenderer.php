<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Renderer;

use Archetype\Codegen\Generator\ParamContext;
use Archetype\Codegen\Ir\Sql\ExpressionKind;
use Archetype\Codegen\Ir\Sql\InputSource;
use Archetype\Codegen\Ir\Sql\SqlExpression;

/**
 * @phpstan-import-type SqlLocals from SqlNodeRenderer
 */
final class ParameterRenderer
{
    public function __construct(
        private readonly PropertyAccessRenderer $propertyAccess
    ) {}

    public function renderParamValueExpr(string $path, ParamContext $context): string
    {
        $binding = $context->bindings->input($path);
        $value = $binding->source === InputSource::BulkItem ? '$__bulkItem' : $context->variable($binding->root);
        return $this->propertyAccess->render($value, $binding);
    }

    /**
     * @param string[] $placeholders
     */
    public function renderTextParamMap(array $placeholders, ParamContext $context): string
    {
        if ($placeholders === []) {
            return '[]';
        }
        $placeholders = array_values(array_unique($placeholders));
        $items = [];
        foreach ($placeholders as $placeholder) {
            $items[] = var_export($placeholder, true) . ' => ' . $this->renderParamValueExpr($placeholder, $context);
        }
        return '[' . implode(', ', $items) . ']';
    }

    /** @param SqlLocals $locals */
    public function renderLocal(string $path, ParamContext $context, array $locals): ?string
    {
        $binding = $context->bindings->locals[$locals['scope']][$path] ?? null;
        if ($binding === null) {
            return null;
        }
        $value = $locals['vars'][$binding->root] ?? throw new \LogicException("Missing variable for '{$path}'");
        return $this->propertyAccess->render($value, $binding);
    }

    /** @param SqlLocals $locals */
    public function renderExpression(SqlExpression $expr, ParamContext $context, array $locals): string
    {
        if ($expr->path !== null) {
            return $this->renderLocal($expr->path, $context, $locals) ?? $this->renderParamValueExpr($expr->path, $context);
        }
        if ($expr->kind === ExpressionKind::Literal) {
            return $expr->decimal ?? ($expr->literal === null ? 'null' : var_export($expr->literal, true));
        }
        $args = [];
        foreach ($expr->operands as $operand) {
            $args[] = $this->renderExpression($operand, $context, $locals);
        }
        return match ($expr->kind) {
            ExpressionKind::Group => "({$args[0]})",
            ExpressionKind::Not => "(!{$args[0]})",
            ExpressionKind::Trim => "trim({$args[0]})",
            ExpressionKind::Upper => "strtoupper({$args[0]})",
            ExpressionKind::Concat => implode(' . ', $args),
            ExpressionKind::And => "({$args[0]} && {$args[1]})",
            ExpressionKind::Or => "({$args[0]} || {$args[1]})",
            default => "({$args[0]} {$expr->kind->value} {$args[1]})",
        };
    }
}
