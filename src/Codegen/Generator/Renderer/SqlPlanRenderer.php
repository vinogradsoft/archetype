<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Renderer;

use Archetype\Codegen\Generator\ParamContext;
use Archetype\Codegen\Generator\PhpLiteral;
use Archetype\Codegen\Planning\CompiledDml;
use Archetype\Codegen\Planning\CompiledStatement;
use Archetype\Codegen\Planning\SqlPlan;
use Archetype\Codegen\Planning\SqlVariant;

/** @internal Select one precompiled SQL shape before accessing values or starting a bulk loop. */
final readonly class SqlPlanRenderer
{
    public function __construct(private ParameterRenderer $parameters) {}

    /** @return array{list<string>, string} SQL setup and an expression for its bindings. */
    public function render(CompiledStatement $statement, SqlPlan $plan, ParamContext $context): array
    {
        $lines = [];
        if ($plan->alternatives !== [] || $plan->useClientSyntax) {
            $lines[] = "{$context->syntax} = {$context->client} instanceof \\Archetype\\Database\\ProviderCapabilitiesProvider"
                . " ? {$context->client}->providerCapabilities()->lexerMode : 'portable';";
        }
        if ($plan->requiresClientDialect) {
            $lines[] = "if ({$context->syntax} === 'portable') {";
            $lines[] = "    throw new \\RuntimeException(\"The SQL template for '{$statement->id}' requires a known dialect. "
                . "Set the client dialect or compile with --dialect.\");";
            $lines[] = '}';
        }
        $columns = $statement instanceof CompiledDml && $statement->trackedBulk !== null
            ? $this->renderBulkSnapshot($statement, $plan, $context, $lines) : [];
        if ($plan->alternatives === []) {
            [$setup, $bind] = $this->renderVariant($statement, $plan->primary, $context, $plan->useClientSyntax, $columns);
            return [[...$lines, ...$setup], $bind];
        }
        if ($plan->primary->isLiteral() && array_all($plan->alternatives, static fn(SqlVariant $v): bool => $v->isLiteral())) {
            $sql = $this->choice($plan, $context->syntax, static fn(SqlVariant $v): string => var_export($v->sql, true));
            $lines[] = "{$context->sql} = {$sql};";
            // A bulk row only exists inside the loop. Keep binding expressions lazy.
            return [$lines, $this->choice($plan, $context->syntax, fn(SqlVariant $v): string => $this->renderBindings($v, $context, $columns))];
        }

        $branch = 'if';
        foreach ($plan->alternatives as $mode => $variant) {
            $lines[] = "{$branch} ({$context->syntax} === '{$mode}') {";
            $this->emitBranch($lines, $statement, $variant, $context, $plan->useClientSyntax);
            $branch = '} elseif';
        }
        $lines[] = '} else {';
        $this->emitBranch($lines, $statement, $plan->primary, $context, $plan->useClientSyntax);
        $lines[] = '}';
        return [$lines, $context->bind];
    }

    /**
     * A managed bulk statement is static. Freeze its values before a SQL observer
     * can redirect later rows away from the keys prepared by the mapper. Packed
     * columns avoid retaining a PHP hash table for every row.
     *
     * @param list<string> $lines
     * @return array<string, string> Binding expressions by input path.
     */
    private function renderBulkSnapshot(CompiledDml $statement, SqlPlan $plan, ParamContext $context, array &$lines): array
    {
        $item = $context->scope->local('__bulkItem');
        $index = $context->scope->local('__position');
        $count = $context->scope->local('__batchSize');
        $lines[] = "{$count} = 0;";
        $keys = $context->scope->local('__bulkKeys');
        $columns = $capture = [];
        foreach ($statement->trackedBulk->bindings as $source => $slots) {
            $column = $context->scope->fresh('__column' . count($columns));
            $columns[$source] = $column;
            $value = $this->parameters->renderParamValueExpr($source, $context);
            if ($slots === []) {
                $lines[] = "{$column} = [];";
                $steps = ["{$column}[] = {$value};"];
            } else {
                // A graph may also supply child IDs without a collection.
                // Direct calls only supply the columns they actually prepared.
                $lines[] = "{$column} = {$keys}[{$slots[0]}] ?? [];";
                $actual = $context->scope->local('__value');
                $checks = ["{$actual} !== {$column}[{$count}]"];
                foreach (array_slice($slots, 1) as $slot) {
                    $checks[] = "(isset({$keys}[{$slot}]) && {$actual} !== {$keys}[{$slot}][{$count}])";
                }
                $steps = [
                    "{$actual} = {$value};",
                    "if (!isset({$keys}[{$slots[0]}])) {",
                    "    {$column}[] = {$actual};",
                    '} elseif (' . implode(' || ', $checks) . ') {',
                    "    throw new \\RuntimeException('Batch key changed before executing {$statement->id}.');",
                    '}',
                ];
            }
            $condition = $this->choice($plan, $context->syntax,
                static fn(SqlVariant $v): string => in_array($source, $v->bindings, true) ? 'true' : 'false',
            );
            if ($condition !== 'true') {
                $steps = ["if ({$condition}) {", ...array_map(static fn(string $s): string => '    ' . $s, $steps), '}'];
            }
            foreach ($steps as $step) {
                $capture[] = '    ' . $step;
            }
        }
        $lines[] = "foreach (\${$statement->trackedBulk->parameter} as {$item}) {";
        array_push($lines, ...$capture);
        $lines[] = "    ++{$count};";
        $lines[] = '}';
        return array_map(static fn(string $column): string => "{$column}[{$index}]", $columns);
    }

    public function optionDialect(SqlPlan $plan, ParamContext $context): string
    {
        if ($plan->useClientSyntax) {
            return ', dialect: ' . $context->syntax;
        }
        $expr = $this->choice($plan, $context->syntax, static fn(SqlVariant $v): string => var_export($v->lexerMode, true));
        return $expr === "'portable'" ? '' : ', dialect: ' . $expr;
    }

    /** @param callable(SqlVariant):string $expression */
    private function choice(SqlPlan $plan, string $syntax, callable $expression): string
    {
        $primary = $expression($plan->primary);
        $cases = [];
        foreach ($plan->alternatives as $mode => $variant) {
            $value = $expression($variant);
            if ($value !== $primary) {
                $cases[] = "'{$mode}' => {$value}";
            }
        }
        if ($cases === []) {
            return $primary;
        }
        $cases[] = 'default => ' . $primary;
        return "match ({$syntax}) { " . implode(', ', $cases) . ' }';
    }

    /** @param list<string> $lines */
    private function emitBranch(
        array &$lines,
        CompiledStatement $statement,
        SqlVariant $variant,
        ParamContext $context,
        bool $useClientSyntax,
    ): void {
        [$setup, $bind] = $this->renderVariant($statement, $variant, $context, $useClientSyntax);
        foreach ($setup as $line) {
            $lines[] = '    ' . $line;
        }
        if ($bind !== $context->bind) {
            $lines[] = "    {$context->bind} = " . ($bind === 'null' ? '[]' : $bind) . ';';
        }
    }

    /**
     * @param array<string, string> $columns
     * @return array{list<string>, string}
     */
    private function renderVariant(
        CompiledStatement $statement,
        SqlVariant $variant,
        ParamContext $context,
        bool $useClientSyntax,
        array $columns = [],
    ): array {
        $mode = $useClientSyntax ? $context->syntax : ($variant->lexerMode === 'portable' ? null : var_export($variant->lexerMode, true));
        $renderer = new SqlNodeRenderer(
            $this->parameters, $variant, $context, $statement->id, $statement->textSubstitution, $mode,
        );
        if ($variant->nodes !== null) {
            return [$renderer->renderDynamicSqlLines(), $context->bind];
        }

        $bind = $this->renderBindings($variant, $context, $columns);
        if ($variant->template !== null) {
            $lines = ["{$context->bind} = " . ($bind === 'null' ? '[]' : $bind) . ';'];
            array_push($lines, ...$renderer->renderTemplate($variant->template));
            $bind = $context->bind;
        } else {
            $lines = ["{$context->sql} = " . PhpLiteral::renderSqlNowdoc($variant->sql) . ';'];
        }
        array_push($lines, ...$renderer->renderDeferred());
        return [$lines, $bind];
    }

    /** @param array<string, string> $columns */
    private function renderBindings(SqlVariant $variant, ParamContext $context, array $columns = []): string
    {
        if ($variant->bindings === []) {
            return 'null';
        }
        $items = [];
        foreach ($variant->bindings as $key => $source) {
            $expr = $columns[$source] ?? $this->parameters->renderParamValueExpr($source, $context);
            $items[] = var_export($key, true) . ' => ' . $expr;
        }
        return '[' . implode(', ', $items) . ']';
    }
}
