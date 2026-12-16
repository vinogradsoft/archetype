<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator;

use Archetype\Codegen\Generator\Planner\RelationPlanner;
use Archetype\Codegen\Generator\Renderer\BindPlanBuilder;
use Archetype\Codegen\Generator\Renderer\PropertyAccessRenderer;
use Archetype\Codegen\Generator\Renderer\SqlNodeRenderer;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\SelectKeyIr;
use Archetype\Codegen\Ir\StatementIr;

final class DataAccessGenerator
{
    private PropertyAccessRenderer $propertyAccess;
    private BindPlanBuilder $bindPlanBuilder;
    private SqlNodeRenderer $sqlNodeRenderer;
    private bool $usesResultCache = false;

    public function __construct(
        private readonly GeneratorContext $context,
        private readonly TemplateRenderer $templates,
        private readonly RelationPlanner $relations,
    ) {
        $this->propertyAccess = new PropertyAccessRenderer($this->context);
        $this->bindPlanBuilder = new BindPlanBuilder($this->propertyAccess);
        $this->sqlNodeRenderer = new SqlNodeRenderer($this->context, $this->bindPlanBuilder, $this->propertyAccess);
    }

    public function render(MapperIr $mapper, string $dataAccessClass): string
    {
        $namespace = $this->context->namespaceOf($dataAccessClass);
        $class = $this->context->classNameOf($dataAccessClass);
        $this->usesResultCache = $mapper->queryCacheRegions() !== [];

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
        if ($mapper->needsTransactionAccess()) {
            $bodyWriter->addBlock($this->renderTransactionAccess(), $hasBody ? 2 : 0);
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

    private function renderClientCall(StatementIr|SelectKeyIr $statement, string $bind): string
    {
        $kind = $statement instanceof SelectKeyIr ? StatementIr::KIND_SELECT : $statement->getKind();
        $arguments = $bind === 'null' ? '$sql' : "\$sql, {$bind}";
        if ($statement instanceof StatementIr && $statement->isStream()) {
            if ($kind !== StatementIr::KIND_SELECT) {
                throw new \RuntimeException('Streaming is supported only for select statements');
            }
            if ($statement->getResultMapId() === null) {
                $arguments .= ', firstColumn: true';
            }
            return "\$client->selectStream({$arguments})";
        }

        if ($statement instanceof StatementIr && $this->relations->forStatement($statement)?->usesCursor()) {
            return "\$client instanceof \\Archetype\\Database\\ProviderCapabilitiesProvider"
                . " && !\$client->providerCapabilities()->supports(\\Archetype\\Database\\ProviderCapabilities::FEATURE_STREAM)\n"
                . "            ? \$client->select({$arguments})\n"
                . "            : \$client->selectStream({$arguments})";
        }

        return match ($kind) {
            StatementIr::KIND_SELECT, StatementIr::KIND_INSERT, StatementIr::KIND_UPDATE, StatementIr::KIND_DELETE =>
                "\$client->{$kind}({$arguments})",
            default => throw new \RuntimeException("Unsupported statement kind: {$kind}"),
        };
    }

    private function renderDataAccessMethod(MapperIr $mapper, StatementIr $statement): string
    {
        if ($statement->isBulk()) {
            return $this->renderBulkDataAccessMethod($mapper, $statement);
        }
        $returnType = $statement->isStream() || $this->relations->forStatement($statement)?->usesCursor()
            ? 'iterable' : 'array';
        $methodName = $statement->getId();
        $params = $statement->getParamOrder();
        $method = $this->context->getInterfaceMethod($mapper, $statement->getId());
        $signature = $method ? $this->context->renderReflectionSignature($method) : $this->context->renderParamSignature($params);
        $context = $this->bindPlanBuilder->buildParamContext($mapper, $statement, $method);
        $client = var_export($statement->getClient(), true);
        $lines = [...$context->captureParameters(), "\$client = \$this->clientRegistry->get({$client});"];
        array_push($lines, ...$this->renderCapabilityGuardLines($statement));
        if ($statement->getLockMode() !== null) {
            // Binding a property or applying a policy can run application code.
            $lines[] = '$__lockScope = new \Archetype\Database\TransactionScope($client->getTransactionManager());';
        }

        if ($statement->isDynamic()) {
            $context = $context->withParamKeyMap($this->bindPlanBuilder->buildParamKeyMap(
                [...$this->context->sqlPlaceholders($statement), ...$statement->getBindNames()]
            ));
            $this->sqlNodeRenderer->reset();
            array_push($lines, ...$this->sqlNodeRenderer->renderDynamicSqlLines($statement, $context));
            $bind = '$bind';
            $replacements = $this->bindPlanBuilder->buildReplacementMap(
                $statement->getGlobalFilterParams(), $context->paramKeyMap
            );
        } else {
            $plan = $this->bindPlanBuilder->buildBindPlan($this->context->sqlPlaceholders($statement), $context);
            [$staticLines, $bind] = $this->renderStaticSqlLines($statement, $plan, $context, $statement->getTextSubstitution());
            array_push($lines, ...$staticLines);
            $replacements = $plan->replacements;
        }

        if ($statement->getKind() === StatementIr::KIND_SELECT) {
            array_push($lines, ...$this->renderSelectPolicyLines($statement, $context, $replacements));
            $options = $this->renderSelectOptions($mapper, $statement, $context);
            if ($options !== [] && $bind !== '$bind') {
                $lines[] = '$bind = ' . ($bind === 'null' ? '[]' : $bind) . ';';
                $bind = '$bind';
            }
            array_push($lines, ...$options);
        }
        array_push($lines, ...$this->renderExecutionLines($statement, $bind));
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

    /** @param array<string, string> $replacements */
    private function renderStaticSql(StatementIr|SelectKeyIr $statement, array $replacements): string
    {
        $sql = \Archetype\Codegen\Runtime\SqlHelper::replaceParamKeys($statement->getSql(), $replacements);
        $policies = $statement instanceof StatementIr && $statement->getTextParams() === []
            ? fn(string $source): string => $this->applyStatementPolicies($statement, $source, $replacements)
            : null;
        return $this->sqlNodeRenderer->renderSqlExpression($sql, $policies);
    }

    /** @return array{list<string>, string} SQL setup and the expression for its bindings. */
    private function renderStaticSqlLines(
        StatementIr|SelectKeyIr $statement,
        BindPlan $plan,
        ParamContext $context,
        ?string $textMode,
    ): array {
        $sql = $this->renderStaticSql($statement, $plan->replacements);
        $lines = ['$sql = ' . $sql . ';'];
        $bind = $this->renderBindArrayFromBindings($plan->bindings);
        $textParams = $statement->getTextParams();
        if ($textParams === [] || $textMode === null) {
            return [$lines, $bind];
        }
        $lines[] = '$bind = ' . ($bind === 'null' ? '[]' : $bind) . ';';
        $textMap = $this->bindPlanBuilder->renderTextParamMap($textParams, $context);
        $mode = var_export($textMode, true);
        $lines[] = "\$sql = \\Archetype\\Codegen\\Runtime\\SqlHelper::replaceTextParams(\$sql, {$textMap}, {$mode}, \$bind);";
        if ($statement instanceof StatementIr) {
            // A substituted fragment can introduce new clauses, columns or OR branches.
            array_push($lines, ...$this->sqlNodeRenderer->renderStatementPolicies($statement, $plan->replacements));
        }
        return [$lines, '$bind'];
    }

    /** @return list<string> */
    private function renderSelectOptions(MapperIr $mapper, StatementIr $statement, ParamContext $context): array
    {
        $option = static function (?string $id, string $kind) use ($mapper, $statement, $context): ?string {
            if ($id === null) {
                return null;
            }
            if ($mapper->getInterface() === null) {
                throw new \RuntimeException("{$kind} requires interface method for {$statement->getId()}");
            }
            $class = ltrim($mapper->getNamespace() . '\\' . $id, '\\');
            foreach ($context->paramTypes as $name => $type) {
                if ($type['type'] === $class) {
                    return $context->variable($name);
                }
            }
            throw new \RuntimeException("{$kind} param not found for {$statement->getId()}");
        };
        $criteriaParam = $option($statement->getCriteriaId(), 'Criteria');
        $projectionParam = $option($statement->getProjectionId(), 'Projection');
        $paginationParam = $option($statement->getPaginationId(), 'Pagination');
        $policyScopeParam = $statement->getPolicyScopeParam();
        $lines = [];
        if ($policyScopeParam !== null) {
            $policyScopeParam = $context->variable($policyScopeParam);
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
            $page = '';
            if ($mapper->getCriteriaPage($statement) !== null) {
                $page = ', ' . $paginationParam;
                $paginationParam = null;
            }
            $lines[] = "\$criteriaResult = {$criteriaParam}->apply(\$sql, \$bind{$page});";
            $lines[] = "\$sql = \$criteriaResult['sql'];";
            $lines[] = "\$bind = \$criteriaResult['bind'];";
        }
        if ($paginationParam !== null) {
            $lines[] = "\$paginationResult = {$paginationParam}->apply(\$sql, \$bind);";
            $lines[] = "\$sql = \$paginationResult['sql'];";
            $lines[] = "\$bind = \$paginationResult['bind'];";
        }
        return $lines;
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
        $params = $statement->getParamOrder();
        $method = $this->context->getInterfaceMethod($mapper, $methodName);
        $signature = $method ? $this->context->renderReflectionSignature($method) : $this->context->renderParamSignature($params);
        $placeholders = $this->context->sqlPlaceholders($statement);
        $context = $this->bindPlanBuilder->buildParamContext($mapper, $statement, $method);

        $paramKeyMap = $this->bindPlanBuilder->buildParamKeyMap($placeholders);
        $replacements = $this->bindPlanBuilder->buildReplacementMap($placeholders, $paramKeyMap);
        $bindings = [];
        foreach ($placeholders as $placeholder) {
            $key = $paramKeyMap[$placeholder];
            $bindings[$key] = str_starts_with($placeholder, $bulkParam . '.')
                ? $this->propertyAccess->renderPropertyAccessExpr('$__bulkItem', substr($placeholder, strlen($bulkParam) + 1), null)
                : $this->bindPlanBuilder->renderParamValueExpr($placeholder, $context);
        }

        $sql = $this->renderStaticSql($statement, $replacements);
        $client = var_export($statement->getClient(), true);
        $clientMethod = match ($kind) {
            StatementIr::KIND_INSERT => 'insert',
            StatementIr::KIND_UPDATE => 'update',
            StatementIr::KIND_DELETE => 'delete',
        };
        $bindExpr = $this->renderBindArrayFromBindings($bindings);

        $lines = $context->captureParameters();
        $lines[] = "\$client = \$this->clientRegistry->get({$client});";
        $lines = array_merge($lines, $this->renderCapabilityGuardLines($statement));
        $lines[] = "\$sql = {$sql};";
        $lines[] = "\$__totalRowCount = 0;";
        if ($kind === StatementIr::KIND_INSERT) {
            $lines[] = "\$__lastInsertId = null;";
        }
        $loop = [];
        $loop[] = "foreach ({$context->variable($bulkParam)} as \$__bulkItem) {";
        if ($bindExpr !== 'null') {
            $loop[] = "    \$__bind = {$bindExpr};";
            $loop[] = "    \$__result = \$client->{$clientMethod}(\$sql, \$__bind);";
        } else {
            $loop[] = "    \$__result = \$client->{$clientMethod}(\$sql);";
        }
        $loop[] = "    \$__totalRowCount += (int)(\$__result['rowCount'] ?? 0);";
        if ($kind === StatementIr::KIND_INSERT) {
            $loop[] = "    if (array_key_exists('lastInsertId', \$__result) && \$__result['lastInsertId'] !== null) {";
            $loop[] = "        \$__lastInsertId = (string)\$__result['lastInsertId'];";
            $loop[] = "    }";
        }
        $loop[] = "}";
        if ($this->invalidatesQueries($statement)) {
            // Outside a transaction earlier rows may already be committed when a later item fails.
            $lines[] = 'try {';
            foreach ($loop as $line) {
                $lines[] = '    ' . $line;
            }
            $lines[] = '} finally {';
            $lines[] = '    if ($__totalRowCount > 0) {';
            $lines[] = '        ' . $this->renderResultCacheInvalidationCall($statement);
            $lines[] = '    }';
            $lines[] = '}';
        } else {
            array_push($lines, ...$loop);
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

    /** @return list<string> */
    private function renderExecutionLines(
        StatementIr $statement,
        string $bindVar,
    ): array {
        $lines = [];
        $resultCacheTtl = $statement->getResultCacheTtl();
        if ($statement->getLockMode() !== null) {
            $wait = match ($statement->getLockWait()) {
                null => '',
                StatementIr::LOCK_WAIT_NOWAIT => ' NOWAIT',
                StatementIr::LOCK_WAIT_SKIP_LOCKED => ' SKIP LOCKED',
            };
            $clauses = match ($statement->getLockMode()) {
                StatementIr::LOCK_UPDATE => "'FOR UPDATE{$wait}'",
                StatementIr::LOCK_SHARE => "'FOR SHARE{$wait}', 'LOCK IN SHARE MODE{$wait}'",
            };
            if ($bindVar !== 'null' && $bindVar !== '$bind') {
                $lines[] = '$bind = ' . $bindVar . ';';
                $bindVar = '$bind';
            }
            $context = var_export('select ' . $statement->getId(), true);
            $lines[] = "\$sql = \\Archetype\\Codegen\\Runtime\\SqlHelper::appendLock(\$client, \$__lockScope, \$sql, {$context}, {$clauses});";
        }
        if ($bindVar === '$bind') {
            $lines[] = "\$bind = \$bind !== [] ? \$bind : null;";
        }
        if ($statement->getLockMode() !== null) {
            $lines[] = '$__rows = ' . $this->renderClientCall($statement, $bindVar) . ';';
            $lines[] = '$__lockScope->assertLock();';
            $lines[] = $statement->isStream()
                ? 'return $__lockScope->guardLockedRows($__rows);'
                : 'return $__rows;';
        } elseif ($statement->getKind() === StatementIr::KIND_SELECT && $resultCacheTtl !== null) {
            $region = var_export($statement->getResultCacheRegion(), true);
            $source = var_export($statement->getClient(), true);
            [$read, $ttl] = match ($statement->getResultCacheMode()) {
                StatementIr::RESULT_CACHE_MODE_NORMAL => ['true', $resultCacheTtl],
                StatementIr::RESULT_CACHE_MODE_GET => ['true', 'null'],
                StatementIr::RESULT_CACHE_MODE_PUT, StatementIr::RESULT_CACHE_MODE_REFRESH => ['false', $resultCacheTtl],
            };
            if ($bindVar !== '$bind') {
                $lines[] = "\$bind = {$bindVar};";
                $lines[] = "\$bind = \$bind !== [] ? \$bind : null;";
            }
            $lines[] = "return \$this->queryCache()->select(\$client, {$source}, \$sql, \$bind, {$region}, read: {$read}, ttl: {$ttl});";
        } elseif ($this->invalidatesQueries($statement)) {
            $lines[] = "\$__result = " . $this->renderClientCall($statement, $bindVar) . ';';
            $lines[] = $this->renderResultCacheInvalidationCall($statement);
            $lines[] = "return \$__result;";
        } else {
            $lines[] = 'return ' . $this->renderClientCall($statement, $bindVar) . ';';
        }
        return $lines;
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
        $params = $statement->getParamOrder();
        $method = $this->context->getInterfaceMethod($mapper, $statement->getId());
        $signature = $method ? $this->context->renderReflectionSignature($method) : $this->context->renderParamSignature($params);
        $context = $this->bindPlanBuilder->buildParamContext($mapper, $statement, $method);
        $plan = $this->bindPlanBuilder->buildBindPlan($selectKey->getParams(), $context);
        [$lines, $bind] = $this->renderStaticSqlLines($selectKey, $plan, $context, $statement->getTextSubstitution());
        $client = var_export($statement->getClient(), true);
        $lines = [...$context->captureParameters(), "\$client = \$this->clientRegistry->get({$client});", ...$lines];
        $lines[] = 'return ' . $this->renderClientCall($selectKey, $bind === '$bind' ? '$bind !== [] ? $bind : null' : $bind) . ';';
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

        if ($this->invalidatesQueries($statement)) {
            $lines[] = '$__cacheTx = $client->getTransactionManager();';
            $lines[] = 'if ($__cacheTx->getLevel() === 0) {';
            $lines[] = '    $__cacheTx = null;';
            $lines[] = '} elseif (!$__cacheTx instanceof \Archetype\Database\TransactionHookExecutor) {';
            $lines[] = "    throw new \\LogicException('Query cache invalidation requires transaction hooks.');";
            $lines[] = '}';
        }
        if ($statement->isStream()) {
            $lines[] = "\\Archetype\\Codegen\\Runtime\\SqlHelper::assertClientFeature(\$client, \\Archetype\\Database\\ProviderCapabilities::FEATURE_STREAM, {$contextExpr});";
        }
        if ($statement->isBulk()) {
            $lines[] = "\\Archetype\\Codegen\\Runtime\\SqlHelper::assertClientFeature(\$client, \\Archetype\\Database\\ProviderCapabilities::FEATURE_BULK, {$contextExpr});";
        }
        if ($statement->getUpsertDialect() !== null) {
            $lines[] = "\\Archetype\\Codegen\\Runtime\\SqlHelper::assertClientFeature(\$client, \\Archetype\\Database\\ProviderCapabilities::FEATURE_UPSERT, {$contextExpr});";
        }
        if ($statement->getKind() === StatementIr::KIND_INSERT && $statement->getReturning() !== null) {
            $lines[] = "\\Archetype\\Codegen\\Runtime\\SqlHelper::assertClientFeature(\$client, \\Archetype\\Database\\ProviderCapabilities::FEATURE_RETURNING, {$contextExpr});";
        } elseif ($statement->requiresLastInsertId()) {
            $hint = var_export("insert {$statement->getId()}, specify returning or selectKey for the key", true);
            $lines[] = "\\Archetype\\Codegen\\Runtime\\SqlHelper::assertClientFeature(\$client, \\Archetype\\Database\\ProviderCapabilities::FEATURE_LAST_INSERT_ID, {$hint});";
        }

        return $lines;
    }

    /**
     * @param array<string, string> $replacements
     * @return string[]
     */
    private function renderSelectPolicyLines(StatementIr $statement, ParamContext $context, array $replacements): array
    {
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
            $lines[] = "if ({$context->variable($withDeletedParam)} !== true) {";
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
    private function applyStatementPolicies(StatementIr $statement, string $sql, array $replacements): string
    {
        if ($statement->getKind() === StatementIr::KIND_INSERT) {
            if ($statement->getInsertPolicyValues() === []) {
                return $sql;
            }
            $values = $this->bindPlanBuilder->buildInsertPolicy($statement, $replacements);
            return \Archetype\Codegen\Runtime\SqlHelper::applyInsertPolicy($sql, $values);
        }
        foreach ($statement->getAuditUpdateAssignments() as $assignment) {
            if ($replacements !== []) {
                $assignment = \Archetype\Codegen\Runtime\SqlHelper::replaceParamKeys($assignment, $replacements);
            }
            $sql = \Archetype\Codegen\Runtime\SqlHelper::appendSetAssignment($sql, $assignment);
        }
        $tenantColumn = $statement->getTenantColumn();
        $tenantParam = $statement->getTenantParam();
        if ($tenantColumn === null || $tenantParam === null) {
            return $sql;
        }
        $key = $replacements[$tenantParam] ?? $tenantParam;
        return \Archetype\Codegen\Runtime\SqlHelper::appendWhereClause(
            $sql,
            $tenantColumn . ' = :' . $key
        );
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

    private function invalidatesQueries(StatementIr $statement): bool
    {
        return $this->usesResultCache
            && $statement->getKind() !== StatementIr::KIND_SELECT
            && $statement->isResultCacheEvictEnabled();
    }

    private function renderResultCacheInvalidationCall(StatementIr $statement): string
    {
        $regions = $statement->getResultCacheEvictRegions();
        if ($regions === []) {
            return '$this->queryCache()->invalidate($__cacheTx);';
        }

        $regionsExpr = $this->renderStringListExpr($regions);
        return "\$this->queryCache()->invalidate(\$__cacheTx, {$regionsExpr});";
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

    private function renderResultCacheSupport(MapperIr $mapper): string
    {
        $regions = $this->renderStringListExpr($mapper->queryCacheRegions());
        return <<<PHP
    private ?\\Archetype\\Cache\\QueryResultCache \$queryCache = null;

    public function queryCache(): \\Archetype\\Cache\\QueryResultCache
    {
        return \$this->queryCache ??= new \\Archetype\\Cache\\QueryResultCache(
            {$regions}, \$this->l2CacheFactory, \$this->l2CacheLogger
        );
    }
PHP;
    }

    private function renderTransactionAccess(): string
    {
        return <<<PHP
    public function transactionExecutor(string \$client): \\Archetype\\Database\\TransactionExecutor
    {
        return \$this->clientRegistry->get(\$client)->getTransactionManager();
    }
PHP;
    }
}
