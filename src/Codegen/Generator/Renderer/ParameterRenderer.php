<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Renderer;

use Archetype\Codegen\Generator\ParamContext;
use Archetype\Codegen\Ir\Sql\ExpressionKind;
use Archetype\Codegen\Ir\Sql\InputSource;
use Archetype\Codegen\Ir\Sql\SqlExpression;

final class ParameterRenderer
{
    public function __construct(
        private readonly PropertyAccessRenderer $propertyAccess
    ) {}

    public function renderParamValueExpr(string $path, ParamContext $context): string
    {
        $binding = $context->bindings->input($path);
        $value = $binding->source === InputSource::BulkItem ? $context->scope->local('__bulkItem') : '$' . $binding->root;
        return $this->propertyAccess->render($value, $binding, $context->scope);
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

    public function renderLocal(string $path, ParamContext $context, SqlRenderScope $scope): ?string
    {
        $binding = $context->bindings->locals[$scope->loop][$path] ?? null;
        if ($binding === null) {
            return null;
        }
        $value = $scope->variables[$binding->root] ?? throw new \LogicException("Missing variable for '{$path}'");
        return $this->propertyAccess->render($value, $binding, $context->scope);
    }

    public function renderExpression(SqlExpression $expr, ParamContext $context, SqlRenderScope $scope): string
    {
        if ($expr->path !== null) {
            return $this->renderLocal($expr->path, $context, $scope) ?? $this->renderParamValueExpr($expr->path, $context);
        }
        if ($expr->kind === ExpressionKind::Literal) {
            return $expr->decimal ?? ($expr->literal === null ? 'null' : var_export($expr->literal, true));
        }
        $args = [];
        foreach ($expr->operands as $operand) {
            $args[] = $this->renderExpression($operand, $context, $scope);
        }
        return match ($expr->kind) {
            ExpressionKind::Group => "({$args[0]})",
            ExpressionKind::Not => "(!{$args[0]})",
            ExpressionKind::IsNull => "({$args[0]} === null)",
            ExpressionKind::IsNotNull => "({$args[0]} !== null)",
            ExpressionKind::Trim => "trim({$args[0]})",
            ExpressionKind::Upper => "strtoupper({$args[0]})",
            ExpressionKind::Concat => implode(' . ', $args),
            ExpressionKind::And => "({$args[0]} && {$args[1]})",
            ExpressionKind::Or => "({$args[0]} || {$args[1]})",
            default => "({$args[0]} {$expr->kind->value} {$args[1]})",
        };
    }
}
