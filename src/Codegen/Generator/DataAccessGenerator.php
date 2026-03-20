<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator;

use Archetype\Codegen\Generator\Renderer\BindPlanBuilder;
use Archetype\Codegen\Generator\Renderer\PropertyAccessRenderer;
use Archetype\Codegen\Generator\Renderer\SqlNodeRenderer;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\StatementIr;

final class DataAccessGenerator
{
    private PropertyAccessRenderer $propertyAccess;
    private BindPlanBuilder $bindPlanBuilder;
    private SqlNodeRenderer $sqlNodeRenderer;
    private L2CollectionCachePlanner $collectionCachePlanner;
    private bool $usesResultCache = false;
    private bool $usesEntityCache = false;
    private bool $usesCollectionCache = false;

    public function __construct(
        private readonly GeneratorContext $context,
        private readonly TemplateRenderer $templates
    ) {
        $this->propertyAccess = new PropertyAccessRenderer($this->context);
        $this->bindPlanBuilder = new BindPlanBuilder($this->context, $this->propertyAccess);
        $this->sqlNodeRenderer = new SqlNodeRenderer($this->context, $this->bindPlanBuilder, $this->propertyAccess);
        $this->collectionCachePlanner = new L2CollectionCachePlanner($this->context);
    }

    public function render(MapperIr $mapper, string $dataAccessClass): string
    {
        $namespace = $this->context->namespaceOf($dataAccessClass);
        $class = $this->context->classNameOf($dataAccessClass);
        $this->usesResultCache = $this->mapperUsesResultCache($mapper);
        $this->usesEntityCache = $this->mapperUsesEntityCache($mapper);
        $this->usesCollectionCache = $this->mapperUsesCollectionCache($mapper);

        $this->propertyAccess->reset();
        $this->propertyAccess->setMapper($mapper);

        $methods = [];
        $methodNames = [];
        foreach ($mapper->getStatements() as $statement) {
            $methods[] = $this->renderDataAccessMethod($mapper, $statement);
            $methodNames[$statement->getId()] = true;

            $selectKey = $statement->getSelectKey();
            if ($selectKey !== null && $selectKey->getKeyFromParam() === null && $selectKey->getSql() !== '') {
                $selectKeyName = $this->context->selectKeyMethodName($statement->getId());
                if (isset($methodNames[$selectKeyName])) {
                    throw new \RuntimeException("Duplicate data access method: {$selectKeyName}");
                }
                $methods[] = $this->renderSelectKeyMethod($mapper, $statement, $selectKeyName);
                $methodNames[$selectKeyName] = true;
            }
        }

        $bodyWriter = new CodeWriter();
        $hasBody = false;
        if ($this->usesResultCache) {
            $bodyWriter->addBlock($this->renderResultCacheSupport($mapper), 0);
            $hasBody = true;
        }
        if ($this->usesEntityCache || $this->usesCollectionCache) {
            $bodyWriter->addBlock($this->renderL2CacheTransactionSupport(), $hasBody ? 2 : 0);
            $hasBody = true;
        }
        foreach ($methods as $method) {
            $bodyWriter->addBlock($method, $hasBody ? 2 : 0);
            $hasBody = true;
        }
        if ($this->propertyAccess->needsPropertyHelpers()) {
            $bodyWriter->addBlock($this->propertyAccess->renderPropertyHelpers($mapper), $hasBody ? 2 : 0);
            $hasBody = true;
        }
        $body = $bodyWriter->toString();

        return $this->templates->render('data_access.php.tpl', [
            'namespace' => $namespace,
            'class' => $class,
            'body' => $body,
        ]);
    }

    private function renderDataAccessMethod(MapperIr $mapper, StatementIr $statement): string
    {
        if ($statement->isBulk()) {
            return $this->renderBulkDataAccessMethod($mapper, $statement);
        }
        if ($statement->isDynamic()) {
            return $this->renderDynamicDataAccessMethod($mapper, $statement);
        }
        $resultCacheTtl = $statement->getResultCacheTtl();
        $invalidateResultCache = $this->usesResultCache
            && $statement->getKind() !== StatementIr::KIND_SELECT
            && $statement->isResultCacheEvictEnabled();
        $isStreamSelect = $statement->getKind() === StatementIr::KIND_SELECT && $statement->isStream();
        $returnType = $isStreamSelect ? 'iterable' : 'array';
        $methodName = $statement->getId();
        $params = $this->context->orderedParams($statement);
        $method = $this->context->getInterfaceMethod($mapper, $statement->getId());
        $signature = $method ? $this->context->renderReflectionSignature($method) : $this->context->renderParamSignature($params);
        $placeholders = $this->context->statementParamNames($statement);
        $context = $this->bindPlanBuilder->buildParamContext($mapper, $statement, $method);
        $plan = $this->bindPlanBuilder->buildBindPlan($mapper, $statement, $placeholders, $context);
        $textParams = $statement->getTextParams();
        $textMode = $statement->getTextSubstitution();

        $criteriaParam = $this->findCriteriaParamName($mapper, $statement, $method);
        $projectionParam = $this->findProjectionParamName($mapper, $statement, $method);
        $paginationParam = $this->findPaginationParamName($mapper, $statement, $method);
        $policyScopeParam = $this->findPolicyScopeParamName($statement, $method);
        $selectPolicyLines = $this->renderSelectPolicyLines($statement, $plan->replacements);
        $hasSelectPolicy = $selectPolicyLines !== [];
        $hasAuditPolicy = $statement->getAuditInsertColumns() !== []
            || $statement->getAuditUpdateAssignments() !== [];
        $hasTenantPolicy = $statement->getTenantColumn() !== null && $statement->getTenantParam() !== null;
        $sqlSource = $statement->getSql();
        if ($plan->replacements !== []) {
            $sqlSource = \Archetype\Codegen\Runtime\SqlHelper::replaceParamKeys($sqlSource, $plan->replacements);
        }
        $sqlSource = $this->applyAuditSql($statement, $sqlSource, $plan->replacements);
        $sqlSource = $this->applyTenantSql($statement, $sqlSource, $plan->replacements);
        $lockClause = $statement->getLockClause();
        if ($lockClause !== null && $criteriaParam === null && $paginationParam === null) {
            $sqlSource = \Archetype\Codegen\Runtime\SqlHelper::appendLock($sqlSource, $lockClause);
        }
        $sql = $this->context->renderSqlNowdoc($sqlSource);
        $client = var_export($statement->getClient(), true);
        if ($criteriaParam === null
            && $projectionParam === null
            && $paginationParam === null
            && !$hasSelectPolicy
            && !$hasAuditPolicy
            && !$hasTenantPolicy
            && $policyScopeParam === null
            && $plan->simple
            && $plan->replacements === []
            && $resultCacheTtl === null
            && !$invalidateResultCache
        ) {
            $bind = $this->renderBindArray($placeholders);
            $clientCall = $this->context->renderClientCall($statement->getKind(), $bind, $isStreamSelect);
            $featureGuards = $this->renderCapabilityGuardBlock($statement, 8);
            $textReplace = '';
            if ($textParams !== [] && $textMode !== null) {
                $textMap = $this->bindPlanBuilder->renderTextParamMap($textParams, $context);
                $modeExpr = var_export($textMode, true);
                $textReplace = "        \$sql = \\Archetype\\Codegen\\Runtime\\SqlHelper::replaceTextParams(\$sql, {$textMap}, {$modeExpr});\n";
                $extractLine = "        \$__textBind = \\Archetype\\Codegen\\Runtime\\SqlHelper::extractBindableQueryParams({$textMap});\n";
                if ($bind === 'null') {
                    $featureGuards .= $extractLine;
                    $clientCall = $this->context->renderClientCall($statement->getKind(), '$__textBind !== [] ? $__textBind : null', $isStreamSelect);
                } else {
                    $featureGuards .= "        \$__allBind = {$bind};\n"
                        . $extractLine
                        . "        if (\$__textBind !== []) { foreach (\$__textBind as \$__k => \$__v) { \$__allBind[\$__k] = \$__v; } }\n";
                    $clientCall = $this->context->renderClientCall($statement->getKind(), '$__allBind !== [] ? $__allBind : null', $isStreamSelect);
                }
            }
            return <<<PHP
    public function {$methodName}({$signature}): {$returnType}
    {
        \$client = \$this->clientRegistry->get({$client});
        \$sql = {$sql};
{$textReplace}
{$featureGuards}
        {$clientCall}
    }
PHP;
        }

        $lines = [];
        $lines[] = "\$client = \$this->clientRegistry->get({$client});";
        $lines = array_merge($lines, $this->renderCapabilityGuardLines($statement));
        $lines[] = "\$sql = {$sql};";
        $hasTextParams = $textParams !== [] && $textMode !== null;
        if ($hasTextParams) {
            $textMap = $this->bindPlanBuilder->renderTextParamMap($textParams, $context);
            $modeExpr = var_export($textMode, true);
            $lines[] = "\$sql = \\Archetype\\Codegen\\Runtime\\SqlHelper::replaceTextParams(\$sql, {$textMap}, {$modeExpr});";
            $lines[] = "\$__textBind = \\Archetype\\Codegen\\Runtime\\SqlHelper::extractBindableQueryParams({$textMap});";
        }
        if ($selectPolicyLines !== []) {
            $lines = array_merge($lines, $selectPolicyLines);
        }
        $bindExpr = $this->renderBindArrayFromBindings($plan->bindings);
        $auditBindLines = $this->renderAuditBindLines($statement, $context, $plan->replacements);
        $tenantBindLines = $this->renderTenantBindLines($statement, $context, $plan->replacements);
        $needsBindVar = $auditBindLines !== [] || $tenantBindLines !== [] || $policyScopeParam !== null || $hasTextParams;
        if ($needsBindVar) {
            $lines[] = "\$bind = {$bindExpr};";
            $lines[] = "\$bind = \$bind ?? [];";
        }
        if ($hasTextParams) {
            $lines[] = "if (\$__textBind !== []) { foreach (\$__textBind as \$__k => \$__v) { \$bind[\$__k] = \$__v; } }";
        }
        if ($auditBindLines !== []) {
            $lines = array_merge($lines, $auditBindLines);
        }
        if ($tenantBindLines !== []) {
            $lines = array_merge($lines, $tenantBindLines);
        }
        if ($policyScopeParam !== null) {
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
        $bindVar = $needsBindVar ? '$bind' : $bindExpr;
        if ($criteriaParam !== null) {
            $lines[] = "\$bind = {$bindExpr};";
            $lines[] = "\$bind = \$bind ?? [];";
            $lines[] = "\$criteriaResult = {$criteriaParam}->apply(\$sql, \$bind);";
            $lines[] = "\$sql = \$criteriaResult['sql'];";
            $lines[] = "\$bind = \$criteriaResult['bind'];";
            $bindVar = '$bind';
        }
        if ($paginationParam !== null) {
            if ($bindVar !== '$bind') {
                $lines[] = "\$bind = {$bindExpr};";
                $lines[] = "\$bind = \$bind ?? [];";
                $bindVar = '$bind';
            }
            $lines[] = "\$paginationResult = {$paginationParam}->apply(\$sql, {$bindVar});";
            $lines[] = "\$sql = \$paginationResult['sql'];";
            $lines[] = "\$bind = \$paginationResult['bind'];";
            $bindVar = '$bind';
        }
        if ($lockClause !== null) {
            $lockExpr = var_export($lockClause, true);
            $lines[] = "\$sql = \\Archetype\\Codegen\\Runtime\\SqlHelper::appendLock(\$sql, {$lockExpr});";
        }
        if ($bindVar === '$bind') {
            $lines[] = "\$bind = \$bind !== [] ? \$bind : null;";
        }
        if ($statement->getKind() === StatementIr::KIND_SELECT && $resultCacheTtl !== null) {
            $resultCacheRegionExpr = var_export($this->resultCacheRegion($mapper, $statement), true);
            $resultCacheModeExpr = var_export($statement->getResultCacheMode(), true);
            if ($bindVar !== '$bind') {
                $lines[] = "\$bind = {$bindVar};";
                $lines[] = "\$bind = \$bind !== [] ? \$bind : null;";
            }
            $lines[] = "\$__cacheKey = \$this->resultCacheKey({$resultCacheRegionExpr}, \$sql, \$bind);";
            $lines[] = "\$__cached = \$this->resultCacheGet({$resultCacheRegionExpr}, {$resultCacheModeExpr}, \$__cacheKey);";
            $lines[] = "if (\$__cached !== null) {";
            $lines[] = "    return \$__cached;";
            $lines[] = "}";
            $lines[] = "\$__rows = \$client->select(\$sql, \$bind);";
            $lines[] = "return \$this->resultCachePut({$resultCacheRegionExpr}, {$resultCacheModeExpr}, \$__cacheKey, {$resultCacheTtl}, \$__rows);";
        } elseif ($invalidateResultCache) {
            $lines[] = "\$__result = " . $this->renderClientCallExpr($statement->getKind(), $bindVar, $isStreamSelect) . ';';
            $lines[] = $this->renderResultCacheInvalidationCall($statement);
            $lines[] = "return \$__result;";
        } else {
            $lines[] = $this->context->renderClientCall($statement->getKind(), $bindVar, $isStreamSelect);
        }
        $bodyWriter = new CodeWriter(4, 8);
        $bodyWriter->addLines($lines);
        $body = $bodyWriter->toString();

        return <<<PHP
    public function {$methodName}({$signature}): {$returnType}
    {
{$body}
    }
PHP;
    }

    private function renderBulkDataAccessMethod(MapperIr $mapper, StatementIr $statement): string
    {
        $kind = $statement->getKind();
        if ($kind !== StatementIr::KIND_INSERT && $kind !== StatementIr::KIND_UPDATE && $kind !== StatementIr::KIND_DELETE) {
            throw new \RuntimeException("bulkParam is supported only for DML statements: {$statement->getId()}");
        }

        $methodName = $statement->getId();
        $bulkParam = $statement->getBulkParam();
        if ($bulkParam === null) {
            throw new \RuntimeException("Missing bulkParam for bulk statement: {$methodName}");
        }
        $params = $this->context->orderedParams($statement);
        $method = $this->context->getInterfaceMethod($mapper, $methodName);
        $signature = $method ? $this->context->renderReflectionSignature($method) : $this->context->renderParamSignature($params);
        $placeholders = $this->context->statementParamNames($statement);
        $context = $this->bindPlanBuilder->buildParamContext($mapper, $statement, $method);

        $methodParamNames = $params;
        if ($method !== null) {
            $methodParamNames = [];
            foreach ($method->getParameters() as $param) {
                $methodParamNames[] = $param->getName();
            }
        }
        $methodParamSet = array_fill_keys($methodParamNames, true);

        $paramKeyMap = $this->bindPlanBuilder->buildParamKeyMap($placeholders);
        $replacements = $this->bindPlanBuilder->buildReplacementMap($placeholders, $paramKeyMap);
        $bindings = [];
        foreach ($placeholders as $placeholder) {
            [$root, $property] = array_pad(explode('.', $placeholder, 2), 2, null);
            $key = $paramKeyMap[$placeholder] ?? $placeholder;

            if ($root === $bulkParam) {
                if ($property === null) {
                    throw new \RuntimeException("Invalid bulk placeholder '{$placeholder}' in {$methodName}");
                }
                $bindings[$key] = $this->renderBulkItemReadExpr($property);
                continue;
            }

            if (isset($methodParamSet[$root])) {
                $bindings[$key] = $this->bindPlanBuilder->renderParamValueExpr($placeholder, $context);
                continue;
            }

            if ($property !== null) {
                throw new \RuntimeException("Unsupported bulk placeholder '{$placeholder}' in {$methodName}");
            }
            $bindings[$key] = $this->renderBulkItemReadExpr($placeholder);
        }
        foreach ($statement->getAuditBindParams() as $auditParam) {
            $key = $replacements[$auditParam] ?? $auditParam;
            $bindings[$key] = $this->bindPlanBuilder->renderParamValueExpr($auditParam, $context);
        }
        $tenantParam = $statement->getTenantParam();
        if ($tenantParam !== null) {
            $key = $replacements[$tenantParam] ?? $tenantParam;
            $bindings[$key] = $this->bindPlanBuilder->renderParamValueExpr($tenantParam, $context);
        }

        $sqlSource = $statement->getSql();
        if ($replacements !== []) {
            $sqlSource = \Archetype\Codegen\Runtime\SqlHelper::replaceParamKeys($sqlSource, $replacements);
        }
        $sqlSource = $this->applyAuditSql($statement, $sqlSource, $replacements);
        $sqlSource = $this->applyTenantSql($statement, $sqlSource, $replacements);
        $sql = $this->context->renderSqlNowdoc($sqlSource);
        $client = var_export($statement->getClient(), true);
        $clientMethod = match ($kind) {
            StatementIr::KIND_INSERT => 'insert',
            StatementIr::KIND_UPDATE => 'update',
            StatementIr::KIND_DELETE => 'delete',
            default => throw new \RuntimeException("Unsupported statement kind for bulk: {$kind}"),
        };
        $bindExpr = $this->renderBindArrayFromBindings($bindings);

        $lines = [];
        $lines[] = "\$client = \$this->clientRegistry->get({$client});";
        $lines = array_merge($lines, $this->renderCapabilityGuardLines($statement));
        $lines[] = "\$sql = {$sql};";
        $lines[] = "\$__totalRowCount = 0;";
        if ($kind === StatementIr::KIND_INSERT) {
            $lines[] = "\$__lastInsertId = null;";
        }
        $lines[] = "foreach (\${$bulkParam} as \$__bulkItem) {";
        if ($bindExpr !== 'null') {
            $lines[] = "    \$__bind = {$bindExpr};";
            $lines[] = "    \$__result = \$client->{$clientMethod}(\$sql, \$__bind);";
        } else {
            $lines[] = "    \$__result = \$client->{$clientMethod}(\$sql);";
        }
        $lines[] = "    \$__totalRowCount += (int)(\$__result['rowCount'] ?? 0);";
        if ($kind === StatementIr::KIND_INSERT) {
            $lines[] = "    if (array_key_exists('lastInsertId', \$__result) && \$__result['lastInsertId'] !== null) {";
            $lines[] = "        \$__lastInsertId = (string)\$__result['lastInsertId'];";
            $lines[] = "    }";
        }
        $lines[] = "}";
        if ($this->usesResultCache && $statement->isResultCacheEvictEnabled()) {
            $lines[] = $this->renderResultCacheInvalidationCall($statement);
        }
        if ($kind === StatementIr::KIND_INSERT) {
            $lines[] = "return ['lastInsertId' => \$__lastInsertId, 'rowCount' => \$__totalRowCount, 'rows' => []];";
        } else {
            $lines[] = "return ['rowCount' => \$__totalRowCount];";
        }
        $bodyWriter = new CodeWriter(4, 8);
        $bodyWriter->addLines($lines);
        $body = $bodyWriter->toString();

        return <<<PHP
    public function {$methodName}({$signature}): array
    {
{$body}
    }
PHP;
    }

    private function renderDynamicDataAccessMethod(MapperIr $mapper, StatementIr $statement): string
    {
        $isStreamSelect = $statement->getKind() === StatementIr::KIND_SELECT && $statement->isStream();
        $returnType = $isStreamSelect ? 'iterable' : 'array';
        $methodName = $statement->getId();
        $params = $this->context->orderedParams($statement);
        $method = $this->context->getInterfaceMethod($mapper, $statement->getId());
        $signature = $method ? $this->context->renderReflectionSignature($method) : $this->context->renderParamSignature($params);
        $context = $this->bindPlanBuilder->buildParamContext($mapper, $statement, $method);
        $context = $context->withParamKeyMap($this->bindPlanBuilder->buildParamKeyMap(
            $statement->getParamNames(),
            array_keys($context->bindNameSet)
        ));

        $client = var_export($statement->getClient(), true);

        $criteriaParam = $this->findCriteriaParamName($mapper, $statement, $method);
        $projectionParam = $this->findProjectionParamName($mapper, $statement, $method);
        $paginationParam = $this->findPaginationParamName($mapper, $statement, $method);
        $policyScopeParam = $this->findPolicyScopeParamName($statement, $method);
        $invalidateResultCache = $this->usesResultCache
            && $statement->getKind() !== StatementIr::KIND_SELECT
            && $statement->isResultCacheEvictEnabled();
        $this->sqlNodeRenderer->reset();
        $lines = [];
        $lines[] = "\$client = \$this->clientRegistry->get({$client});";
        $lines = array_merge($lines, $this->renderCapabilityGuardLines($statement));
        $lines = array_merge(
            $lines,
            $this->sqlNodeRenderer->renderDynamicSqlLines(
                $statement,
                $context,
                $criteriaParam,
                $projectionParam,
                $paginationParam,
                $policyScopeParam,
                $invalidateResultCache,
                $statement->getResultCacheEvictRegions()
            )
        );
        $bodyWriter = new CodeWriter(4, 8);
        $bodyWriter->addLines($lines);
        $body = $bodyWriter->toString();

        return <<<PHP
    public function {$methodName}({$signature}): {$returnType}
    {
{$body}
    }
PHP;
    }

    private function renderSelectKeyMethod(
        MapperIr $mapper,
        StatementIr $statement,
        string $methodName
    ): string {
        $selectKey = $statement->getSelectKey();
        if ($selectKey === null) {
            throw new \RuntimeException("Missing selectKey for method {$statement->getId()}");
        }
        $params = $this->context->orderedParams($statement);
        $method = $this->context->getInterfaceMethod($mapper, $statement->getId());
        $signature = $method ? $this->context->renderReflectionSignature($method) : $this->context->renderParamSignature($params);
        $placeholders = $selectKey->getParams();
        $context = $this->bindPlanBuilder->buildParamContext($mapper, $statement, $method);
        $plan = $this->bindPlanBuilder->buildBindPlan($mapper, $statement, $placeholders, $context);
        $textParams = $selectKey->getTextParams();
        $textMode = $statement->getTextSubstitution();

        $sqlSource = $selectKey->getSql();
        if ($plan->replacements !== []) {
            $sqlSource = \Archetype\Codegen\Runtime\SqlHelper::replaceParamKeys($sqlSource, $plan->replacements);
        }
        $sql = $this->context->renderSqlNowdoc($sqlSource);
        $client = var_export($statement->getClient(), true);
        if ($plan->simple && $plan->replacements === []) {
            $bind = $this->renderBindArray($placeholders);
            $clientCall = $this->context->renderClientCall(StatementIr::KIND_SELECT, $bind);
            $textReplace = '';
            if ($textParams !== [] && $textMode !== null) {
                $textMap = $this->bindPlanBuilder->renderTextParamMap($textParams, $context);
                $modeExpr = var_export($textMode, true);
                $textReplace = "        \$sql = \\Archetype\\Codegen\\Runtime\\SqlHelper::replaceTextParams(\$sql, {$textMap}, {$modeExpr});\n";
                $extractLine = "        \$__textBind = \\Archetype\\Codegen\\Runtime\\SqlHelper::extractBindableQueryParams({$textMap});\n";
                if ($bind === 'null') {
                    $textReplace .= $extractLine;
                    $clientCall = $this->context->renderClientCall(StatementIr::KIND_SELECT, '$__textBind !== [] ? $__textBind : null');
                } else {
                    $textReplace .= "        \$__allBind = {$bind};\n"
                        . $extractLine
                        . "        if (\$__textBind !== []) { foreach (\$__textBind as \$__k => \$__v) { \$__allBind[\$__k] = \$__v; } }\n";
                    $clientCall = $this->context->renderClientCall(StatementIr::KIND_SELECT, '$__allBind !== [] ? $__allBind : null');
                }
            }
            return <<<PHP
    public function {$methodName}({$signature}): array
    {
        \$client = \$this->clientRegistry->get({$client});
        \$sql = {$sql};
{$textReplace}
        {$clientCall}
    }
PHP;
        }

        $lines = [];
        $lines[] = "\$client = \$this->clientRegistry->get({$client});";
        $lines[] = "\$sql = {$sql};";
        $hasTextParams = $textParams !== [] && $textMode !== null;
        if ($hasTextParams) {
            $textMap = $this->bindPlanBuilder->renderTextParamMap($textParams, $context);
            $modeExpr = var_export($textMode, true);
            $lines[] = "\$sql = \\Archetype\\Codegen\\Runtime\\SqlHelper::replaceTextParams(\$sql, {$textMap}, {$modeExpr});";
            $lines[] = "\$__textBind = \\Archetype\\Codegen\\Runtime\\SqlHelper::extractBindableQueryParams({$textMap});";
        }
        $bindExpr = $this->renderBindArrayFromBindings($plan->bindings);
        if ($hasTextParams) {
            $lines[] = "\$bind = {$bindExpr};";
            $lines[] = "\$bind = \$bind ?? [];";
            $lines[] = "if (\$__textBind !== []) { foreach (\$__textBind as \$__k => \$__v) { \$bind[\$__k] = \$__v; } }";
            $lines[] = $this->context->renderClientCall(StatementIr::KIND_SELECT, '$bind !== [] ? $bind : null');
        } else {
            $lines[] = $this->context->renderClientCall(StatementIr::KIND_SELECT, $bindExpr);
        }
        $bodyWriter = new CodeWriter(4, 8);
        $bodyWriter->addLines($lines);
        $body = $bodyWriter->toString();

        return <<<PHP
    public function {$methodName}({$signature}): array
    {
{$body}
    }
PHP;
    }

    /**
     * @return string[]
     */
    private function renderCapabilityGuardLines(StatementIr $statement): array
    {
        $contextExpr = var_export($statement->getKind() . ' ' . $statement->getId(), true);
        $lines = [];

        if ($statement->isStream()) {
            $lines[] = "\\Archetype\\Codegen\\Runtime\\SqlHelper::assertClientFeature(\$client, \\Archetype\\Database\\ProviderCapabilities::FEATURE_STREAM, {$contextExpr});";
        }
        if ($statement->getLockClause() !== null) {
            $lines[] = "\\Archetype\\Codegen\\Runtime\\SqlHelper::assertClientFeature(\$client, \\Archetype\\Database\\ProviderCapabilities::FEATURE_LOCKS, {$contextExpr});";
        }
        if ($statement->isBulk()) {
            $lines[] = "\\Archetype\\Codegen\\Runtime\\SqlHelper::assertClientFeature(\$client, \\Archetype\\Database\\ProviderCapabilities::FEATURE_BULK, {$contextExpr});";
        }
        if ($statement->getUpsertDialect() !== null) {
            $lines[] = "\\Archetype\\Codegen\\Runtime\\SqlHelper::assertClientFeature(\$client, \\Archetype\\Database\\ProviderCapabilities::FEATURE_UPSERT, {$contextExpr});";
        }
        if ($statement->getKind() === StatementIr::KIND_INSERT && $statement->getReturning() !== null) {
            $lines[] = "\\Archetype\\Codegen\\Runtime\\SqlHelper::assertClientFeature(\$client, \\Archetype\\Database\\ProviderCapabilities::FEATURE_RETURNING, {$contextExpr});";
        }

        return $lines;
    }

    private function renderCapabilityGuardBlock(StatementIr $statement, int $indent): string
    {
        $lines = $this->renderCapabilityGuardLines($statement);
        if ($lines === []) {
            return '';
        }
        $pad = str_repeat(' ', $indent);
        return implode("\n", array_map(static fn(string $line): string => $pad . $line, $lines)) . "\n";
    }

    private function findCriteriaParamName(
        MapperIr $mapper,
        StatementIr $statement,
        ?\ReflectionMethod $method
    ): ?string {
        $criteriaId = $statement->getCriteriaId();
        if ($criteriaId === null) {
            return null;
        }
        $criteriaClass = $mapper->getNamespace() . '\\' . $criteriaId;
        if ($method === null) {
            throw new \RuntimeException("Criteria requires interface method for {$statement->getId()}");
        }
        foreach ($method->getParameters() as $param) {
            $type = $param->getType();
            if (!$type instanceof \ReflectionNamedType) {
                continue;
            }
            if (ltrim($type->getName(), '\\') === ltrim($criteriaClass, '\\')) {
                return '$' . $param->getName();
            }
        }
        throw new \RuntimeException("Criteria param not found for {$statement->getId()}");
    }

    private function findProjectionParamName(
        MapperIr $mapper,
        StatementIr $statement,
        ?\ReflectionMethod $method
    ): ?string {
        $projectionId = $statement->getProjectionId();
        if ($projectionId === null) {
            return null;
        }
        $projectionClass = $mapper->getNamespace() . '\\' . $projectionId;
        if ($method === null) {
            throw new \RuntimeException("Projection requires interface method for {$statement->getId()}");
        }
        foreach ($method->getParameters() as $param) {
            $type = $param->getType();
            if (!$type instanceof \ReflectionNamedType) {
                continue;
            }
            if (ltrim($type->getName(), '\\') === ltrim($projectionClass, '\\')) {
                return '$' . $param->getName();
            }
        }
        throw new \RuntimeException("Projection param not found for {$statement->getId()}");
    }

    private function findPaginationParamName(
        MapperIr $mapper,
        StatementIr $statement,
        ?\ReflectionMethod $method
    ): ?string {
        $paginationId = $statement->getPaginationId();
        if ($paginationId === null) {
            return null;
        }
        $paginationClass = $mapper->getNamespace() . '\\' . $paginationId;
        if ($method === null) {
            throw new \RuntimeException("Pagination requires interface method for {$statement->getId()}");
        }
        foreach ($method->getParameters() as $param) {
            $type = $param->getType();
            if (!$type instanceof \ReflectionNamedType) {
                continue;
            }
            if (ltrim($type->getName(), '\\') === ltrim($paginationClass, '\\')) {
                return '$' . $param->getName();
            }
        }
        throw new \RuntimeException("Pagination param not found for {$statement->getId()}");
    }

    private function findPolicyScopeParamName(
        StatementIr $statement,
        ?\ReflectionMethod $method
    ): ?string {
        $paramName = $statement->getPolicyScopeParam();
        if ($paramName === null) {
            return null;
        }
        if ($method === null) {
            return '$' . $paramName;
        }
        foreach ($method->getParameters() as $param) {
            if ($param->getName() === $paramName) {
                return '$' . $paramName;
            }
        }
        throw new \RuntimeException("policyScopeParam '{$paramName}' not found for {$statement->getId()}");
    }

    /**
     * @return string[]
     */
    private function renderSelectPolicyLines(StatementIr $statement, array $replacements = []): array
    {
        if ($statement->getKind() !== StatementIr::KIND_SELECT) {
            return [];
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
     * @param array<string, string> $replacements
     */
    private function applyAuditSql(StatementIr $statement, string $sql, array $replacements): string
    {
        foreach ($statement->getAuditInsertColumns() as $idx => $column) {
            $value = $statement->getAuditInsertValues()[$idx] ?? null;
            if ($value === null) {
                continue;
            }
            if ($replacements !== []) {
                $value = \Archetype\Codegen\Runtime\SqlHelper::replaceParamKeys($value, $replacements);
            }
            $sql = \Archetype\Codegen\Runtime\SqlHelper::appendInsertColumnValue($sql, $column, $value);
        }
        foreach ($statement->getAuditUpdateAssignments() as $assignment) {
            if ($replacements !== []) {
                $assignment = \Archetype\Codegen\Runtime\SqlHelper::replaceParamKeys($assignment, $replacements);
            }
            $sql = \Archetype\Codegen\Runtime\SqlHelper::appendSetAssignment($sql, $assignment);
        }
        return $sql;
    }

    /**
     * @param array<string, string> $replacements
     */
    private function applyTenantSql(StatementIr $statement, string $sql, array $replacements): string
    {
        $tenantColumn = $statement->getTenantColumn();
        $tenantParam = $statement->getTenantParam();
        if ($tenantColumn === null || $tenantParam === null) {
            return $sql;
        }
        $key = $replacements[$tenantParam] ?? $tenantParam;
        if ($statement->getKind() === StatementIr::KIND_INSERT) {
            return \Archetype\Codegen\Runtime\SqlHelper::appendInsertColumnValue(
                $sql,
                $tenantColumn,
                ':' . $key
            );
        }
        return \Archetype\Codegen\Runtime\SqlHelper::appendWhereClause(
            $sql,
            $tenantColumn . ' = :' . $key
        );
    }

    /**
     * @param array<string, string> $replacements
     * @return string[]
     */
    private function renderAuditBindLines(StatementIr $statement, ParamContext $context, array $replacements = []): array
    {
        $params = $statement->getAuditBindParams();
        if ($params === []) {
            return [];
        }
        $lines = [];
        foreach ($params as $param) {
            $key = $replacements[$param] ?? $param;
            $valueExpr = $this->bindPlanBuilder->renderParamValueExpr($param, $context);
            $lines[] = "\$bind['{$key}'] = {$valueExpr};";
        }
        return $lines;
    }

    /**
     * @param array<string, string> $replacements
     * @return string[]
     */
    private function renderTenantBindLines(StatementIr $statement, ParamContext $context, array $replacements = []): array
    {
        $tenantParam = $statement->getTenantParam();
        if ($tenantParam === null) {
            return [];
        }
        $key = $replacements[$tenantParam] ?? $tenantParam;
        $valueExpr = $this->bindPlanBuilder->renderParamValueExpr($tenantParam, $context);
        return ["\$bind['{$key}'] = {$valueExpr};"];
    }

    private function renderBindArray(array $params): string
    {
        if ($params === []) {
            return 'null';
        }
        $items = [];
        foreach ($params as $name) {
            $items[] = "'" . $name . "' => $" . $name;
        }
        return '[' . implode(', ', $items) . ']';
    }

    /**
     * @param array<string, string> $bindings
     */
    private function renderBindArrayFromBindings(array $bindings): string
    {
        if ($bindings === []) {
            return 'null';
        }
        $items = [];
        foreach ($bindings as $key => $expr) {
            $items[] = var_export($key, true) . ' => ' . $expr;
        }
        return '[' . implode(', ', $items) . ']';
    }

    private function renderBulkItemReadExpr(string $field): string
    {
        return '\\Archetype\\Codegen\\Runtime\\MapperHelper::readKey($__bulkItem, '
            . var_export($field, true)
            . ')';
    }

    private function renderResultCacheInvalidationCall(StatementIr $statement): string
    {
        $regions = $statement->getResultCacheEvictRegions();
        if ($regions === []) {
            return '$this->resultCacheInvalidateQueryRegions($client->getTransactionManager());';
        }

        $regionsExpr = $this->renderStringListExpr($regions);
        return "\$this->resultCacheInvalidateQueryRegions(\$client->getTransactionManager(), {$regionsExpr});";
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

    private function mapperUsesResultCache(MapperIr $mapper): bool
    {
        foreach ($mapper->getStatements() as $statement) {
            if ($statement->getKind() === StatementIr::KIND_SELECT && $statement->getResultCacheTtl() !== null) {
                return true;
            }
        }
        return false;
    }

    private function mapperUsesEntityCache(MapperIr $mapper): bool
    {
        foreach ($mapper->getResultMaps() as $resultMap) {
            if (!$resultMap->hasCache()) {
                continue;
            }
            if ($this->context->resultMapIdColumns($resultMap) === []) {
                continue;
            }
            return true;
        }
        return false;
    }

    private function mapperUsesCollectionCache(MapperIr $mapper): bool
    {
        return $this->collectionCachePlanner->usesCollectionCache($mapper);
    }

    private function resultCacheRegion(MapperIr $mapper, StatementIr $statement): string
    {
        return $statement->getResultCacheRegion() ?? $mapper->getNamespace();
    }

    /**
     * @return string[]
     */
    private function resultCacheRegions(MapperIr $mapper): array
    {
        $regions = [];
        foreach ($mapper->getStatements() as $statement) {
            if ($statement->getKind() !== StatementIr::KIND_SELECT || $statement->getResultCacheTtl() === null) {
                continue;
            }
            $regions[$this->resultCacheRegion($mapper, $statement)] = true;
        }
        $list = array_keys($regions);
        sort($list, SORT_STRING);
        return $list;
    }

    private function renderResultCacheSupport(MapperIr $mapper): string
    {
        $regionLiterals = [];
        foreach ($this->resultCacheRegions($mapper) as $region) {
            $regionLiterals[] = var_export($region, true);
        }
        $regions = '[' . implode(', ', $regionLiterals) . ']';

        return <<<PHP
    /** @var list<string> */
    private const array RESULT_CACHE_REGIONS = {$regions};

    /** @var array<string, array{expiresAt: int, regionTs: int, value: array}> */
    private array \$resultCache = [];
    /** @var array<string, int> */
    private array \$resultCacheRegionTimestamps = [];
    /** @var array<int, array{all: bool, regions: array<string, bool>}> */
    private array \$resultCachePendingTxInvalidation = [];

    /**
     * @return list<string>
     */
    public function l2QueryCacheRegions(): array
    {
        return self::RESULT_CACHE_REGIONS;
    }

    /**
     * @param list<string>|null \$regions
     */
    public function l2EvictQueryRegions(?array \$regions = null): void
    {
        \$this->resultCacheInvalidateQueryRegions(null, \$regions);
    }

    private function resultCacheKey(string \$region, string \$sql, ?array \$bind): string
    {
        return md5(\$region . "\0" . \$sql . "\0" . serialize(\$bind));
    }

    private function resultCacheModeReadAllowed(string \$mode): bool
    {
        return \$mode === 'normal' || \$mode === 'get';
    }

    private function resultCacheModeWriteAllowed(string \$mode): bool
    {
        return \$mode === 'normal' || \$mode === 'put' || \$mode === 'refresh';
    }

    private function resultCacheGet(string \$region, string \$mode, string \$key): ?array
    {
        if (!\$this->resultCacheModeReadAllowed(\$mode)) {
            return null;
        }

        if (\$this->l2CacheFactory !== null) {
            try {
                \$entry = \$this->l2CacheFactory->getQueryRegion(\$region)->get(\$key);
            } catch (\\Throwable) {
                \$this->l2CacheLogger?->miss(\$region, \$key);
                return null;
            }
        } else {
            \$entry = \$this->resultCache[\$key] ?? null;
        }
        if (!is_array(\$entry)) {
            \$this->l2CacheLogger?->miss(\$region, \$key);
            return null;
        }

        \$expiresAt = (int)(\$entry['expiresAt'] ?? 0);
        if (\$expiresAt !== 0 && \$expiresAt < time()) {
            \$this->resultCacheEvictKey(\$region, \$key);
            \$this->l2CacheLogger?->miss(\$region, \$key);
            \$this->l2CacheLogger?->evict(\$region, \$key);
            return null;
        }

        \$entryRegionTs = (int)(\$entry['regionTs'] ?? 0);
        \$currentRegionTs = \$this->resultCacheRegionTimestamp(\$region);
        if (\$currentRegionTs === null) {
            \$this->l2CacheLogger?->miss(\$region, \$key);
            return null;
        }
        if (\$entryRegionTs < \$currentRegionTs) {
            \$this->resultCacheEvictKey(\$region, \$key);
            \$this->l2CacheLogger?->miss(\$region, \$key);
            \$this->l2CacheLogger?->evict(\$region, \$key);
            return null;
        }

        \$value = \$entry['value'] ?? null;
        if (!is_array(\$value)) {
            \$this->l2CacheLogger?->miss(\$region, \$key);
            return null;
        }

        \$this->l2CacheLogger?->hit(\$region, \$key);
        return \$value;
    }

    private function resultCacheResolveTtl(string \$region, int \$ttl): int
    {
        if (\$this->l2CacheFactory === null) {
            return \$ttl;
        }

        try {
            \$configured = \$this->l2CacheFactory->getRegionsConfiguration()->getLifetime(\$region);
        } catch (\\Throwable) {
            return \$ttl;
        }
        if (\$configured > 0) {
            return \$configured;
        }

        return \$ttl;
    }

    private function resultCachePut(string \$region, string \$mode, string \$key, int \$ttl, array \$value): array
    {
        if (!\$this->resultCacheModeWriteAllowed(\$mode)) {
            return \$value;
        }

        \$effectiveTtl = \$this->resultCacheResolveTtl(\$region, \$ttl);
        \$regionTs = \$this->resultCacheRegionTimestamp(\$region);
        if (\$regionTs === null) {
            return \$value;
        }
        \$entry = [
            'expiresAt' => \$effectiveTtl > 0 ? time() + \$effectiveTtl : 0,
            'regionTs' => \$regionTs,
            'value' => \$value,
        ];
        if (\$this->l2CacheFactory !== null) {
            try {
                \$this->l2CacheFactory->getQueryRegion(\$region)->put(\$key, \$entry, \$effectiveTtl);
            } catch (\\Throwable) {
                return \$value;
            }
        } else {
            \$this->resultCache[\$key] = \$entry;
        }
        \$this->l2CacheLogger?->put(\$region, \$key);
        return \$value;
    }

    private function resultCacheEvictKey(string \$region, string \$key): void
    {
        if (\$this->l2CacheFactory !== null) {
            try {
                \$this->l2CacheFactory->getQueryRegion(\$region)->evict(\$key);
            } catch (\\Throwable) {
                // Cache backend failure must not break read path.
            }
            return;
        }

        unset(\$this->resultCache[\$key]);
    }

    private function resultCacheRegionTimestamp(string \$region): ?int
    {
        if (\$this->l2CacheFactory !== null) {
            try {
                \$ts = \$this->l2CacheFactory->getTimestampRegion()->getTimestamp(\$region);
            } catch (\\Throwable) {
                return null;
            }
            return \$ts ?? 0;
        }
        return \$this->resultCacheRegionTimestamps[\$region] ?? 0;
    }

    private function resultCacheTouchRegion(string \$region): void
    {
        if (\$this->l2CacheFactory !== null) {
            try {
                \$this->l2CacheFactory->getTimestampRegion()->update(\$region);
            } catch (\\Throwable) {
                try {
                    \$this->l2CacheFactory->getQueryRegion(\$region)->evictAll();
                } catch (\\Throwable) {
                    // Cache backend failure must not break write path.
                }
                \$this->l2CacheLogger?->evictRegion(\$region);
                return;
            }
        } else {
            \$this->resultCacheRegionTimestamps[\$region] = time();
        }
        \$this->l2CacheLogger?->evictRegion(\$region);
    }

    /**
     * @param list<string>|null \$regions
     * @return list<string>
     */
    private function resultCacheNormalizeRegions(?array \$regions): array
    {
        if (\$regions === null || \$regions === []) {
            return self::RESULT_CACHE_REGIONS;
        }

        \$allowed = array_fill_keys(self::RESULT_CACHE_REGIONS, true);
        \$normalized = [];
        foreach (\$regions as \$region) {
            if (!is_string(\$region)) {
                continue;
            }
            \$name = trim(\$region);
            if (\$name === '' || !isset(\$allowed[\$name])) {
                continue;
            }
            \$normalized[\$name] = true;
        }

        return array_keys(\$normalized);
    }

    /**
     * @param list<string>|null \$regions
     */
    private function resultCacheInvalidateNow(?array \$regions = null): void
    {
        foreach (\$this->resultCacheNormalizeRegions(\$regions) as \$region) {
            \$this->resultCacheTouchRegion(\$region);
        }
        if (\$this->l2CacheFactory === null) {
            \$this->resultCache = [];
        }
    }

    /**
     * @param list<string>|null \$regions
     */
    private function resultCacheInvalidateQueryRegions(
        ?\Archetype\Database\TransactionExecutor \$transaction = null,
        ?array \$regions = null
    ): void
    {
        \$targetRegions = \$this->resultCacheNormalizeRegions(\$regions);
        if (\$targetRegions === []) {
            return;
        }

        if (\$transaction instanceof \Archetype\Database\TransactionHookExecutor && \$transaction->getLevel() > 0) {
            \$txId = spl_object_id(\$transaction);
            if (!isset(\$this->resultCachePendingTxInvalidation[\$txId])) {
                \$this->resultCachePendingTxInvalidation[\$txId] = ['all' => false, 'regions' => []];
                \$transaction->addAfterCommitCallback(function () use (\$txId): void {
                    \$pending = \$this->resultCachePendingTxInvalidation[\$txId] ?? null;
                    unset(\$this->resultCachePendingTxInvalidation[\$txId]);
                    if (!is_array(\$pending)) {
                        return;
                    }
                    if ((\$pending['all'] ?? false) === true) {
                        \$this->resultCacheInvalidateNow();
                        return;
                    }
                    /** @var array<string, bool> \$pendingRegions */
                    \$pendingRegions = (array)(\$pending['regions'] ?? []);
                    if (\$pendingRegions === []) {
                        return;
                    }
                    \$this->resultCacheInvalidateNow(array_keys(\$pendingRegions));
                });
                \$transaction->addAfterRollbackCallback(function () use (\$txId): void {
                    unset(\$this->resultCachePendingTxInvalidation[\$txId]);
                });
            }

            if (count(\$targetRegions) === count(self::RESULT_CACHE_REGIONS)) {
                \$this->resultCachePendingTxInvalidation[\$txId]['all'] = true;
                \$this->resultCachePendingTxInvalidation[\$txId]['regions'] = [];
                return;
            }

            if ((\$this->resultCachePendingTxInvalidation[\$txId]['all'] ?? false) === true) {
                return;
            }

            foreach (\$targetRegions as \$region) {
                \$this->resultCachePendingTxInvalidation[\$txId]['regions'][\$region] = true;
            }
            return;
        }

        \$this->resultCacheInvalidateNow(\$targetRegions);
    }

    private function resultCacheClear(): void
    {
        \$this->resultCacheInvalidateQueryRegions();
    }
PHP;
    }

    private function renderL2CacheTransactionSupport(): string
    {
        return <<<PHP
    public function l2CacheTransactionExecutor(string \$client): \\Archetype\\Database\\TransactionExecutor
    {
        return \$this->clientRegistry->get(\$client)->getTransactionManager();
    }
PHP;
    }

    private function renderClientCallExpr(string $kind, string $bindVar, bool $stream = false): string
    {
        $method = match ($kind) {
            StatementIr::KIND_SELECT => $stream ? 'selectStream' : 'select',
            StatementIr::KIND_INSERT => 'insert',
            StatementIr::KIND_UPDATE => 'update',
            StatementIr::KIND_DELETE => 'delete',
            default => throw new \RuntimeException("Unsupported statement kind: {$kind}"),
        };
        if ($bindVar === 'null') {
            return "\$client->{$method}(\$sql)";
        }
        return "\$client->{$method}(\$sql, {$bindVar})";
    }

}
