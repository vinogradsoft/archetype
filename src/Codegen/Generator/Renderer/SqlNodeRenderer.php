<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Renderer;

use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Generator\ParamContext;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Ir\Sql\SqlBindNode;
use Archetype\Codegen\Ir\Sql\SqlChooseNode;
use Archetype\Codegen\Ir\Sql\SqlForeachNode;
use Archetype\Codegen\Ir\Sql\SqlIfNode;
use Archetype\Codegen\Ir\Sql\SqlSetNode;
use Archetype\Codegen\Ir\Sql\SqlTextNode;
use Archetype\Codegen\Ir\Sql\SqlTrimNode;
use Archetype\Codegen\Ir\Sql\SqlWhereNode;

final class SqlNodeRenderer
{
    private const string FOREACH_LOCAL_BIND_PREFIX = '__foreach_local_';

    private int $dynamicVarIndex = 0;

    public function __construct(
        private readonly GeneratorContext $context,
        private readonly BindPlanBuilder $bindPlanBuilder,
        private readonly PropertyAccessRenderer $propertyAccess
    ) {}

    public function reset(): void
    {
        $this->dynamicVarIndex = 0;
    }

    /**
     * @return string[]
     */
    public function renderDynamicSqlLines(
        StatementIr $statement,
        ParamContext $context,
        ?string $criteriaParam = null,
        ?string $projectionParam = null,
        ?string $paginationParam = null,
        ?string $policyScopeParam = null,
        bool $invalidateResultCache = false,
        ?array $invalidateResultCacheRegions = null
    ): array
    {
        $nodes = $statement->getSqlNodes();
        if ($nodes === null) {
            throw new \RuntimeException("Dynamic SQL nodes missing for {$statement->getId()}");
        }
        $textMode = $statement->getTextSubstitution();

        $kind = $statement->getKind();
        $method = match ($kind) {
            StatementIr::KIND_SELECT => $statement->isStream() ? 'selectStream' : 'select',
            StatementIr::KIND_INSERT => 'insert',
            StatementIr::KIND_UPDATE => 'update',
            StatementIr::KIND_DELETE => 'delete',
            default => throw new \RuntimeException("Unsupported statement kind: {$kind}"),
        };

        $lines = [];
        $lines[] = "\$parts = [];";
        $lines[] = "\$bind = [];";
        $lines = array_merge($lines, $this->renderSqlNodes($nodes, '$parts', '$bind', 0, [], $context, $textMode));
        $lines[] = "\$sql = \\Archetype\\Codegen\\Runtime\\SqlHelper::normalizeSql(implode('', \$parts));";
        $lines[] = "if (\$sql === '') {";
        $lines[] = "    throw new \\RuntimeException('Empty SQL for {$statement->getId()}');";
        $lines[] = "}";
        $policyLines = $this->renderSelectPolicyLines($statement, $context);
        if ($policyLines !== []) {
            $lines = array_merge($lines, $policyLines);
        }
        $auditSqlLines = $this->renderAuditPolicyLines($statement, $context);
        if ($auditSqlLines !== []) {
            $lines = array_merge($lines, $auditSqlLines);
        }
        $tenantSqlLines = $this->renderTenantPolicyLines($statement, $context);
        if ($tenantSqlLines !== []) {
            $lines = array_merge($lines, $tenantSqlLines);
        }
        $lockClause = $statement->getLockClause();
        $lines[] = "\$bind = \$bind !== [] ? \$bind : [];";
        $policyBindLines = $this->renderSelectPolicyBindLines($statement, $context);
        if ($policyBindLines !== []) {
            $lines = array_merge($lines, $policyBindLines);
        }
        $auditBindLines = $this->renderAuditPolicyBindLines($statement, $context);
        if ($auditBindLines !== []) {
            $lines = array_merge($lines, $auditBindLines);
        }
        $tenantBindLines = $this->renderTenantPolicyBindLines($statement, $context);
        if ($tenantBindLines !== []) {
            $lines = array_merge($lines, $tenantBindLines);
        }
        if ($statement->getKind() === StatementIr::KIND_SELECT && $policyScopeParam !== null) {
            $lines[] = "\$__policyScope = {$policyScopeParam}->providePolicyScope();";
            $lines[] = "\$__policyWhere = \$__policyScope->getWhereClause();";
            $lines[] = "if (\$__policyWhere !== '') {";
            $lines[] = "    \$sql = \\Archetype\\Codegen\\Runtime\\SqlHelper::appendWhereClause(\$sql, \$__policyWhere);";
            $lines[] = "}";
            $lines[] = "\$__policyBind = \$__policyScope->getBindings();";
            $lines[] = "if (\$__policyBind !== []) {";
            $lines[] = "    foreach (\$__policyBind as \$__k => \$__v) {";
            $lines[] = "        if (array_key_exists(\$__k, \$bind)) {";
            $lines[] = "            throw new \\RuntimeException(\"Policy scope binding key '{\$__k}' collides with existing bind\");";
            $lines[] = "        }";
            $lines[] = "        \$bind[\$__k] = \$__v;";
            $lines[] = "    }";
            $lines[] = "}";
        }
        if ($projectionParam !== null) {
            $lines[] = "\$sql = {$projectionParam}->apply(\$sql);";
        }
        if ($criteriaParam !== null) {
            $lines[] = "\$criteriaResult = {$criteriaParam}->apply(\$sql, \$bind);";
            $lines[] = "\$sql = \$criteriaResult['sql'];";
            $lines[] = "\$bind = \$criteriaResult['bind'];";
        }
        if ($paginationParam !== null) {
            $lines[] = "\$paginationResult = {$paginationParam}->apply(\$sql, \$bind);";
            $lines[] = "\$sql = \$paginationResult['sql'];";
            $lines[] = "\$bind = \$paginationResult['bind'];";
        }
        if ($lockClause !== null) {
            $lockExpr = var_export($lockClause, true);
            $lines[] = "\$sql = \\Archetype\\Codegen\\Runtime\\SqlHelper::appendLock(\$sql, {$lockExpr});";
        }
        $lines[] = "\$bind = \$bind !== [] ? \$bind : null;";
        $resultCacheTtl = $statement->getResultCacheTtl();
        if ($kind === StatementIr::KIND_SELECT && $resultCacheTtl !== null) {
            $cacheRegionExpr = var_export($statement->getResultCacheRegion(), true);
            $cacheModeExpr = var_export($statement->getResultCacheMode(), true);
            $lines[] = "\$__cacheKey = \$this->resultCacheKey({$cacheRegionExpr}, \$sql, \$bind);";
            $lines[] = "\$__cached = \$this->resultCacheGet({$cacheRegionExpr}, {$cacheModeExpr}, \$__cacheKey);";
            $lines[] = "if (\$__cached !== null) {";
            $lines[] = "    return \$__cached;";
            $lines[] = "}";
            $lines[] = "\$__rows = \$client->{$method}(\$sql, \$bind);";
            $lines[] = "return \$this->resultCachePut({$cacheRegionExpr}, {$cacheModeExpr}, \$__cacheKey, {$resultCacheTtl}, \$__rows);";
        } elseif ($invalidateResultCache) {
            $lines[] = "\$__result = \$client->{$method}(\$sql, \$bind);";
            if ($invalidateResultCacheRegions === null || $invalidateResultCacheRegions === []) {
                $lines[] = "\$this->resultCacheInvalidateQueryRegions(\$client->getTransactionManager());";
            } else {
                $regionsExpr = $this->renderStringListExpr($invalidateResultCacheRegions);
                $lines[] = "\$this->resultCacheInvalidateQueryRegions(\$client->getTransactionManager(), {$regionsExpr});";
            }
            $lines[] = "return \$__result;";
        } else {
            $lines[] = "return \$client->{$method}(\$sql, \$bind);";
        }

        return $lines;
    }

    /**
     * @param string[] $values
     */
    private function renderStringListExpr(array $values): string
    {
        if ($values === []) {
            return '[]';
        }

        $parts = [];
        foreach ($values as $value) {
            $parts[] = var_export($value, true);
        }

        return '[' . implode(', ', $parts) . ']';
    }

    /**
     * @return string[]
     */
    private function renderAuditPolicyLines(StatementIr $statement, ParamContext $context): array
    {
        $replacements = [];
        foreach ($statement->getAuditBindParams() as $param) {
            $mapped = $context->paramKeyMap[$param] ?? $param;
            if ($mapped !== $param) {
                $replacements[$param] = $mapped;
            }
        }

        $lines = [];
        foreach ($statement->getAuditInsertColumns() as $idx => $column) {
            $value = $statement->getAuditInsertValues()[$idx] ?? null;
            if ($value === null) {
                continue;
            }
            if ($replacements !== []) {
                $value = \Archetype\Codegen\Runtime\SqlHelper::replaceParamKeys($value, $replacements);
            }
            $columnExpr = var_export($column, true);
            $valueExpr = var_export($value, true);
            $lines[] = "\$sql = \\Archetype\\Codegen\\Runtime\\SqlHelper::appendInsertColumnValue(\$sql, {$columnExpr}, {$valueExpr});";
        }
        foreach ($statement->getAuditUpdateAssignments() as $assignment) {
            if ($replacements !== []) {
                $assignment = \Archetype\Codegen\Runtime\SqlHelper::replaceParamKeys($assignment, $replacements);
            }
            $assignmentExpr = var_export($assignment, true);
            $lines[] = "\$sql = \\Archetype\\Codegen\\Runtime\\SqlHelper::appendSetAssignment(\$sql, {$assignmentExpr});";
        }
        return $lines;
    }

    /**
     * @return string[]
     */
    private function renderAuditPolicyBindLines(StatementIr $statement, ParamContext $context): array
    {
        $params = $statement->getAuditBindParams();
        if ($params === []) {
            return [];
        }
        $lines = [];
        foreach ($params as $param) {
            $key = $context->paramKeyMap[$param] ?? $param;
            $valueExpr = $this->bindPlanBuilder->renderParamValueExpr($param, $context);
            $lines[] = "\$bind['{$key}'] = {$valueExpr};";
        }
        return $lines;
    }

    /**
     * @return string[]
     */
    private function renderTenantPolicyLines(StatementIr $statement, ParamContext $context): array
    {
        $tenantColumn = $statement->getTenantColumn();
        $tenantParam = $statement->getTenantParam();
        if ($tenantColumn === null || $tenantParam === null) {
            return [];
        }
        $key = $context->paramKeyMap[$tenantParam] ?? $tenantParam;
        $columnExpr = var_export($tenantColumn, true);
        if ($statement->getKind() === StatementIr::KIND_INSERT) {
            $valueExpr = var_export(':' . $key, true);
            return [
                "\$sql = \\Archetype\\Codegen\\Runtime\\SqlHelper::appendInsertColumnValue(\$sql, {$columnExpr}, {$valueExpr});",
            ];
        }
        $clauseExpr = var_export($tenantColumn . ' = :' . $key, true);
        return [
            "\$sql = \\Archetype\\Codegen\\Runtime\\SqlHelper::appendWhereClause(\$sql, {$clauseExpr});",
        ];
    }

    /**
     * @return string[]
     */
    private function renderTenantPolicyBindLines(StatementIr $statement, ParamContext $context): array
    {
        $tenantParam = $statement->getTenantParam();
        if ($tenantParam === null) {
            return [];
        }
        $key = $context->paramKeyMap[$tenantParam] ?? $tenantParam;
        $valueExpr = $this->bindPlanBuilder->renderParamValueExpr($tenantParam, $context);
        return [
            "\$bind['{$key}'] = {$valueExpr};",
        ];
    }

    /**
     * @return string[]
     */
    private function renderSelectPolicyLines(StatementIr $statement, ParamContext $context): array
    {
        if ($statement->getKind() !== StatementIr::KIND_SELECT) {
            return [];
        }

        $replacements = [];
        foreach ($statement->getGlobalFilterParams() as $param) {
            $mapped = $context->paramKeyMap[$param] ?? $param;
            if ($mapped !== $param) {
                $replacements[$param] = $mapped;
            }
        }

        $lines = [];
        foreach ($statement->getGlobalFilters() as $clause) {
            if ($replacements !== []) {
                $clause = \Archetype\Codegen\Runtime\SqlHelper::replaceParamKeys($clause, $replacements);
            }
            $clauseExpr = var_export($clause, true);
            $lines[] = "\$sql = \\Archetype\\Codegen\\Runtime\\SqlHelper::appendWhereClause(\$sql, {$clauseExpr});";
        }

        $softDeleteColumn = $statement->getSoftDeleteColumn();
        if ($softDeleteColumn === null) {
            return $lines;
        }

        $clauseExpr = var_export($softDeleteColumn . ' IS NULL', true);
        $withDeletedParam = $statement->getWithDeletedParam();
        if ($withDeletedParam !== null) {
            $lines[] = "if (\${$withDeletedParam} !== true) {";
            $lines[] = "    \$sql = \\Archetype\\Codegen\\Runtime\\SqlHelper::appendWhereClause(\$sql, {$clauseExpr});";
            $lines[] = "}";
            return $lines;
        }

        $lines[] = "\$sql = \\Archetype\\Codegen\\Runtime\\SqlHelper::appendWhereClause(\$sql, {$clauseExpr});";
        return $lines;
    }

    /**
     * @return string[]
     */
    private function renderSelectPolicyBindLines(StatementIr $statement, ParamContext $context): array
    {
        if ($statement->getKind() !== StatementIr::KIND_SELECT) {
            return [];
        }
        $params = $statement->getGlobalFilterParams();
        if ($params === []) {
            return [];
        }
        $lines = [];
        foreach ($params as $param) {
            $key = $context->paramKeyMap[$param] ?? $param;
            $valueExpr = $this->bindPlanBuilder->renderParamValueExpr($param, $context);
            $lines[] = "\$bind['{$key}'] = {$valueExpr};";
        }
        return $lines;
    }

    /**
     * @param array<\Archetype\Codegen\Ir\Sql\SqlNode> $nodes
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
                    $localInfo = $this->resolveLocalParam($param, $locals, $context);
                    if ($localInfo !== null) {
                        $localParams[$param] = $localInfo;
                        continue;
                    }
                    $regularParams[] = $param;
                }
                foreach ($node->getTextParams() as $param) {
                    $localInfo = $this->resolveLocalParam($param, $locals, $context);
                    if ($localInfo !== null) {
                        $textValues[$param] = $localInfo['value'];
                        continue;
                    }
                    $textValues[$param] = $this->bindPlanBuilder->renderParamValueExpr($param, $context);
                }
                $regularReplacements = $this->bindPlanBuilder->buildReplacementMap(
                    $regularParams,
                    $context->paramKeyMap
                );
                $needsSqlVar = $localParams !== [] || $regularReplacements !== [] || $textValues !== [];
                if (!$needsSqlVar) {
                    $sql = $this->context->renderSqlNowdoc($node->getSql());
                    $lines[] = $pad . "{$partsVar}[] = {$sql};";
                    foreach ($regularParams as $param) {
                        $key = $context->paramKeyMap[$param] ?? $param;
                        $valueExpr = $this->bindPlanBuilder->renderParamValueExpr($param, $context);
                        $lines[] = $pad . "{$bindVar}['{$key}'] = {$valueExpr};";
                    }
                    continue;
                }

                $sqlVar = '$sql' . $this->nextDynamicIndex();
                $lines[] = $pad . "{$sqlVar} = " . $this->context->renderSqlNowdoc($node->getSql()) . ";";
                if ($regularReplacements !== []) {
                    $replaceExpr = $this->context->renderArrayLiteral($regularReplacements, $indent);
                    $lines[] = $pad . "{$sqlVar} = \\Archetype\\Codegen\\Runtime\\SqlHelper::replaceParamKeys({$sqlVar}, {$replaceExpr});";
                }
                foreach ($localParams as $param => $info) {
                    $keyVar = '$key' . $this->nextDynamicIndex();
                    $paramExpr = var_export($param, true);
                    $keyBase = $this->sanitizeLocalParamName($param);
                    $lines[] = $pad . "{$keyVar} = '{$keyBase}_' . {$info['suffix']};";
                    $lines[] = $pad . "{$sqlVar} = \\Archetype\\Codegen\\Runtime\\SqlHelper::replaceParamKeys({$sqlVar}, [{$paramExpr} => {$keyVar}]);";
                    $lines[] = $pad . "{$bindVar}[{$keyVar}] = {$info['value']};";
                }
                foreach ($regularParams as $param) {
                    $key = $context->paramKeyMap[$param] ?? $param;
                    $valueExpr = $this->bindPlanBuilder->renderParamValueExpr($param, $context);
                    $lines[] = $pad . "{$bindVar}['{$key}'] = {$valueExpr};";
                }
                if ($textValues !== [] && $textMode !== null) {
                    $textMapExpr = $this->renderExprMap($textValues);
                    $modeExpr = var_export($textMode, true);
                    $lines[] = $pad . "{$sqlVar} = \\Archetype\\Codegen\\Runtime\\SqlHelper::replaceTextParams({$sqlVar}, {$textMapExpr}, {$modeExpr});";
                    $lines[] = $pad . "\$__textBind = \\Archetype\\Codegen\\Runtime\\SqlHelper::extractBindableQueryParams({$textMapExpr});";
                    $lines[] = $pad . "if (\$__textBind !== []) { foreach (\$__textBind as \$__k => \$__v) { {$bindVar}[\$__k] = \$__v; } }";
                }
                $lines[] = $pad . "{$partsVar}[] = {$sqlVar};";
                continue;
            }
            if ($node instanceof SqlBindNode) {
                $name = $node->getName();
                $expr = $this->bindPlanBuilder->renderBindExpr($node->getExpr(), $context, $locals);
                $lines[] = $pad . "\${$name} = {$expr};";
                continue;
            }
            if ($node instanceof SqlIfNode) {
                $test = $this->bindPlanBuilder->renderTestExpr($node->getTest(), $context, $locals);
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
                    $test = $this->bindPlanBuilder->renderTestExpr($when->getTest(), $context, $locals);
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
            if ($node instanceof SqlWhereNode) {
                $lines = array_merge($lines, $this->renderWhereNode($node, $partsVar, $bindVar, $indent, $locals, $context, $textMode));
                continue;
            }
            if ($node instanceof SqlSetNode) {
                $lines = array_merge($lines, $this->renderSetNode($node, $partsVar, $bindVar, $indent, $locals, $context, $textMode));
                continue;
            }
            if ($node instanceof SqlTrimNode) {
                $lines = array_merge($lines, $this->renderTrimNode($node, $partsVar, $bindVar, $indent, $locals, $context, $textMode));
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
     * @param array<string, array{suffix:string, var:string, kind:string}> $locals
     * @return array{suffix:string, value:string}|null
     */
    private function resolveLocalParam(string $param, array $locals, ParamContext $context): ?array
    {
        if (isset($locals[$param])) {
            $info = $locals[$param];
            return [
                'suffix' => $info['suffix'],
                'value' => $info['var'],
            ];
        }
        $dotPos = strpos($param, '.');
        if ($dotPos === false) {
            return null;
        }
        $root = substr($param, 0, $dotPos);
        $info = $locals[$root] ?? null;
        if ($info === null) {
            return null;
        }
        if ($info['kind'] !== 'item') {
            throw new \RuntimeException("Local param '{$root}' does not support property paths");
        }
        $parts = explode('.', $param);
        array_shift($parts);
        if (count($parts) !== 1) {
            throw new \RuntimeException("Local param '{$root}' has invalid property path: {$param}");
        }
        $expr = $this->propertyAccess->renderPropertyAccessExpr($info['var'], $parts[0], null, null);
        return [
            'suffix' => $info['suffix'],
            'value' => $expr,
        ];
    }

    private function sanitizeLocalParamName(string $param): string
    {
        return self::FOREACH_LOCAL_BIND_PREFIX . str_replace('.', '_', $param);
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
     * @return string[]
     */
    private function renderWhereNode(
        SqlWhereNode $node,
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
        $lines = array_merge(
            $lines,
            $this->renderSqlNodes($node->getChildren(), $localParts, $localBind, $indent, $locals, $context, $textMode)
        );
        $lines[] = $pad . "{$localSql} = \\Archetype\\Codegen\\Runtime\\SqlHelper::normalizeSql(implode('', {$localParts}));";
        $lines[] = $pad . "{$localSql} = \\Archetype\\Codegen\\Runtime\\SqlHelper::applyWhere({$localSql});";
        $lines[] = $pad . "if ({$localSql} !== '') {";
        $lines[] = $pad . "    {$partsVar}[] = {$localSql};";
        $lines[] = $pad . "    foreach ({$localBind} as \$k => \$v) {";
        $lines[] = $pad . "        {$bindVar}[\$k] = \$v;";
        $lines[] = $pad . "    }";
        $lines[] = $pad . "}";

        return $lines;
    }

    /**
     * @return string[]
     */
    private function renderSetNode(
        SqlSetNode $node,
        string $partsVar,
        string $bindVar,
        int $indent,
        array $locals,
        ParamContext $context,
        ?string $textMode
    ): array {
        $optimized = $this->renderSetNodeForFields($node, $partsVar, $bindVar, $indent, $locals, $context, $textMode);
        if ($optimized !== null) {
            return $optimized;
        }

        $pad = str_repeat(' ', $indent);
        $idx = $this->nextDynamicIndex();
        $localParts = '$parts' . $idx;
        $localBind = '$bind' . $idx;
        $localSql = '$sql' . $idx;

        $lines = [];
        $lines[] = $pad . "{$localParts} = [];";
        $lines[] = $pad . "{$localBind} = [];";
        $lines = array_merge(
            $lines,
            $this->renderSqlNodes($node->getChildren(), $localParts, $localBind, $indent, $locals, $context, $textMode)
        );
        $lines[] = $pad . "{$localSql} = \\Archetype\\Codegen\\Runtime\\SqlHelper::normalizeSql(implode('', {$localParts}));";
        $lines[] = $pad . "{$localSql} = \\Archetype\\Codegen\\Runtime\\SqlHelper::applySet({$localSql});";
        $lines[] = $pad . "if ({$localSql} !== '') {";
        $lines[] = $pad . "    {$partsVar}[] = {$localSql};";
        $lines[] = $pad . "    foreach ({$localBind} as \$k => \$v) {";
        $lines[] = $pad . "        {$bindVar}[\$k] = \$v;";
        $lines[] = $pad . "    }";
        $lines[] = $pad . "}";

        return $lines;
    }

    /**
     * @return string[]|null
     */
    private function renderSetNodeForFields(
        SqlSetNode $node,
        string $partsVar,
        string $bindVar,
        int $indent,
        array $locals,
        ParamContext $context,
        ?string $textMode
    ): ?array {
        if ($textMode !== null) {
            return null;
        }
        if (!isset($context->paramNameSet['fields']) || !$this->isArrayParam($context, 'fields')) {
            return null;
        }
        if ($locals !== []) {
            return null;
        }

        $blocks = [];
        foreach ($node->getChildren() as $child) {
            if ($child instanceof SqlTextNode) {
                if (trim($child->getSql()) === '') {
                    continue;
                }
                return null;
            }
            if (!$child instanceof SqlIfNode) {
                return null;
            }
            $test = $child->getTest();
            $params = $test->getParams();
            if (count($params) !== 1) {
                return null;
            }
            $param = $params[0];
            if (!str_starts_with($param, 'fields.')) {
                return null;
            }
            $field = substr($param, 7);
            if ($field === '' || str_contains($field, '.')) {
                return null;
            }
            $expected = '$fields->' . $field;
            $php = $test->getPhp();
            if ($php !== $expected && $php !== '(' . $expected . ')') {
                return null;
            }

            $sql = '';
            $sqlParams = [];
            $textParams = [];
            foreach ($child->getChildren() as $sub) {
                if (!$sub instanceof SqlTextNode) {
                    return null;
                }
                $sql .= $sub->getSql();
                $sqlParams = array_merge($sqlParams, $sub->getParams());
                $textParams = array_merge($textParams, $sub->getTextParams());
            }
            if ($textParams !== []) {
                return null;
            }
            $sqlParams = array_values(array_unique($sqlParams));
            $blocks[] = [
                'field' => $field,
                'sql' => $sql,
                'params' => $sqlParams,
            ];
        }

        if ($blocks === []) {
            return null;
        }

        $pad = str_repeat(' ', $indent);
        $idx = $this->nextDynamicIndex();
        $localParts = '$parts' . $idx;
        $localBind = '$bind' . $idx;
        $localSql = '$sql' . $idx;

        $lines = [];
        $lines[] = $pad . "{$localParts} = [];";
        $lines[] = $pad . "{$localBind} = [];";
        foreach ($blocks as $block) {
            $fieldExpr = var_export($block['field'], true);
            $lines[] = $pad . "if (array_key_exists({$fieldExpr}, \$fields)) {";

            $sql = $block['sql'];
            $replacements = $this->bindPlanBuilder->buildReplacementMap($block['params'], $context->paramKeyMap);
            if ($replacements !== []) {
                $sql = \Archetype\Codegen\Runtime\SqlHelper::replaceParamKeys($sql, $replacements);
            }
            $sqlExpr = $this->context->renderSqlNowdoc($sql);
            $lines[] = $pad . "    {$localParts}[] = {$sqlExpr};";

            foreach ($block['params'] as $param) {
                $key = $context->paramKeyMap[$param] ?? $param;
                $valueExpr = $this->bindPlanBuilder->renderParamValueExpr($param, $context);
                $lines[] = $pad . "    {$localBind}['{$key}'] = {$valueExpr};";
            }

            $lines[] = $pad . "}";
        }
        $lines[] = $pad . "{$localSql} = \\Archetype\\Codegen\\Runtime\\SqlHelper::normalizeSql(implode('', {$localParts}));";
        $lines[] = $pad . "{$localSql} = \\Archetype\\Codegen\\Runtime\\SqlHelper::applySet({$localSql});";
        $lines[] = $pad . "if ({$localSql} !== '') {";
        $lines[] = $pad . "    {$partsVar}[] = {$localSql};";
        $lines[] = $pad . "    foreach ({$localBind} as \$k => \$v) {";
        $lines[] = $pad . "        {$bindVar}[\$k] = \$v;";
        $lines[] = $pad . "    }";
        $lines[] = $pad . "}";

        return $lines;
    }

    private function isArrayParam(ParamContext $context, string $name): bool
    {
        $typeInfo = $context->paramTypes[$name] ?? null;
        if ($typeInfo === null) {
            return false;
        }
        return $typeInfo['builtin'] && $typeInfo['type'] === 'array';
    }

    /**
     * @return string[]
     */
    private function renderTrimNode(
        SqlTrimNode $node,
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

        $prefix = $node->getPrefix();
        $suffix = $node->getSuffix();
        $prefixExpr = $prefix !== null ? var_export($prefix, true) : 'null';
        $suffixExpr = $suffix !== null ? var_export($suffix, true) : 'null';
        $prefixOverrides = var_export($node->getPrefixOverrides(), true);
        $suffixOverrides = var_export($node->getSuffixOverrides(), true);

        $lines = [];
        $lines[] = $pad . "{$localParts} = [];";
        $lines[] = $pad . "{$localBind} = [];";
        $lines = array_merge(
            $lines,
            $this->renderSqlNodes($node->getChildren(), $localParts, $localBind, $indent, $locals, $context, $textMode)
        );
        $lines[] = $pad . "{$localSql} = \\Archetype\\Codegen\\Runtime\\SqlHelper::normalizeSql(implode('', {$localParts}));";
        $lines[] = $pad . "{$localSql} = \\Archetype\\Codegen\\Runtime\\SqlHelper::applyTrim({$localSql}, {$prefixExpr}, {$suffixExpr}, {$prefixOverrides}, {$suffixOverrides});";
        $lines[] = $pad . "if ({$localSql} !== '') {";
        $lines[] = $pad . "    {$partsVar}[] = {$localSql};";
        $lines[] = $pad . "    foreach ({$localBind} as \$k => \$v) {";
        $lines[] = $pad . "        {$bindVar}[\$k] = \$v;";
        $lines[] = $pad . "    }";
        $lines[] = $pad . "}";

        return $lines;
    }

    /**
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
        $collectionVar = '$' . $node->getCollection();
        $collectionTmp = '$__collection' . $idx;
        $itemVar = '$' . $node->getItem();
        $indexName = $node->getIndex();
        $indexVar = $indexName !== null ? '$' . $indexName : null;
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
        if ($indexVar !== null) {
            $lines[] = $pad . "foreach ({$collectionTmp} as {$indexVar} => {$itemVar}) {";
        } else {
            $lines[] = $pad . "foreach ({$collectionTmp} as {$itemVar}) {";
        }
        $lines[] = $pad . "    {$iterVar}++;";
        $lines[] = $pad . "    {$innerParts} = [];";
        $lines[] = $pad . "    {$innerBind} = [];";

        $childLocals = $locals;
        $localSuffix = "{$iterVar} . '_{$idx}'";
        $childLocals[$node->getItem()] = [
            'suffix' => $localSuffix,
            'var' => $itemVar,
            'kind' => 'item',
        ];
        if ($indexName !== null) {
            $childLocals[$indexName] = [
                'suffix' => $localSuffix,
                'var' => $indexVar,
                'kind' => 'index',
            ];
        }
        $lines = array_merge(
            $lines,
            $this->renderSqlNodes($node->getChildren(), $innerParts, $innerBind, $indent + 4, $childLocals, $context, $textMode)
        );
        $lines[] = $pad . "    {$innerSql} = \\Archetype\\Codegen\\Runtime\\SqlHelper::normalizeSql(implode('', {$innerParts}));";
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
                    $lines[] = $pad . "    throw new \\RuntimeException('Empty foreach SQL is missing');";
                } else {
                    $emptyVar = '$empty' . $idx;
                    $lines[] = $pad . "    {$emptyVar} = " . $this->context->renderSqlNowdoc($emptySql->getSql()) . ";";
                    $emptyReplacements = $this->bindPlanBuilder->buildReplacementMap(
                        $emptySql->getParams(),
                        $context->paramKeyMap
                    );
                    if ($emptyReplacements !== []) {
                        $replaceExpr = $this->context->renderArrayLiteral($emptyReplacements, $indent + 4);
                        $lines[] = $pad . "    {$emptyVar} = \\Archetype\\Codegen\\Runtime\\SqlHelper::replaceParamKeys({$emptyVar}, {$replaceExpr});";
                    }
                    if ($emptySql->getTextParams() !== [] && $textMode !== null) {
                        $textMap = $this->bindPlanBuilder->renderTextParamMap($emptySql->getTextParams(), $context);
                        $modeExpr = var_export($textMode, true);
                        $lines[] = $pad . "    {$emptyVar} = \\Archetype\\Codegen\\Runtime\\SqlHelper::replaceTextParams({$emptyVar}, {$textMap}, {$modeExpr});";
                    }
                    foreach ($emptySql->getParams() as $param) {
                        $key = $context->paramKeyMap[$param] ?? $param;
                        $valueExpr = $this->bindPlanBuilder->renderParamValueExpr($param, $context);
                        $lines[] = $pad . "    {$bindVar}['{$key}'] = {$valueExpr};";
                    }
                    $lines[] = $pad . "    {$partsVar}[] = {$emptyVar};";
                }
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
