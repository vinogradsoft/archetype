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
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Planning\FieldSetPlan;
use Archetype\Codegen\Planning\SqlParameterNames;
use Archetype\Codegen\Planning\SqlVariant;
use Archetype\Codegen\Runtime\SqlParameters;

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

    public function __construct(
        private readonly ParameterRenderer $parameters,
        private readonly SqlVariant $variant,
        private readonly ParamContext $context,
        private readonly StatementIr $statement,
        ?string $mode,
    ) {
        $this->dialectArg = $mode === null ? '' : ', ' . $mode;
    }

    /**
     * @return string[]
     */
    public function renderDynamicSqlLines(): array
    {
        $statement = $this->statement;
        $context = $this->context;
        $variant = $this->variant;
        $nodes = $variant->nodes;
        if ($nodes === null) {
            throw new \RuntimeException("Dynamic SQL nodes missing for {$statement->getId()}");
        }

        $parts = $context->scope->local('parts');
        $this->scope = new SqlRenderScope($parts, $context->bind);
        $sql = $context->sql;
        $lines = ["{$parts} = [];", "{$context->bind} = [];"];
        $update = $variant->fields?->update;
        if ($update === null) {
            $lines = array_merge($lines, $this->renderSqlNodes($nodes, $this->scope));
            $lines[] = "{$sql} = \\Archetype\\Codegen\\Runtime\\SqlFragments::normalizeSql(implode('', {$parts}){$this->dialectArg});";
            $lines[] = "if ({$sql} === '') {";
            $lines[] = "    throw new \\RuntimeException('Empty SQL for {$statement->getId()}');";
            $lines[] = "}";
        } else {
            $lines = array_merge($lines, $this->renderFieldUpdate($update, $context));
        }
        array_push($lines, ...$this->renderStatementPolicies());
        if ($statement->getReturning() !== null) {
            $columns = var_export($statement->getReturning(), true);
            $lines[] = "{$sql} = \\Archetype\\Codegen\\Runtime\\SqlClauses::appendReturningClause({$sql}, {$columns}{$this->dialectArg});";
        }
        $this->appendBindings($lines, array_values($variant->bindings), $context);
        array_push($lines, ...$this->renderFilters());
        return $lines;
    }

    /** @return list<string> */
    public function renderFilters(): array
    {
        $sql = $this->context->sql;
        $lines = [];
        foreach ($this->variant->filters as $filter) {
            $clause = var_export($filter, true);
            $lines[] = "{$sql} = \\Archetype\\Codegen\\Runtime\\SqlClauses::appendWhereClause({$sql}, {$clause}{$this->dialectArg});";
        }
        return $lines;
    }

    /** @return string[] */
    public function renderStatementPolicies(): array
    {
        $sql = $this->context->sql;
        $lines = [];
        if ($this->variant->checkRawBoundaries) {
            $lines[] = "if ({$this->context->syntax} === 'portable') {";
            $lines[] = "    \\Archetype\\Codegen\\Runtime\\SqlBoundaries::assertPortable({$sql}, '{$this->statement->getId()}');";
            $lines[] = '}';
        }
        $policy = $this->variant->deferred;
        if ($policy === null) {
            return $lines;
        }
        if ($policy->insert !== []) {
            $lines[] = "{$sql} = \\Archetype\\Codegen\\Runtime\\SqlClauses::applyInsertPolicy({$sql}, "
                . PhpLiteral::renderArrayLiteral($policy->insert, 8) . $this->dialectArg . ');';
            return $lines;
        }
        foreach ($policy->assignments as $assignment) {
            $assignmentExpr = var_export($assignment, true);
            $lines[] = "{$sql} = \\Archetype\\Codegen\\Runtime\\SqlClauses::appendSetAssignment({$sql}, {$assignmentExpr}{$this->dialectArg});";
        }
        foreach ($policy->conditions as $condition) {
            $clause = var_export($condition, true);
            $lines[] = "{$sql} = \\Archetype\\Codegen\\Runtime\\SqlClauses::appendWhereClause({$sql}, {$clause}{$this->dialectArg});";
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
        $context = $this->context;
        $bindVar = $scope->bind;
        $partsVar = $scope->parts;
        $pad = str_repeat(' ', $scope->indent);
        $textMode = $this->statement->getTextSubstitution();
        $lines = [];
        $localParams = [];
        $regularParams = [];
        $textValues = [];
        foreach ($node->getParams() as $param) {
            $localInfo = $this->parameters->renderLocal($param, $context, $scope);
            if ($localInfo !== null) {
                $localParams[$param] = $localInfo;
                continue;
            }
            $regularParams[] = $param;
        }
        foreach ($node->getTextParams() as $param) {
            $localInfo = $this->parameters->renderLocal($param, $context, $scope);
            if ($localInfo !== null) {
                $textValues[$param] = $localInfo;
                continue;
            }
            $textValues[$param] = $this->parameters->renderParamValueExpr($param, $context);
        }
        $sql = PhpLiteral::renderSqlNowdoc($localParams === []
            ? $this->mapSqlParams($node->getSql(), $regularParams, $context)
            : $node->getSql());
        $sqlVar = null;
        if ($localParams === [] && $textValues === []) {
            $lines[] = $pad . "{$partsVar}[] = {$sql};";
        } else {
            $sqlVar = $context->scope->fresh('sql' . $this->nextDynamicIndex());
            $lines[] = $pad . "{$sqlVar} = {$sql};";
        }
        if ($localParams !== []) {
            // Resolve the original tokens once. A flattened path such as scope__id
            // can also be the name of a loop variable in this very fragment.
            $keys = [];
            foreach (SqlParameterNames::replacements($regularParams, $context->paramKeyMap) as $param => $key) {
                $keys[$param] = var_export($key, true);
            }
            foreach ($localParams as $param => $value) {
                $site = $this->nextDynamicIndex();
                $keyVar = $context->scope->fresh('key' . $site);
                $keys[$param] = $keyVar;
                $keyBase = self::FOREACH_LOCAL_BIND_PREFIX . $site;
                $lines[] = $pad . "{$keyVar} = '{$keyBase}_' . {$scope->suffix};";
                $lines[] = $pad . "{$bindVar}[{$keyVar}] = {$value};";
            }
            $map = $this->renderExprMap($keys);
            $lines[] = $pad . "{$sqlVar} = \\Archetype\\Codegen\\Runtime\\SqlParameters::replaceParamKeys({$sqlVar}, {$map}{$this->dialectArg});";
        }
        $this->appendBindings($lines, $regularParams, $context, $bindVar, $pad);
        if ($textValues !== [] && $textMode !== null) {
            $textMapExpr = $this->renderExprMap($textValues);
            $modeExpr = var_export($textMode, true);
            $site = var_export((string)$this->nextDynamicIndex(), true);
            if ($scope->suffix !== '') {
                $site .= " . '_' . " . $scope->suffix;
            }
            $lines[] = $pad . "{$sqlVar} = \\Archetype\\Codegen\\Runtime\\SqlParameters::replaceTextParams({$sqlVar}, {$textMapExpr}, {$modeExpr}, {$bindVar}, {$site}{$this->dialectArg});";
        }
        if ($sqlVar !== null) {
            $lines[] = $pad . "{$partsVar}[] = {$sqlVar};";
        }
        return $lines;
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

    /**
     * @param array<string, string> $values
     */
    private function renderExprMap(array $values): string
    {
        if ($values === []) {
            return '[]';
        }
        $items = [];
        foreach ($values as $key => $expr) {
            $items[] = var_export($key, true) . ' => ' . $expr;
        }
        return '[' . implode(', ', $items) . ']';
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
        $lines[] = $pad . "{$localSql} = \\Archetype\\Codegen\\Runtime\\SqlFragments::normalizeSql(implode('', {$localParts}){$this->dialectArg});";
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
        $lines[] = $pad . "{$localSql} = \\Archetype\\Codegen\\Runtime\\SqlFragments::{$call};";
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
     * @return string[]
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
     * @return string[]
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
     * @param string[] $lines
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
        $itemsBind = $names->fresh('bindItems' . $idx);
        $iterVar = $names->fresh('__i' . $idx);
        $collection = $node->getCollection();
        $collectionVar = $this->parameters->renderLocal($collection, $context, $scope)
            ?? $this->parameters->renderParamValueExpr($collection, $context);
        $collectionTmp = $names->fresh('__collection' . $idx);
        $itemVar = $names->fresh('__item' . $idx);
        $indexName = $node->getIndex();
        $indexVar = $names->fresh('__index' . $idx);
        $innerParts = $names->fresh('parts' . $idx);
        $innerBind = $names->fresh('bind' . $idx);
        $innerSql = $names->fresh('sql' . $idx);
        $joinedSql = $names->fresh('joined' . $idx);

        $separator = $node->getSeparator();
        $separatorExpr = $separator !== null ? var_export($separator, true) : "''";
        $joinExpr = $separator !== null && $separator !== ''
            ? "implode({$separatorExpr}, {$items})"
            : "implode('', {$items})";

        $open = $node->getOpen();
        $close = $node->getClose();
        $openExpr = $open !== null ? var_export($open, true) : null;
        $closeExpr = $close !== null ? var_export($close, true) : null;
        $emptyMode = $node->getEmptyMode();
        $emptySql = $node->getEmptySql();

        $lines = [];
        $lines[] = $pad . "{$items} = [];";
        $lines[] = $pad . "{$itemsBind} = [];";
        $lines[] = $pad . "{$collectionTmp} = {$collectionVar} ?? [];";
        $lines[] = $pad . "{$iterVar} = 0;";
        if ($indexName !== null) {
            $lines[] = $pad . "foreach ({$collectionTmp} as {$indexVar} => {$itemVar}) {";
        } else {
            $lines[] = $pad . "foreach ({$collectionTmp} as {$itemVar}) {";
        }
        $lines[] = $pad . "    {$iterVar}++;";
        $lines[] = $pad . "    {$innerParts} = [];";
        $lines[] = $pad . "    {$innerBind} = [];";

        $iteration = $scope->iteration($node, $innerParts, $innerBind, $iterVar, $itemVar, $indexVar);
        array_push($lines, ...$this->renderSqlNodes($node->getChildren(), $iteration));
        $lines[] = $pad . "    {$innerSql} = \\Archetype\\Codegen\\Runtime\\SqlFragments::normalizeSql(implode('', {$innerParts}){$this->dialectArg});";
        $lines[] = $pad . "    if ({$innerSql} === '') {";
        $lines[] = $pad . "        continue;";
        $lines[] = $pad . "    }";
        $lines[] = $pad . "    {$items}[] = {$innerSql};";
        array_push($lines, ...$this->mergeLoopBindings($innerBind, $itemsBind, $pad));
        $lines[] = $pad . "}";

        $lines[] = $pad . "if ({$items} !== []) {";
        $lines[] = $pad . "    {$joinedSql} = {$joinExpr};";
        if ($openExpr !== null) {
            $lines[] = $pad . "    {$joinedSql} = {$openExpr} . {$joinedSql};";
        }
        if ($closeExpr !== null) {
            $lines[] = $pad . "    {$joinedSql} .= {$closeExpr};";
        }
        $lines[] = $pad . "    {$partsVar}[] = {$joinedSql};";
        array_push($lines, ...$this->mergeLoopBindings($itemsBind, $bindVar, $pad));
        $lines[] = $pad . "}";
        if ($emptyMode !== '' && $emptyMode !== 'skip') {
            $lines[] = $pad . "else {";
            if ($emptyMode === 'error') {
                $lines[] = $pad . "    throw new \\RuntimeException('Empty collection in foreach');";
            } elseif ($emptyMode === 'null') {
                $emptyVar = $names->fresh('empty' . $idx);
                $lines[] = $pad . "    {$emptyVar} = 'NULL';";
                if ($openExpr !== null) {
                    $lines[] = $pad . "    {$emptyVar} = {$openExpr} . {$emptyVar};";
                }
                if ($closeExpr !== null) {
                    $lines[] = $pad . "    {$emptyVar} .= {$closeExpr};";
                }
                $lines[] = $pad . "    {$partsVar}[] = {$emptyVar};";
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
    private function mergeLoopBindings(string $source, string $target, string $pad): array
    {
        $key = $this->context->scope->local('k');
        $value = $this->context->scope->local('v');
        $prefix = self::FOREACH_LOCAL_BIND_PREFIX;
        return [
            "{$pad}    foreach ({$source} as {$key} => {$value}) {",
            "{$pad}        if (str_starts_with({$key}, '{$prefix}') && array_key_exists({$key}, {$target})) {",
            "{$pad}            throw new \\RuntimeException(\"Dynamic foreach bind key collision: '{{$key}}'\");",
            "{$pad}        }",
            "{$pad}        {$target}[{$key}] = {$value};",
            "{$pad}    }",
        ];
    }

    private function nextDynamicIndex(): int
    {
        $this->dynamicVarIndex++;
        return $this->dynamicVarIndex;
    }
}
