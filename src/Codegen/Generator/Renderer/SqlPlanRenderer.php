<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Renderer;

use Archetype\Codegen\Generator\ParamContext;
use Archetype\Codegen\Generator\PhpLiteral;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Planning\SqlPlan;
use Archetype\Codegen\Planning\SqlVariant;

/** @internal Select one precompiled SQL shape before accessing values or starting a bulk loop. */
final readonly class SqlPlanRenderer
{
    public function __construct(private ParameterRenderer $parameters) {}

    /** @return array{list<string>, string} SQL setup and an expression for its bindings. */
    public function render(StatementIr $statement, SqlPlan $plan, ParamContext $context): array
    {
        $lines = [];
        if ($plan->alternatives !== [] || $plan->useClientSyntax) {
            $lines[] = '$__syntax = $client instanceof \Archetype\Database\ProviderCapabilitiesProvider'
                . ' ? $client->providerCapabilities()->lexerMode : \'portable\';';
        }
        if ($plan->alternatives === []) {
            [$setup, $bind] = $this->renderVariant($statement, $plan->primary, $context, $plan->useClientSyntax);
            return [[...$lines, ...$setup], $bind];
        }
        if ($plan->primary->isLiteral() && array_all($plan->alternatives, static fn(SqlVariant $v): bool => $v->isLiteral())) {
            $lines[] = '$sql = ' . $this->choice($plan, static fn(SqlVariant $v): string => var_export($v->sql, true)) . ';';
            // A bulk row only exists inside the loop. Keep binding expressions lazy.
            return [$lines, $this->choice($plan, fn(SqlVariant $v): string => $this->renderBindings($v, $context))];
        }

        $branch = 'if';
        foreach ($plan->alternatives as $mode => $variant) {
            $lines[] = "{$branch} (\$__syntax === '{$mode}') {";
            $this->emitBranch($lines, $statement, $variant, $context, $plan->useClientSyntax);
            $branch = '} elseif';
        }
        $lines[] = '} else {';
        $this->emitBranch($lines, $statement, $plan->primary, $context, $plan->useClientSyntax);
        $lines[] = '}';
        return [$lines, '$bind'];
    }

    public function optionDialect(SqlPlan $plan): string
    {
        if ($plan->useClientSyntax) {
            return ', dialect: $__syntax';
        }
        $expr = $this->choice($plan, static fn(SqlVariant $v): string => var_export($v->lexerMode, true));
        return $expr === "'portable'" ? '' : ', dialect: ' . $expr;
    }

    /** @param callable(SqlVariant):string $expression */
    private function choice(SqlPlan $plan, callable $expression): string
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
        return 'match ($__syntax) { ' . implode(', ', $cases) . ' }';
    }

    /** @param list<string> $lines */
    private function emitBranch(
        array &$lines,
        StatementIr $statement,
        SqlVariant $variant,
        ParamContext $context,
        bool $useClientSyntax,
    ): void {
        [$setup, $bind] = $this->renderVariant($statement, $variant, $context, $useClientSyntax);
        foreach ($setup as $line) {
            $lines[] = '    ' . $line;
        }
        if ($bind !== '$bind') {
            $lines[] = '    $bind = ' . ($bind === 'null' ? '[]' : $bind) . ';';
        }
    }

    /** @return array{list<string>, string} */
    private function renderVariant(
        StatementIr $statement,
        SqlVariant $variant,
        ParamContext $context,
        bool $useClientSyntax,
    ): array {
        $mode = $useClientSyntax ? '$__syntax' : ($variant->lexerMode === 'portable' ? null : var_export($variant->lexerMode, true));
        $renderer = new SqlNodeRenderer($this->parameters, $variant, $context, $statement, $mode);
        if ($variant->nodes !== null) {
            return [$renderer->renderDynamicSqlLines(), '$bind'];
        }

        $lines = ['$sql = ' . PhpLiteral::renderSqlNowdoc($variant->sql) . ';'];
        $bind = $this->renderBindings($variant, $context);
        if ($variant->textParams !== [] && $statement->getTextSubstitution() !== null) {
            $lines[] = '$bind = ' . ($bind === 'null' ? '[]' : $bind) . ';';
            $textMap = $this->parameters->renderTextParamMap($variant->textParams, $context);
            $dialect = $mode === null ? '' : ', dialect: ' . $mode;
            $substitution = var_export($statement->getTextSubstitution(), true);
            $lines[] = "\$sql = \\Archetype\\Codegen\\Runtime\\SqlParameters::replaceTextParams(\$sql, {$textMap}, {$substitution}, \$bind{$dialect});";
            $bind = '$bind';
        }
        if ($variant->deferred !== null) {
            array_push($lines, ...$renderer->renderStatementPolicies($variant->deferred));
        }
        array_push($lines, ...$renderer->renderFilters());
        return [$lines, $bind];
    }

    private function renderBindings(SqlVariant $variant, ParamContext $context): string
    {
        if ($variant->bindings === []) {
            return 'null';
        }
        $items = [];
        foreach ($variant->bindings as $key => $source) {
            $expr = $this->parameters->renderParamValueExpr($source, $context);
            $items[] = var_export($key, true) . ' => ' . $expr;
        }
        return '[' . implode(', ', $items) . ']';
    }
}
