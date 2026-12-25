<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Renderer;

use Archetype\Codegen\Analysis\SqlVisitor;
use Archetype\Codegen\Generator\ParamContext;
use Archetype\Codegen\Generator\PhpLiteral;
use Archetype\Codegen\Ir\Sql\SqlBindNode;
use Archetype\Codegen\Ir\Sql\SqlChooseNode;
use Archetype\Codegen\Ir\Sql\SqlForeachNode;
use Archetype\Codegen\Ir\Sql\SqlIfNode;
use Archetype\Codegen\Ir\Sql\SqlNode;
use Archetype\Codegen\Ir\Sql\SqlSetNode;
use Archetype\Codegen\Ir\Sql\SqlTextNode;
use Archetype\Codegen\Ir\Sql\SqlTrimNode;
use Archetype\Codegen\Ir\Sql\SqlWhereNode;
use Archetype\Codegen\Planning\FieldSetPlan;
use Archetype\Codegen\Planning\SqlTextFragment;
use Archetype\Codegen\Planning\SqlParameterNames;
use Archetype\Codegen\Planning\SqlVariant;
use Archetype\Sql\SqlParameters;

/**
 * @phpstan-import-type FieldPart from FieldSetPlan
 * @phpstan-import-type FieldUpdate from FieldSetPlan
 * @extends SqlVisitor<list<string>>
 */
final class SqlNodeRenderer extends SqlVisitor
{
    private const string FOREACH_LOCAL_BIND_PREFIX = '__foreach_local_';

    private int $dynamicVarIndex = 0;
    private SqlRenderScope $scope;
    private readonly string $dialectArg;
    private readonly string $joinArgs;
    /** @var array<int, SqlTextFragment> */
    private array $fragments = [];
    /** @var array<string, true> PHP arrays that receive interpolated SQL. */
    private array $interpolated = [];

    public function __construct(
        private readonly ParameterRenderer $parameters,
        private readonly SqlVariant $variant,
        private readonly ParamContext $context,
        private readonly string $id,
        private readonly ?string $textSubstitution,
        ?string $mode,
    ) {
        $this->dialectArg = $mode === null ? '' : ', dialect: ' . $mode;
        $this->joinArgs = $this->dialectArg . ($textSubstitution === 'identifier' ? ', identifiers: true' : '');
        // Index by node identity only after comparing dialect variants by value.
        foreach ($variant->fragments as $fragment) {
            if ($fragment->node !== null) {
                $this->fragments[spl_object_id($fragment->node)] = $fragment;
            }
        }
    }

    /**
     * @return list<string>
     */
    public function renderDynamicSqlLines(): array
    {
        $context = $this->context;
        $variant = $this->variant;
        $nodes = $variant->nodes;
        if ($nodes === null) {
            throw new \RuntimeException("Dynamic SQL nodes missing for {$this->id}");
        }

        $parts = $context->scope->local('parts');
        $this->scope = new SqlRenderScope($parts, $context->bind);
        $sql = $context->sql;
        $lines = ["{$parts} = [];", "{$context->bind} = [];"];
        $update = $variant->fields?->update;
        if ($update === null) {
            $lines = array_merge($lines, $this->renderSqlNodes($nodes, $this->scope));
            $lines[] = $this->normalizeParts($sql, $parts);
            $lines[] = "if ({$sql} === '') {";
            $lines[] = "    throw new \\RuntimeException('Empty SQL for {$this->id}');";
            $lines[] = "}";
        } else {
            $lines = array_merge($lines, $this->renderFieldUpdate($update, $context));
        }
        // An enclosing branch can skip the entire WHERE. Check before policy filters can mask its absence.
        if ($variant->requireWhere) {
            $lines[] = "if (\\Archetype\\Sql\\SqlBoundaries::clausePositions({$sql}{$this->dialectArg}, operation: 'WHERE')['where'] === null) {";
            $lines[] = "    throw new \\RuntimeException('Empty dynamic WHERE for {$this->id}');";
            $lines[] = "}";
        }
        array_push($lines, ...$this->renderDeferred());
        $this->appendBindings($lines, array_values($variant->bindings), $context);
        return $lines;
    }

    private function normalizeParts(string $sql, string $parts, bool $single = false, bool $nested = false): string
    {
        $args = $this->joinArgs . ($nested ? ', nested: true' : '');
        $joined = !$single && isset($this->interpolated[$parts])
            ? "\\Archetype\\Sql\\SqlFragments::join({$parts}{$args})"
            : "implode('', {$parts})";
        return "{$sql} = \\Archetype\\Sql\\SqlFragments::normalizeSql({$joined}{$this->dialectArg});";
    }

    /** @return list<string> */
    public function renderDeferred(): array
    {
        $sql = $this->context->sql;
        $lines = [];
        if ($this->variant->checkPortableBoundaries) {
            $lines[] = "if ({$this->context->syntax} === 'portable') {";
            $lines[] = "    \\Archetype\\Sql\\SqlBoundaries::assertPortable({$sql}, '{$this->id}');";
            $lines[] = '}';
        }
        $policy = $this->variant->deferred;
        if ($policy === null) {
            return $lines;
        }
        if ($policy->insert !== []) {
            $lines[] = "{$sql} = \\Archetype\\Sql\\SqlClauses::applyInsertPolicy({$sql}, "
                . PhpLiteral::renderArrayLiteral($policy->insert, 8) . $this->dialectArg . ');';
        }
        foreach ($policy->assignments as $assignment) {
            $assignmentExpr = var_export($assignment, true);
            $lines[] = "{$sql} = \\Archetype\\Sql\\SqlClauses::appendSetAssignment({$sql}, {$assignmentExpr}{$this->dialectArg});";
        }
        if ($policy->predicate !== null) {
            $clause = var_export($policy->predicate, true);
            $lines[] = "{$sql} = \\Archetype\\Sql\\SqlClauses::appendConjunct({$sql}, {$clause}{$this->dialectArg});";
        }
        if ($policy->returning !== null) {
            $columns = var_export($policy->returning, true);
            $lines[] = "{$sql} = \\Archetype\\Sql\\SqlClauses::appendReturningClause({$sql}, {$columns}{$this->dialectArg});";
        }
        return $lines;
    }

    /** @param string[] $params */
    private function mapSqlParams(string $sql, array $params, ParamContext $context): string
    {
        return SqlParameters::replaceParamKeys(
            $sql, SqlParameterNames::replacements($params, $context->paramKeyMap), $this->variant->lexerMode,
        );
    }

    /**
     * @param SqlNode[] $nodes
     * @return list<string>
     */
    private function renderSqlNodes(array $nodes, SqlRenderScope $scope): array
    {
        $parent = $this->scope;
        $this->scope = $scope;
        $lines = [];
        try {
            foreach ($nodes as $node) {
                array_push($lines, ...$this->visit($node));
            }
        } finally {
            $this->scope = $parent;
        }
        return $lines;
    }

    protected function text(SqlTextNode $node): array
    {
        $scope = $this->scope;
        $pad = str_repeat(' ', $scope->indent);
        $fragment = $this->fragments[spl_object_id($node)] ?? null;
        if ($fragment !== null) {
            return $this->renderTemplate($fragment);
        }
        $sql = $this->mapSqlParams($node->getSql(), $node->getParams(), $this->context);
        $lines = [$pad . "{$scope->parts}[] = " . PhpLiteral::renderSqlNowdoc($sql) . ';'];
        $this->appendBindings($lines, $node->getParams(), $this->context, $scope->bind, $pad);
        return $lines;
    }

    /** @return list<string> */
    public function renderTemplate(SqlTextFragment $fragment): array
    {
        $context = $this->context;
        $scope = $fragment->node === null ? null : $this->scope;
        $pad = str_repeat(' ', $scope->indent ?? 0);
        $bind = $scope->bind ?? $context->bind;
        $target = $scope === null ? $context->sql : $context->scope->fresh('sql' . $this->nextDynamicIndex());
        $values = $context->scope->local('__text');
        $lines = [];
        $pieces = $this->renderPieces($fragment, $values, $lines, $pad);
        $this->appendBindings($lines, $fragment->params, $context, $bind, $pad);
        $textParams = $fragment->node?->getTextParams() ?? $this->variant->textParams;
        if ($textParams !== []) {
            $items = [];
            foreach (array_unique($textParams) as $name) {
                $local = $scope === null ? null : $this->parameters->renderLocal($name, $context, $scope);
                $expr = $local ?? $this->parameters->renderParamValueExpr($name, $context);
                $items[] = var_export($name, true) . ' => ' . $expr;
            }
            $mode = var_export($this->textSubstitution, true);
            $site = '';
            if ($scope !== null) {
                $this->interpolated[$scope->parts] = true;
                $site = ', ' . var_export((string)$this->nextDynamicIndex(), true);
                if ($scope->suffix !== '') {
                    $site .= " . '_' . " . $scope->suffix;
                }
            }
            $args = '[' . implode(', ', $items) . ']';
            $lines[] = $pad . "{$values} = \\Archetype\\Query\\QueryInterpolation::formatTextParams({$args}, {$mode}, {$bind}{$site}{$this->dialectArg});";
        }
        if ($scope !== null && $fragment->guardJoins) {
            // The next active node can still extend the last word. Check the complete name at the enclosing join.
            foreach ($pieces as $piece) {
                $lines[] = $pad . "{$scope->parts}[] = {$piece};";
            }
            return $lines;
        }
        $sql = $fragment->guardJoins
            ? '\\Archetype\\Sql\\SqlFragments::join([' . implode(', ', $pieces) . ']' . $this->joinArgs . ')'
            : implode(' . ', $pieces);
        $lines[] = $pad . "{$target} = {$sql};";
        if ($scope !== null) {
            $lines[] = $pad . "{$scope->parts}[] = {$target};";
        }
        return $lines;
    }

    /**
     * @param list<string> $lines
     * @return list<string>
     */
    private function renderPieces(SqlTextFragment $fragment, string $values, array &$lines, string $pad): array
    {
        $keys = [];
        $pieces = [];
        $chunk = [];
        foreach ($fragment->parts as $part) {
            if (is_string($part)) {
                $chunk[] = var_export($part, true);
                continue;
            }
            if (is_array($part)) {
                // A loop key and its literal colon must stay in the same SQL token.
                if ($chunk !== []) {
                    $pieces[] = implode(' . ', $chunk);
                    $chunk = [];
                }
                $pieces[] = $values . '[' . var_export($part['text'], true) . ']';
                continue;
            }
            if (!isset($keys[$part->path])) {
                $site = $this->nextDynamicIndex();
                $key = $this->context->scope->fresh('key' . $site);
                $keys[$part->path] = $key;
                $base = self::FOREACH_LOCAL_BIND_PREFIX . $site;
                $value = $this->parameters->renderLocalBinding($part, $this->context, $this->scope);
                $lines[] = $pad . "{$key} = '{$base}_' . {$this->scope->suffix};";
                if ($fragment->wholeItem) {
                    array_push($lines, ...$this->guardLoopKey($key, $this->scope->bind, $pad, local: true));
                }
                $lines[] = $pad . "{$this->scope->bind}[{$key}] = {$value};";
            }
            $chunk[] = $keys[$part->path];
        }
        if ($chunk !== []) {
            $pieces[] = implode(' . ', $chunk);
        }
        return $pieces;
    }

    protected function bind(SqlBindNode $node): array
    {
        $name = $node->getName();
        $scope = $this->scope;
        $expr = $this->parameters->renderExpression($node->getExpr(), $this->context, $scope);
        $var = '$' . $name;
        if ($scope->suffix !== '') {
            $var = $this->context->scope->fresh('__value' . $this->nextDynamicIndex());
            $scope->variables[$name] = $var;
        }
        return [str_repeat(' ', $scope->indent) . "{$var} = {$expr};"];
    }

    protected function condition(SqlIfNode $node): array
    {
        $scope = $this->scope;
        $pad = str_repeat(' ', $scope->indent);
        $test = $this->parameters->renderExpression($node->getTest(), $this->context, $scope);
        return [
            $pad . "if ({$test}) {",
            ...$this->renderSqlNodes($node->getChildren(), $scope->branch()),
            $pad . '}',
        ];
    }

    protected function choice(SqlChooseNode $node): array
    {
        $scope = $this->scope;
        $pad = str_repeat(' ', $scope->indent);
        $lines = [];
        foreach ($node->getWhens() as $idx => $when) {
            $prefix = $idx === 0 ? 'if' : 'elseif';
            $test = $this->parameters->renderExpression($when->getTest(), $this->context, $scope);
            $lines[] = $pad . "{$prefix} ({$test}) {";
            array_push($lines, ...$this->renderSqlNodes($when->getChildren(), $scope->branch()));
            $lines[] = $pad . '}';
        }
        if ($node->getOtherwise() !== null) {
            $lines[] = $pad . 'else {';
            array_push($lines, ...$this->renderSqlNodes($node->getOtherwise(), $scope->branch()));
            $lines[] = $pad . '}';
        }
        return $lines;
    }

    protected function clause(SqlWhereNode|SqlSetNode|SqlTrimNode $node): array
    {
        $scope = $this->scope;
        $context = $this->context;
        $partsVar = $scope->parts;
        $bindVar = $scope->bind;
        $pad = str_repeat(' ', $scope->indent);
        $idx = $this->nextDynamicIndex();
        $localParts = $context->scope->fresh('parts' . $idx);
        $localBind = $context->scope->fresh('bind' . $idx);
        $localSql = $context->scope->fresh('sql' . $idx);
        $key = $context->scope->local('k');
        $value = $context->scope->local('v');

        $lines = [];
        $lines[] = $pad . "{$localParts} = [];";
        $lines[] = $pad . "{$localBind} = [];";
        $parts = $node instanceof SqlSetNode ? $this->variant->fields?->partsFor($node) : null;
        $lines = array_merge($lines, $parts === null
            ? $this->renderSqlNodes($node->getChildren(), $scope->clause($localParts, $localBind))
            : $this->renderFieldParts($parts, $context, $localParts, $localBind, $pad));
        if (isset($this->interpolated[$localParts])) {
            $this->interpolated[$partsVar] = true;
        }
        $lines[] = $pad . $this->normalizeParts($localSql, $localParts, nested: true);
        if ($node instanceof SqlTrimNode) {
            $prefix = var_export($node->getPrefix(), true);
            $suffix = var_export($node->getSuffix(), true);
            $left = var_export($node->getPrefixOverrides(), true);
            $right = var_export($node->getSuffixOverrides(), true);
            $call = "applyTrim({$localSql}, {$prefix}, {$suffix}, {$left}, {$right}{$this->dialectArg})";
        } else {
            $call = $node instanceof SqlWhereNode
                ? "applyWhere({$localSql}{$this->dialectArg})" : "applySet({$localSql}{$this->dialectArg})";
        }
        $lines[] = $pad . "{$localSql} = \\Archetype\\Sql\\SqlFragments::{$call};";
        $lines[] = $pad . "if ({$localSql} !== '') {";
        $lines[] = $pad . "    {$partsVar}[] = {$localSql};";
        $lines[] = $pad . "    foreach ({$localBind} as {$key} => {$value}) {";
        $lines[] = $pad . "        {$bindVar}[{$key}] = {$value};";
        $lines[] = $pad . "    }";
        $lines[] = $pad . "}";

        return $lines;
    }

    /**
     * @param FieldUpdate $plan
     * @return list<string>
     */
    private function renderFieldUpdate(array $plan, ParamContext $context): array
    {
        $head = $plan['head'];
        $tail = $plan['tail'];
        $lines = [];
        $this->appendBindings($lines, $head->getParams(), $context);
        $parts = $this->scope->parts;
        $lines = array_merge($lines, $this->renderFieldParts($plan['parts'], $context, $parts, $context->bind, ''));
        $this->appendBindings($lines, $tail->getParams(), $context);

        $prefix = $this->mapSqlParams($head->getSql(), $head->getParams(), $context);
        $suffix = $this->mapSqlParams($tail->getSql(), $tail->getParams(), $context);
        $separator = var_export($plan['separator'], true);
        $lines[] = "{$context->sql} = " . var_export($prefix . ' SET ', true) . " . implode({$separator}, {$parts}) . "
            . var_export(' ' . $suffix, true) . ';';
        return $lines;
    }

    /**
     * @param FieldPart[] $parts
     * @return list<string>
     */
    private function renderFieldParts(
        array $parts,
        ParamContext $context,
        string $partsVar,
        string $bindVar,
        string $pad
    ): array {
        $lines = [];
        foreach ($parts as $part) {
            $field = var_export($part['field'], true);
            $sql = var_export($this->mapSqlParams($part['sql'], $part['params'], $context), true);
            $lines[] = $pad . "if (array_key_exists({$field}, \$fields)) {";
            $lines[] = $pad . "    {$partsVar}[] = {$sql};";
            $this->appendBindings($lines, $part['params'], $context, $bindVar, $pad . '    ');
            $lines[] = $pad . '}';
        }
        $lines[] = $pad . "if ({$partsVar} === []) {";
        $lines[] = $pad . "    throw new \\InvalidArgumentException('No fields selected for SET');";
        $lines[] = $pad . '}';
        return $lines;
    }

    /**
     * @param list<string> $lines
     * @param string[] $params
     */
    private function appendBindings(
        array &$lines,
        array $params,
        ParamContext $context,
        ?string $bindVar = null,
        string $pad = ''
    ): void {
        $bindVar ??= $context->bind;
        foreach ($params as $param) {
            $key = $context->paramKeyMap[$param] ?? $param;
            $value = $this->parameters->renderParamValueExpr($param, $context);
            $lines[] = $pad . "{$bindVar}['{$key}'] = {$value};";
        }
    }

    protected function loop(SqlForeachNode $node): array
    {
        $scope = $this->scope;
        $context = $this->context;
        $partsVar = $scope->parts;
        $bindVar = $scope->bind;
        $pad = str_repeat(' ', $scope->indent);
        $idx = $this->nextDynamicIndex();
        $names = $context->scope;
        $items = $names->fresh('items' . $idx);
        $iterVar = $names->fresh('__i' . $idx);
        $collection = $node->getCollection();
        $collectionVar = $this->parameters->renderLocal($collection, $context, $scope)
            ?? $this->parameters->renderParamValueExpr($collection, $context);
        $collectionTmp = $names->fresh('__collection' . $idx);
        $itemVar = $names->fresh('__item' . $idx);
        $indexName = $node->getIndex();
        $indexVar = $names->fresh('__index' . $idx);
        $body = $node->getChildren();
        $wholeItem = isset($body[0]) && ($this->fragments[spl_object_id($body[0])]->wholeItem ?? false);
        $innerParts = $wholeItem ? $items : $names->fresh('parts' . $idx);
        $innerBind = $wholeItem ? $bindVar : $names->fresh('bind' . $idx);

        $separator = var_export($node->getSeparator() ?? '', true);
        $open = $node->getOpen() === null ? '' : var_export($node->getOpen(), true) . ' . ';
        $close = $node->getClose() === null ? '' : ' . ' . var_export($node->getClose(), true);
        $emptyMode = $node->getEmptyMode();
        $emptySql = $node->getEmptySql();

        $lines = [];
        $lines[] = $pad . "{$items} = [];";
        $lines[] = $pad . "{$collectionTmp} = {$collectionVar} ?? [];";
        $lines[] = $pad . "{$iterVar} = 0;";
        if ($indexName !== null) {
            $lines[] = $pad . "foreach ({$collectionTmp} as {$indexVar} => {$itemVar}) {";
        } else {
            $lines[] = $pad . "foreach ({$collectionTmp} as {$itemVar}) {";
        }
        $lines[] = $pad . "    {$iterVar}++;";
        foreach ($context->bindings->conversions[$node->scope] ?? [] as $slot) {
            $lines[] = $pad . "    unset({$context->conversion($slot)});";
        }
        if (!$wholeItem) {
            $lines[] = $pad . "    {$innerParts} = [];";
            $lines[] = $pad . "    {$innerBind} = [];";
        }

        $iteration = $scope->iteration($node, $innerParts, $innerBind, $iterVar, $itemVar, $indexVar);
        array_push($lines, ...$this->renderSqlNodes($body, $iteration));
        if (!$wholeItem) {
            $single = count($body) === 1 && $body[0] instanceof SqlTextNode
                && !($this->fragments[spl_object_id($body[0])]->guardJoins ?? false);
            $innerSql = $names->fresh('sql' . $idx);
            $lines[] = $pad . '    ' . $this->normalizeParts($innerSql, $innerParts, $single, nested: true);
            $lines[] = $pad . "    if ({$innerSql} === '') {";
            $lines[] = $pad . "        continue;";
            $lines[] = $pad . "    }";
            $lines[] = $pad . "    {$items}[] = {$innerSql};";
            $key = $names->local('k');
            $value = $names->local('v');
            $lines[] = $pad . "    foreach ({$innerBind} as {$key} => {$value}) {";
            array_push($lines, ...$this->guardLoopKey($key, $bindVar, $pad . '        ', local: false));
            $lines[] = $pad . "        {$bindVar}[{$key}] = {$value};";
            $lines[] = $pad . "    }";
        }
        $lines[] = $pad . "}";

        $lines[] = $pad . "if ({$items} !== []) {";
        if (isset($this->interpolated[$innerParts])) {
            $this->interpolated[$partsVar] = true;
        }
        if (isset($this->interpolated[$innerParts]) && SqlTextFragment::guardLoop($node)) {
            $start = var_export($node->getOpen() ?? '', true);
            $end = var_export($node->getClose() ?? '', true);
            $lines[] = $pad . "    {$partsVar}[] = \\Archetype\\Sql\\SqlFragments::join({$items}, {$separator}, {$start}, {$end}{$this->joinArgs}, nested: true);";
        } else {
            $lines[] = $pad . "    {$partsVar}[] = {$open}implode({$separator}, {$items}){$close};";
        }
        $lines[] = $pad . "}";
        if ($emptyMode !== '' && $emptyMode !== 'skip') {
            $lines[] = $pad . "else {";
            if ($emptyMode === 'error') {
                $lines[] = $pad . "    throw new \\RuntimeException('Empty collection in foreach');";
            } elseif ($emptyMode === 'null') {
                $lines[] = $pad . "    {$partsVar}[] = {$open}'NULL'{$close};";
            } else {
                if ($emptySql === null) {
                    throw new \LogicException('Empty foreach SQL is missing');
                }
                array_push($lines, ...$this->renderSqlNodes([$emptySql], $scope->branch()));
            }
            $lines[] = $pad . "}";
        }

        return $lines;
    }

    /** @return list<string> */
    private function guardLoopKey(string $key, string $target, string $pad, bool $local): array
    {
        $test = $local ? '' : "str_starts_with({$key}, '" . self::FOREACH_LOCAL_BIND_PREFIX . "') && ";
        return [
            "{$pad}if ({$test}array_key_exists({$key}, {$target})) {",
            "{$pad}    throw new \\RuntimeException(\"Dynamic foreach bind key collision: '{{$key}}'\");",
            "{$pad}}",
        ];
    }

    private function nextDynamicIndex(): int
    {
        $this->dynamicVarIndex++;
        return $this->dynamicVarIndex;
    }
}
