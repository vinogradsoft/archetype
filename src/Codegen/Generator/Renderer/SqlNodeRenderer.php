<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Renderer;

use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Generator\ParamContext;
use Archetype\Codegen\Generator\Planner\FieldSetPlanner;
use Archetype\Codegen\Generator\Planner\SqlParameterNames;
use Archetype\Codegen\Generator\Planner\SqlPolicyPlan;
use Archetype\Codegen\Generator\Planner\SqlVariant;
use Archetype\Codegen\Ir\Sql\SqlBindNode;
use Archetype\Codegen\Ir\Sql\SqlChooseNode;
use Archetype\Codegen\Ir\Sql\SqlForeachNode;
use Archetype\Codegen\Ir\Sql\SqlIfNode;
use Archetype\Codegen\Ir\Sql\SqlSetNode;
use Archetype\Codegen\Ir\Sql\SqlTextNode;
use Archetype\Codegen\Ir\Sql\SqlTrimNode;
use Archetype\Codegen\Ir\Sql\SqlWhereNode;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Runtime\SqlHelper;

/**
 * @phpstan-import-type FieldPart from FieldSetPlanner
 * @phpstan-import-type FieldUpdate from FieldSetPlanner
 * @phpstan-type SqlLocals array{vars: array<string, string>, suffix: string, scope: int}
 */
final class SqlNodeRenderer
{
    private const string FOREACH_LOCAL_BIND_PREFIX = '__foreach_local_';

    private int $dynamicVarIndex = 0;
    private readonly string $dialectArg;

    public function __construct(
        private readonly GeneratorContext $context,
        private readonly ParameterRenderer $parameters,
        private readonly SqlVariant $variant,
    ) {
        $this->dialectArg = $variant->mysqlEscapes ? ", 'mysql'" : '';
    }

    /**
     * @return string[]
     */
    public function renderDynamicSqlLines(
        StatementIr $statement,
        ParamContext $context,
    ): array
    {
        $variant = $this->variant;
        $nodes = $variant->nodes;
        if ($nodes === null) {
            throw new \RuntimeException("Dynamic SQL nodes missing for {$statement->getId()}");
        }
        $textMode = $statement->getTextSubstitution();

        $lines = ['$parts = [];', '$bind = [];'];
        $update = FieldSetPlanner::update($statement, $context->bindings, $nodes);
        if ($update === null) {
            $lines = array_merge($lines, $this->renderSqlNodes($nodes, '$parts', '$bind', 0, ['vars' => [], 'suffix' => '', 'scope' => 0], $context, $textMode));
            $lines[] = "\$sql = \\Archetype\\Codegen\\Runtime\\SqlHelper::normalizeSql(implode('', \$parts){$this->dialectArg});";
            $lines[] = "if (\$sql === '') {";
            $lines[] = "    throw new \\RuntimeException('Empty SQL for {$statement->getId()}');";
            $lines[] = "}";
        } else {
            $lines = array_merge($lines, $this->renderFieldUpdate($update, $context));
        }
        if ($variant->deferred !== null) {
            array_push($lines, ...$this->renderStatementPolicies($variant->deferred));
        }
        if ($statement->getReturning() !== null) {
            $columns = var_export($statement->getReturning(), true);
            $lines[] = "\$sql = \\Archetype\\Codegen\\Runtime\\SqlHelper::appendReturningClause(\$sql, {$columns}{$this->dialectArg});";
        }
        $this->appendBindings($lines, array_values($variant->bindings), $context);
        array_push($lines, ...$this->renderFilters());
        return $lines;
    }

    /** @return list<string> */
    public function renderFilters(): array
    {
        $lines = [];
        foreach ($this->variant->filters as $filter) {
            $clause = var_export($filter, true);
            $lines[] = "\$sql = \\Archetype\\Codegen\\Runtime\\SqlHelper::appendWhereClause(\$sql, {$clause}{$this->dialectArg});";
        }
        return $lines;
    }

    /** @return string[] */
    public function renderStatementPolicies(SqlPolicyPlan $policy): array
    {
        if ($policy->insert !== []) {
            return [
                '$sql = \Archetype\Codegen\Runtime\SqlHelper::applyInsertPolicy($sql, '
                    . $this->context->renderArrayLiteral($policy->insert, 8) . $this->dialectArg . ');',
            ];
        }
        $lines = [];
        foreach ($policy->assignments as $assignment) {
            $assignmentExpr = var_export($assignment, true);
            $lines[] = "\$sql = \\Archetype\\Codegen\\Runtime\\SqlHelper::appendSetAssignment(\$sql, {$assignmentExpr}{$this->dialectArg});";
        }
        foreach ($policy->conditions as $condition) {
            $clause = var_export($condition, true);
            $lines[] = "\$sql = \\Archetype\\Codegen\\Runtime\\SqlHelper::appendWhereClause(\$sql, {$clause}{$this->dialectArg});";
        }
        return $lines;
    }

    /** @param string[] $params */
    private function mapSqlParams(string $sql, array $params, ParamContext $context): string
    {
        return SqlHelper::replaceParamKeys(
            $sql, SqlParameterNames::replacements($params, $context->paramKeyMap), $this->variant->lexerMode(),
        );
    }

    /**
     * @param array<\Archetype\Codegen\Ir\Sql\SqlNode> $nodes
     * @param SqlLocals $locals
     * @return string[]
     */
    private function renderSqlNodes(
        array $nodes,
        string $partsVar,
        string $bindVar,
        int $indent,
        array $locals,
        ParamContext $context,
        ?string $textMode
    ): array {
        $lines = [];
        $pad = str_repeat(' ', $indent);

        foreach ($nodes as $node) {
            if ($node instanceof SqlTextNode) {
                $localParams = [];
                $regularParams = [];
                $textValues = [];
                foreach ($node->getParams() as $param) {
                    $localInfo = $this->parameters->renderLocal($param, $context, $locals);
                    if ($localInfo !== null) {
                        $localParams[$param] = $localInfo;
                        continue;
                    }
                    $regularParams[] = $param;
                }
                foreach ($node->getTextParams() as $param) {
                    $localInfo = $this->parameters->renderLocal($param, $context, $locals);
                    if ($localInfo !== null) {
                        $textValues[$param] = $localInfo;
                        continue;
                    }
                    $textValues[$param] = $this->parameters->renderParamValueExpr($param, $context);
                }
                $sql = $this->context->renderSqlNowdoc($localParams === []
                    ? $this->mapSqlParams($node->getSql(), $regularParams, $context)
                    : $node->getSql());
                $sqlVar = null;
                if ($localParams === [] && $textValues === []) {
                    $lines[] = $pad . "{$partsVar}[] = {$sql};";
                } else {
                    $sqlVar = '$sql' . $this->nextDynamicIndex();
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
                        $keyVar = '$key' . $site;
                        $keys[$param] = $keyVar;
                        $keyBase = self::FOREACH_LOCAL_BIND_PREFIX . $site;
                        $lines[] = $pad . "{$keyVar} = '{$keyBase}_' . {$locals['suffix']};";
                        $lines[] = $pad . "{$bindVar}[{$keyVar}] = {$value};";
                    }
                    $map = $this->renderExprMap($keys);
                    $lines[] = $pad . "{$sqlVar} = \\Archetype\\Codegen\\Runtime\\SqlHelper::replaceParamKeys({$sqlVar}, {$map}{$this->dialectArg});";
                }
                $this->appendBindings($lines, $regularParams, $context, $bindVar, $pad);
                if ($textValues !== [] && $textMode !== null) {
                    $textMapExpr = $this->renderExprMap($textValues);
                    $modeExpr = var_export($textMode, true);
                    $site = var_export((string)$this->nextDynamicIndex(), true);
                    if ($locals['suffix'] !== '') {
                        $site .= " . '_' . " . $locals['suffix'];
                    }
                    $lines[] = $pad . "{$sqlVar} = \\Archetype\\Codegen\\Runtime\\SqlHelper::replaceTextParams({$sqlVar}, {$textMapExpr}, {$modeExpr}, {$bindVar}, {$site}{$this->dialectArg});";
                }
                if ($sqlVar !== null) {
                    $lines[] = $pad . "{$partsVar}[] = {$sqlVar};";
                }
                continue;
            }
            if ($node instanceof SqlBindNode) {
                $name = $node->getName();
                $expr = $this->parameters->renderExpression($node->getExpr(), $context, $locals);
                $var = $context->variable($name);
                if ($locals['suffix'] !== '') {
                    $var = '$__value' . $this->nextDynamicIndex();
                    $locals['vars'][$name] = $var;
                }
                $lines[] = $pad . "{$var} = {$expr};";
                continue;
            }
            if ($node instanceof SqlIfNode) {
                $test = $this->parameters->renderExpression($node->getTest(), $context, $locals);
                $lines[] = $pad . "if ({$test}) {";
                $lines = array_merge(
                    $lines,
                    $this->renderSqlNodes($node->getChildren(), $partsVar, $bindVar, $indent + 4, $locals, $context, $textMode)
                );
                $lines[] = $pad . "}";
                continue;
            }
            if ($node instanceof SqlChooseNode) {
                $whens = $node->getWhens();
                foreach ($whens as $idx => $when) {
                    $prefix = $idx === 0 ? 'if' : 'elseif';
                    $test = $this->parameters->renderExpression($when->getTest(), $context, $locals);
                    $lines[] = $pad . "{$prefix} ({$test}) {";
                    $lines = array_merge(
                        $lines,
                        $this->renderSqlNodes($when->getChildren(), $partsVar, $bindVar, $indent + 4, $locals, $context, $textMode)
                    );
                    $lines[] = $pad . "}";
                }
                $otherwise = $node->getOtherwise();
                if ($otherwise !== null) {
                    $lines[] = $pad . "else {";
                    $lines = array_merge(
                        $lines,
                        $this->renderSqlNodes($otherwise, $partsVar, $bindVar, $indent + 4, $locals, $context, $textMode)
                    );
                    $lines[] = $pad . "}";
                }
                continue;
            }
            if ($node instanceof SqlWhereNode || $node instanceof SqlSetNode || $node instanceof SqlTrimNode) {
                array_push($lines, ...$this->renderClause($node, $partsVar, $bindVar, $indent, $locals, $context, $textMode));
                continue;
            }
            if ($node instanceof SqlForeachNode) {
                $lines = array_merge($lines, $this->renderForeachNode($node, $partsVar, $bindVar, $indent, $locals, $context, $textMode));
                continue;
            }
            throw new \RuntimeException('Unsupported SQL node type');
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

    /**
     * @param SqlLocals $locals
     * @return string[]
     */
    private function renderClause(
        SqlWhereNode|SqlSetNode|SqlTrimNode $node,
        string $partsVar,
        string $bindVar,
        int $indent,
        array $locals,
        ParamContext $context,
        ?string $textMode
    ): array {
        $pad = str_repeat(' ', $indent);
        $idx = $this->nextDynamicIndex();
        $localParts = '$parts' . $idx;
        $localBind = '$bind' . $idx;
        $localSql = '$sql' . $idx;

        $lines = [];
        $lines[] = $pad . "{$localParts} = [];";
        $lines[] = $pad . "{$localBind} = [];";
        $parts = $node instanceof SqlSetNode && $locals['vars'] === [] && $textMode === null
            ? FieldSetPlanner::parts($node, $context->bindings)
            : null;
        $lines = array_merge($lines, $parts === null
            ? $this->renderSqlNodes($node->getChildren(), $localParts, $localBind, $indent, $locals, $context, $textMode)
            : $this->renderFieldParts($parts, $context, $localParts, $localBind, $pad));
        $lines[] = $pad . "{$localSql} = \\Archetype\\Codegen\\Runtime\\SqlHelper::normalizeSql(implode('', {$localParts}){$this->dialectArg});";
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
        $lines[] = $pad . "{$localSql} = \\Archetype\\Codegen\\Runtime\\SqlHelper::{$call};";
        $lines[] = $pad . "if ({$localSql} !== '') {";
        $lines[] = $pad . "    {$partsVar}[] = {$localSql};";
        $lines[] = $pad . "    foreach ({$localBind} as \$k => \$v) {";
        $lines[] = $pad . "        {$bindVar}[\$k] = \$v;";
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
        $lines = array_merge($lines, $this->renderFieldParts($plan['parts'], $context, '$parts', '$bind', ''));
        $this->appendBindings($lines, $tail->getParams(), $context);

        $prefix = $this->mapSqlParams($head->getSql(), $head->getParams(), $context);
        $suffix = $this->mapSqlParams($tail->getSql(), $tail->getParams(), $context);
        $separator = var_export($plan['separator'], true);
        $lines[] = '$sql = ' . var_export($prefix . ' SET ', true) . " . implode({$separator}, \$parts) . "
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
        string $bindVar = '$bind',
        string $pad = ''
    ): void {
        foreach ($params as $param) {
            $key = $context->paramKeyMap[$param] ?? $param;
            $value = $this->parameters->renderParamValueExpr($param, $context);
            $lines[] = $pad . "{$bindVar}['{$key}'] = {$value};";
        }
    }

    /**
     * @param SqlLocals $locals
     * @return string[]
     */
    private function renderForeachNode(
        SqlForeachNode $node,
        string $partsVar,
        string $bindVar,
        int $indent,
        array $locals,
        ParamContext $context,
        ?string $textMode
    ): array {
        $pad = str_repeat(' ', $indent);
        $idx = $this->nextDynamicIndex();
        $items = '$items' . $idx;
        $itemsBind = '$bindItems' . $idx;
        $iterVar = '$__i' . $idx;
        $collection = $node->getCollection();
        $collectionVar = $this->parameters->renderLocal($collection, $context, $locals)
            ?? $this->parameters->renderParamValueExpr($collection, $context);
        $collectionTmp = '$__collection' . $idx;
        $itemVar = '$__item' . $idx;
        $indexName = $node->getIndex();
        $indexVar = '$__index' . $idx;
        $innerParts = '$parts' . $idx;
        $innerBind = '$bind' . $idx;
        $innerSql = '$sql' . $idx;
        $joinedSql = '$joined' . $idx;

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

        // Each SQL occurrence has its own key. Outer values used by the inner
        // loop need the same complete sequence of counters as the inner item.
        $childLocals = $locals;
        $childLocals['scope'] = $node->scope;
        $childLocals['suffix'] = $locals['suffix'] === '' ? $iterVar : $locals['suffix'] . " . '_' . " . $iterVar;
        $childLocals['vars'][$node->getItem()] = $itemVar;
        if ($indexName !== null) {
            $childLocals['vars'][$indexName] = $indexVar;
        }
        $lines = array_merge(
            $lines,
            $this->renderSqlNodes($node->getChildren(), $innerParts, $innerBind, $indent + 4, $childLocals, $context, $textMode)
        );
        $lines[] = $pad . "    {$innerSql} = \\Archetype\\Codegen\\Runtime\\SqlHelper::normalizeSql(implode('', {$innerParts}){$this->dialectArg});";
        $lines[] = $pad . "    if ({$innerSql} === '') {";
        $lines[] = $pad . "        continue;";
        $lines[] = $pad . "    }";
        $lines[] = $pad . "    {$items}[] = {$innerSql};";
        $lines[] = $pad . "    foreach ({$innerBind} as \$k => \$v) {";
        $lines[] = $pad . "        if (str_starts_with(\$k, '" . self::FOREACH_LOCAL_BIND_PREFIX . "') && array_key_exists(\$k, {$itemsBind})) {";
        $lines[] = $pad . "            throw new \\RuntimeException(\"Dynamic foreach bind key collision: '{\$k}'\");";
        $lines[] = $pad . "        }";
        $lines[] = $pad . "        {$itemsBind}[\$k] = \$v;";
        $lines[] = $pad . "    }";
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
        $lines[] = $pad . "    foreach ({$itemsBind} as \$k => \$v) {";
        $lines[] = $pad . "        if (str_starts_with(\$k, '" . self::FOREACH_LOCAL_BIND_PREFIX . "') && array_key_exists(\$k, {$bindVar})) {";
        $lines[] = $pad . "            throw new \\RuntimeException(\"Dynamic foreach bind key collision: '{\$k}'\");";
        $lines[] = $pad . "        }";
        $lines[] = $pad . "        {$bindVar}[\$k] = \$v;";
        $lines[] = $pad . "    }";
        $lines[] = $pad . "}";
        if ($emptyMode !== '' && $emptyMode !== 'skip') {
            $lines[] = $pad . "else {";
            if ($emptyMode === 'error') {
                $lines[] = $pad . "    throw new \\RuntimeException('Empty collection in foreach');";
            } elseif ($emptyMode === 'null') {
                $emptyVar = '$empty' . $idx;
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
                array_push($lines, ...$this->renderSqlNodes(
                    [$emptySql], $partsVar, $bindVar, $indent + 4, $locals, $context, $textMode,
                ));
            }
            $lines[] = $pad . "}";
        }

        return $lines;
    }

    private function nextDynamicIndex(): int
    {
        $this->dynamicVarIndex++;
        return $this->dynamicVarIndex;
    }
}
