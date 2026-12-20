<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator;

use Archetype\Codegen\CompiledMapping;
use Archetype\Codegen\Generator\Renderer\CacheDependencies;
use Archetype\Codegen\Generator\Renderer\ParameterRenderer;
use Archetype\Codegen\Generator\Renderer\PropertyAccessRenderer;
use Archetype\Codegen\Generator\Renderer\SqlPlanRenderer;
use Archetype\Codegen\Ir\SelectKeyIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Php\GeneratedNames;
use Archetype\Codegen\Planning\SqlPlan;
use Archetype\Codegen\Planning\StatementReadPlan;
use Archetype\Database\ClientRegistryInterface;

final class DataAccessGenerator
{
    private PropertyAccessRenderer $propertyAccess;
    private SqlPlanRenderer $sql;

    public function __construct(
        private readonly GeneratorContext $context,
        private readonly PhpClassWriter $classes,
        private readonly CompiledMapping $mapping,
    ) {
        $this->propertyAccess = new PropertyAccessRenderer($this->context);
        $this->sql = new SqlPlanRenderer(new ParameterRenderer($this->propertyAccess));
    }

    public function render(string $dataAccessClass): string
    {
        $mapper = $this->mapping->mapper;
        $namespace = GeneratedNames::namespaceOf($dataAccessClass);
        $class = GeneratedNames::shortClass($dataAccessClass);

        $this->propertyAccess->reset();

        $methods = [];
        foreach ($mapper->getStatements() as $statement) {
            $plan = $this->mapping->sql[$statement->getId()];
            $methods[] = $this->renderDataAccessMethod($statement, $plan);

            if ($plan->selectKey !== null) {
                $selectKeyName = GeneratedNames::selectKey($statement->getId());
                $methods[] = $this->renderSelectKeyMethod($statement, $selectKeyName, $plan->selectKey);
            }
        }

        $bodyWriter = new CodeWriter();
        $hasBody = false;
        if ($this->mapping->cache->needsQueryCache()) {
            $bodyWriter->addBlock($this->renderResultCacheSupport(), 0);
            $hasBody = true;
        }
        if ($this->mapping->symbols->transactionAccess) {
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
        $cacheParameters = CacheDependencies::parameters($this->mapping->cache->needsQueryCache(), promote: true);
        $body = $bodyWriter->toString();

        $body = <<<PHP
    public function __construct(
        private readonly ClientRegistryInterface \$clientRegistry{$cacheParameters},
    ) {}

{$body}
PHP;
        return $this->classes->render($namespace, $class, $body, imports: [ClientRegistryInterface::class]);
    }

    private function renderClientCall(StatementIr|SelectKeyIr $statement, ParamContext $context, string $bind): string
    {
        $kind = $statement instanceof SelectKeyIr ? StatementIr::KIND_SELECT : $statement->getKind();
        $client = $context->client;
        $arguments = $bind === 'null' ? $context->sql : "{$context->sql}, {$bind}";
        $read = $statement instanceof StatementIr ? ($this->mapping->reads->statements[$statement->getId()] ?? null) : null;
        if ($read?->stream) {
            if ($kind !== StatementIr::KIND_SELECT) {
                throw new \RuntimeException('Streaming is supported only for select statements');
            }
            if ($statement->getResultMapId() === null) {
                $arguments .= ', firstColumn: true';
            }
            return "{$client}->selectStream({$arguments})";
        }

        if ($read?->cursor) {
            return "{$client} instanceof \\Archetype\\Database\\ProviderCapabilitiesProvider"
                . " && !{$client}->providerCapabilities()->supports(\\Archetype\\Database\\ProviderCapabilities::FEATURE_STREAM)\n"
                . "            ? {$client}->select({$arguments})\n"
                . "            : {$client}->selectStream({$arguments})";
        }

        return match ($kind) {
            StatementIr::KIND_SELECT, StatementIr::KIND_INSERT, StatementIr::KIND_UPDATE, StatementIr::KIND_DELETE =>
                "{$client}->{$kind}({$arguments})",
            default => throw new \RuntimeException("Unsupported statement kind: {$kind}"),
        };
    }

    private function renderDataAccessMethod(StatementIr $statement, SqlPlan $plan): string
    {
        $read = $this->mapping->reads->statements[$statement->getId()] ?? null;
        $returnType = $read?->stream || $read?->cursor ? 'iterable' : 'array';
        $methodName = $statement->getId();
        $parameters = $this->context->parameters[$methodName];
        $context = new ParamContext(
            $parameters->scope($statement->getBindNames()), $this->mapping->bindings[$methodName], $plan->keys,
        );
        $client = var_export($statement->getClient(), true);
        $lines = ["{$context->client} = \$this->clientRegistry->get({$client});"];
        array_push($lines, ...$this->renderCapabilityGuardLines($statement, $context));
        if ($statement->getLockMode() !== null) {
            // Binding a property or applying a policy can run application code.
            $lock = $context->scope->local('__lockScope');
            $lines[] = "{$lock} = new \\Archetype\\Database\\TransactionScope({$context->client}->getTransactionManager());";
        }

        [$setup, $bind] = $this->sql->render($statement, $plan, $context);
        array_push($lines, ...$setup);
        $dialect = $read !== null && $statement->hasRuntimeSelectOptions() ? $this->sql->optionDialect($plan, $context) : '';
        if ($read !== null) {
            array_push($lines, ...$this->renderSoftDeleteOption($statement, $context, $dialect));
            $options = $this->renderSelectOptions($read, $statement->getPolicyScopeParam(), $context, $dialect);
            if ($options !== [] && $bind !== $context->bind) {
                // A dialect-specific expression can yield null, while options require an array.
                $values = $bind === 'null' ? '[]' : ($plan->alternatives === [] ? $bind : $bind . ' ?? []');
                $lines[] = "{$context->bind} = {$values};";
                $bind = $context->bind;
            }
            array_push($lines, ...$options);
        }
        $execution = $statement->isBulk()
            ? $this->renderBulkExecution($statement, $context, $bind)
            : $this->renderExecutionLines($statement, $context, $bind, $plan, $dialect);
        $body = CodeWriter::fromLines([...$lines, ...$execution], 8);

        return <<<PHP
    public function {$methodName}({$parameters->declaration}): {$returnType}
    {
{$body}
    }
PHP;
    }

    /** @return list<string> */
    private function renderSelectOptions(
        StatementReadPlan $read,
        ?string $policyScopeParam,
        ParamContext $context,
        string $dialect,
    ): array {
        if ($read->modifiers === [] && $policyScopeParam === null) {
            return [];
        }
        $options = array_map(static fn(string $name): string => '$' . $name, $read->modifiers);
        $criteriaParam = $options['criteria'] ?? null;
        $projectionParam = $options['projection'] ?? null;
        $paginationParam = $options['pagination'] ?? null;
        $sql = $context->sql;
        $bind = $context->bind;
        $lines = [];
        if ($policyScopeParam !== null) {
            $scope = $context->scope->fresh('__policyScope');
            $where = $context->scope->fresh('__policyWhere');
            $values = $context->scope->fresh('__policyBind');
            $key = $context->scope->fresh('__k');
            $value = $context->scope->fresh('__v');
            $lines[] = "{$scope} = \${$policyScopeParam}->providePolicyScope();";
            $lines[] = "{$where} = {$scope}->getWhereClause();";
            $lines[] = "if ({$where} !== '') {";
            $lines[] = "    {$sql} = \\Archetype\\Codegen\\Runtime\\SqlClauses::appendWhereClause({$sql}, {$where}{$dialect});";
            $lines[] = "}";
            $lines[] = "{$values} = {$scope}->getBindings();";
            $lines[] = "if ({$values} !== []) {";
            $lines[] = "    foreach ({$values} as {$key} => {$value}) {";
            $lines[] = "        if (array_key_exists({$key}, {$bind})) {";
            $lines[] = "            throw new \\RuntimeException(\"Policy scope binding key '{{$key}}' collides with existing bind\");";
            $lines[] = "        }";
            $lines[] = "        {$bind}[{$key}] = {$value};";
            $lines[] = "    }";
            $lines[] = "}";
        }
        if ($projectionParam !== null) {
            $lines[] = "{$sql} = {$projectionParam}->apply({$sql}{$dialect});";
        }
        if ($criteriaParam !== null) {
            $page = '';
            if ($read->pageWithCriteria) {
                $page = ', ' . $paginationParam;
                $paginationParam = null;
            }
            $result = $context->scope->fresh('criteriaResult');
            $lines[] = "{$result} = {$criteriaParam}->apply({$sql}, {$bind}{$page}{$dialect});";
            $lines[] = "{$sql} = {$result}['sql'];";
            $lines[] = "{$bind} = {$result}['bind'];";
        }
        if ($paginationParam !== null) {
            $result = $context->scope->fresh('paginationResult');
            $lines[] = "{$result} = {$paginationParam}->apply({$sql}, {$bind}{$dialect});";
            $lines[] = "{$sql} = {$result}['sql'];";
            $lines[] = "{$bind} = {$result}['bind'];";
        }
        return $lines;
    }

    /** @return list<string> */
    private function renderBulkExecution(StatementIr $statement, ParamContext $context, string $bindExpr): array
    {
        $kind = $statement->getKind();
        if ($kind !== StatementIr::KIND_INSERT && $kind !== StatementIr::KIND_UPDATE && $kind !== StatementIr::KIND_DELETE) {
            throw new \RuntimeException("bulkParam is supported only for DML statements: {$statement->getId()}");
        }

        $bulkParam = $statement->getBulkParam()
            ?? throw new \LogicException("Missing bulkParam for bulk statement: {$statement->getId()}");
        $item = $context->scope->local('__bulkItem');
        $total = $context->scope->fresh('__totalRowCount');
        $lastId = $context->scope->fresh('__lastInsertId');
        $result = $context->scope->fresh('__result');
        $lines = ["{$total} = 0;"];
        if ($kind === StatementIr::KIND_INSERT) {
            $lines[] = "{$lastId} = null;";
        }
        $loop = ["foreach (\${$bulkParam} as {$item}) {"];
        $arguments = $context->sql;
        if ($bindExpr !== 'null') {
            $bind = $context->scope->fresh('__bind');
            $loop[] = "    {$bind} = {$bindExpr};";
            $arguments .= ', ' . $bind;
        }
        $loop[] = "    {$result} = {$context->client}->{$kind}({$arguments});";
        $loop[] = "    {$total} += (int)({$result}['rowCount'] ?? 0);";
        if ($kind === StatementIr::KIND_INSERT) {
            $loop[] = "    if (array_key_exists('lastInsertId', {$result}) && {$result}['lastInsertId'] !== null) {";
            $loop[] = "        {$lastId} = (string){$result}['lastInsertId'];";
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
            $lines[] = "    if ({$total} > 0) {";
            $lines[] = '        ' . $this->renderResultCacheInvalidationCall($statement, $context);
            $lines[] = '    }';
            $lines[] = '}';
        } else {
            array_push($lines, ...$loop);
        }
        if ($kind === StatementIr::KIND_INSERT) {
            $lines[] = "return ['lastInsertId' => {$lastId}, 'rowCount' => {$total}, 'rows' => []];";
        } else {
            $lines[] = "return ['rowCount' => {$total}];";
        }
        return $lines;
    }

    /** @return list<string> */
    private function renderExecutionLines(
        StatementIr $statement,
        ParamContext $context,
        string $bindVar,
        SqlPlan $plan,
        string $dialect,
    ): array {
        $lines = [];
        $client = $context->client;
        $sql = $context->sql;
        $bind = $context->bind;
        $resultCacheTtl = $statement->getResultCacheTtl();
        if ($plan->lock !== null) {
            $lock = $context->scope->local('__lockScope');
            $clauses = var_export($plan->lock, true);
            if ($plan->lockOverrides !== []) {
                $clauses .= ', ' . PhpLiteral::renderArrayLiteral($plan->lockOverrides, 8);
            }
            if ($bindVar !== 'null' && $bindVar !== $bind) {
                $lines[] = "{$bind} = {$bindVar};";
                $bindVar = $bind;
            }
            $label = var_export('select ' . $statement->getId(), true);
            $lines[] = "{$sql} = \\Archetype\\Codegen\\Runtime\\SqlExecution::appendLock({$client}, {$lock}, {$sql}, {$label}, {$clauses}{$dialect});";
        }
        if ($bindVar === $bind) {
            $lines[] = "{$bind} = {$bind} !== [] ? {$bind} : null;";
        }
        if ($statement->getLockMode() !== null) {
            $lock = $context->scope->local('__lockScope');
            $rows = $context->scope->fresh('__rows');
            $lines[] = "{$rows} = " . $this->renderClientCall($statement, $context, $bindVar) . ';';
            $lines[] = "{$lock}->assertLock();";
            $lines[] = $this->mapping->reads->select($statement)->stream
                ? "return {$lock}->guardLockedRows({$rows});"
                : "return {$rows};";
        } elseif ($statement->getKind() === StatementIr::KIND_SELECT && $resultCacheTtl !== null) {
            $region = var_export($statement->getResultCacheRegion(), true);
            $source = var_export($statement->getClient(), true);
            [$read, $ttl] = match ($statement->getResultCacheMode()) {
                StatementIr::RESULT_CACHE_MODE_NORMAL => ['true', $resultCacheTtl],
                StatementIr::RESULT_CACHE_MODE_GET => ['true', 'null'],
                StatementIr::RESULT_CACHE_MODE_PUT, StatementIr::RESULT_CACHE_MODE_REFRESH => ['false', $resultCacheTtl],
            };
            if ($bindVar !== $bind) {
                $lines[] = "{$bind} = {$bindVar};";
                $lines[] = "{$bind} = {$bind} !== [] ? {$bind} : null;";
            }
            $lines[] = "return \$this->queryCache()->select({$client}, {$source}, {$sql}, {$bind}, {$region}, read: {$read}, ttl: {$ttl});";
        } elseif ($this->invalidatesQueries($statement)) {
            $result = $context->scope->fresh('__result');
            $lines[] = "{$result} = " . $this->renderClientCall($statement, $context, $bindVar) . ';';
            $lines[] = $this->renderResultCacheInvalidationCall($statement, $context);
            $lines[] = "return {$result};";
        } else {
            $lines[] = 'return ' . $this->renderClientCall($statement, $context, $bindVar) . ';';
        }
        return $lines;
    }

    private function renderSelectKeyMethod(
        StatementIr $statement,
        string $methodName,
        SqlPlan $plan,
    ): string {
        $selectKey = $statement->getSelectKey();
        if ($selectKey === null) {
            throw new \RuntimeException("Missing selectKey for method {$statement->getId()}");
        }
        $id = $statement->getId();
        $parameters = $this->context->parameters[$id];
        $context = new ParamContext(
            $parameters->scope($statement->getBindNames()), $this->mapping->bindings[$id], $plan->keys,
        );
        [$lines, $bind] = $this->sql->render($statement, $plan, $context);
        $client = var_export($statement->getClient(), true);
        array_unshift($lines, "{$context->client} = \$this->clientRegistry->get({$client});");
        if ($bind === $context->bind) {
            $bind = "{$bind} !== [] ? {$bind} : null";
        }
        $lines[] = 'return ' . $this->renderClientCall($selectKey, $context, $bind) . ';';
        $body = CodeWriter::fromLines($lines, 8);

        return <<<PHP
    public function {$methodName}({$parameters->declaration}): array
    {
{$body}
    }
PHP;
    }

    /**
     * @return string[]
     */
    private function renderCapabilityGuardLines(StatementIr $statement, ParamContext $context): array
    {
        $client = $context->client;
        $contextExpr = var_export($statement->getKind() . ' ' . $statement->getId(), true);
        $lines = [];

        if ($this->invalidatesQueries($statement)) {
            $tx = $context->scope->local('__cacheTx');
            $lines[] = "{$tx} = {$client}->getTransactionManager();";
            $lines[] = "if ({$tx}->getLevel() === 0) {";
            $lines[] = "    {$tx} = null;";
            $lines[] = "} elseif (!{$tx} instanceof \\Archetype\\Database\\TransactionHookExecutor) {";
            $lines[] = "    throw new \\LogicException('Query cache invalidation requires transaction hooks.');";
            $lines[] = '}';
        }
        if ($this->mapping->reads->statements[$statement->getId()]->stream ?? false) {
            $lines[] = "\\Archetype\\Codegen\\Runtime\\SqlExecution::assertClientFeature({$client}, \\Archetype\\Database\\ProviderCapabilities::FEATURE_STREAM, {$contextExpr});";
        }
        if ($statement->isBulk()) {
            $lines[] = "\\Archetype\\Codegen\\Runtime\\SqlExecution::assertClientFeature({$client}, \\Archetype\\Database\\ProviderCapabilities::FEATURE_BULK, {$contextExpr});";
        }
        if ($statement->getUpsertDialect() !== null) {
            $lines[] = "\\Archetype\\Codegen\\Runtime\\SqlExecution::assertClientFeature({$client}, \\Archetype\\Database\\ProviderCapabilities::FEATURE_UPSERT, {$contextExpr});";
        }
        if ($statement->getKind() === StatementIr::KIND_INSERT && $statement->getReturning() !== null) {
            $lines[] = "\\Archetype\\Codegen\\Runtime\\SqlExecution::assertClientFeature({$client}, \\Archetype\\Database\\ProviderCapabilities::FEATURE_RETURNING, {$contextExpr});";
        } elseif ($statement->requiresLastInsertId()) {
            $hint = var_export("insert {$statement->getId()}, specify returning or selectKey for the key", true);
            $lines[] = "\\Archetype\\Codegen\\Runtime\\SqlExecution::assertClientFeature({$client}, \\Archetype\\Database\\ProviderCapabilities::FEATURE_LAST_INSERT_ID, {$hint});";
        }

        return $lines;
    }

    /** @return string[] */
    private function renderSoftDeleteOption(StatementIr $statement, ParamContext $context, string $dialect): array
    {
        $lines = [];
        $softDeleteColumn = $statement->getSoftDeleteColumn();
        $withDeletedParam = $statement->getWithDeletedParam();
        if ($softDeleteColumn !== null && $withDeletedParam !== null) {
            $clauseExpr = var_export($softDeleteColumn . ' IS NULL', true);
            $sql = $context->sql;
            $lines[] = "if (\${$withDeletedParam} !== true) {";
            $lines[] = "    {$sql} = \\Archetype\\Codegen\\Runtime\\SqlClauses::appendWhereClause({$sql}, {$clauseExpr}{$dialect});";
            $lines[] = "}";
        }
        return $lines;
    }

    private function invalidatesQueries(StatementIr $statement): bool
    {
        return $this->mapping->cache->needsQueryCache()
            && $statement->getKind() !== StatementIr::KIND_SELECT
            && $statement->isResultCacheEvictEnabled();
    }

    private function renderResultCacheInvalidationCall(StatementIr $statement, ParamContext $context): string
    {
        $tx = $context->scope->local('__cacheTx');
        $regions = $statement->getResultCacheEvictRegions();
        if ($regions === []) {
            return "\$this->queryCache()->invalidate({$tx});";
        }

        $regionsExpr = PhpLiteral::renderStringList($regions);
        return "\$this->queryCache()->invalidate({$tx}, {$regionsExpr});";
    }

    private function renderResultCacheSupport(): string
    {
        $regions = PhpLiteral::renderStringList($this->mapping->cache->queryRegions);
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
