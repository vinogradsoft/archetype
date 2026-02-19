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
    private bool $usesResultCache = false;

    public function __construct(
        private readonly GeneratorContext $context,
        private readonly TemplateRenderer $templates
    ) {
        $this->propertyAccess = new PropertyAccessRenderer($this->context);
        $this->bindPlanBuilder = new BindPlanBuilder($this->context, $this->propertyAccess);
        $this->sqlNodeRenderer = new SqlNodeRenderer($this->context, $this->bindPlanBuilder, $this->propertyAccess);
    }

    public function render(MapperIr $mapper, string $dataAccessClass): string
    {
        $namespace = $this->context->namespaceOf($dataAccessClass);
        $class = $this->context->classNameOf($dataAccessClass);
        $this->usesResultCache = $this->mapperUsesResultCache($mapper);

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
            $bodyWriter->addBlock($this->renderResultCacheSupport(), 0);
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
        $invalidateResultCache = $this->usesResultCache && $statement->getKind() !== StatementIr::KIND_SELECT;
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
        if ($textParams !== [] && $textMode !== null) {
            $textMap = $this->bindPlanBuilder->renderTextParamMap($textParams, $context);
            $modeExpr = var_export($textMode, true);
            $lines[] = "\$sql = \\Archetype\\Codegen\\Runtime\\SqlHelper::replaceTextParams(\$sql, {$textMap}, {$modeExpr});";
        }
        if ($selectPolicyLines !== []) {
            $lines = array_merge($lines, $selectPolicyLines);
        }
        $bindExpr = $this->renderBindArrayFromBindings($plan->bindings);
        $auditBindLines = $this->renderAuditBindLines($statement, $context, $plan->replacements);
        $tenantBindLines = $this->renderTenantBindLines($statement, $context, $plan->replacements);
        $needsBindVar = $auditBindLines !== [] || $tenantBindLines !== [] || $policyScopeParam !== null;
        if ($needsBindVar) {
            $lines[] = "\$bind = {$bindExpr};";
            $lines[] = "\$bind = \$bind ?? [];";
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
            if ($bindVar !== '$bind') {
                $lines[] = "\$bind = {$bindVar};";
                $lines[] = "\$bind = \$bind !== [] ? \$bind : null;";
            }
            $lines[] = "\$__cacheKey = \$this->resultCacheKey(\$sql, \$bind);";
            $lines[] = "\$__cached = \$this->resultCacheGet(\$__cacheKey);";
            $lines[] = "if (\$__cached !== null) {";
            $lines[] = "    return \$__cached;";
            $lines[] = "}";
            $lines[] = "\$__rows = \$client->select(\$sql, \$bind);";
            $lines[] = "return \$this->resultCachePut(\$__cacheKey, {$resultCacheTtl}, \$__rows);";
        } elseif ($invalidateResultCache) {
            $lines[] = "\$__result = " . $this->renderClientCallExpr($statement->getKind(), $bindVar, $isStreamSelect) . ';';
            $lines[] = "\$this->resultCacheClear();";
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
        if ($this->usesResultCache) {
            $lines[] = "\$this->resultCacheClear();";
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
        $invalidateResultCache = $this->usesResultCache && $statement->getKind() !== StatementIr::KIND_SELECT;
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
                $invalidateResultCache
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
        if ($textParams !== [] && $textMode !== null) {
            $textMap = $this->bindPlanBuilder->renderTextParamMap($textParams, $context);
            $modeExpr = var_export($textMode, true);
            $lines[] = "\$sql = \\Archetype\\Codegen\\Runtime\\SqlHelper::replaceTextParams(\$sql, {$textMap}, {$modeExpr});";
        }
        $bindExpr = $this->renderBindArrayFromBindings($plan->bindings);
        $lines[] = $this->context->renderClientCall(StatementIr::KIND_SELECT, $bindExpr);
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

    private function mapperUsesResultCache(MapperIr $mapper): bool
    {
        foreach ($mapper->getStatements() as $statement) {
            if ($statement->getKind() === StatementIr::KIND_SELECT && $statement->getResultCacheTtl() !== null) {
                return true;
            }
        }
        return false;
    }

    private function renderResultCacheSupport(): string
    {
        return <<<'PHP'
    /** @var array<string, array{expiresAt: int, value: array}> */
    private array $resultCache = [];

    private function resultCacheKey(string $sql, ?array $bind): string
    {
        return md5($sql . "\0" . serialize($bind));
    }

    private function resultCacheGet(string $key): ?array
    {
        $entry = $this->resultCache[$key] ?? null;
        if ($entry === null) {
            return null;
        }
        if ($entry['expiresAt'] < time()) {
            unset($this->resultCache[$key]);
            return null;
        }
        return $entry['value'];
    }

    private function resultCachePut(string $key, int $ttl, array $value): array
    {
        $this->resultCache[$key] = [
            'expiresAt' => time() + $ttl,
            'value' => $value,
        ];
        return $value;
    }

    private function resultCacheClear(): void
    {
        $this->resultCache = [];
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
