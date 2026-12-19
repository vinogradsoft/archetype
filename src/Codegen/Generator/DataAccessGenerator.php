<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator;

use Archetype\Codegen\CompiledMapping;
use Archetype\Codegen\Generator\Planner\SqlPlan;
use Archetype\Codegen\Generator\Planner\SqlVariant;
use Archetype\Codegen\Generator\Planner\StatementReadPlan;
use Archetype\Codegen\Generator\Renderer\CacheDependencies;
use Archetype\Codegen\Generator\Renderer\ParameterRenderer;
use Archetype\Codegen\Generator\Renderer\PropertyAccessRenderer;
use Archetype\Codegen\Generator\Renderer\SqlNodeRenderer;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\SelectKeyIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Database\ClientRegistryInterface;

final class DataAccessGenerator
{
    private const string MYSQL = '$client instanceof \Archetype\Database\ProviderCapabilitiesProvider'
        . ' && $client->providerCapabilities()->usesMySqlComments';

    private PropertyAccessRenderer $propertyAccess;
    private ParameterRenderer $parameters;

    public function __construct(
        private readonly GeneratorContext $context,
        private readonly PhpClassWriter $classes,
        private readonly CompiledMapping $mapping,
    ) {
        $this->propertyAccess = new PropertyAccessRenderer($this->context);
        $this->parameters = new ParameterRenderer($this->propertyAccess);
    }

    public function render(string $dataAccessClass): string
    {
        $mapper = $this->mapping->mapper;
        $namespace = $this->context->namespaceOf($dataAccessClass);
        $class = $this->context->classNameOf($dataAccessClass);

        $this->propertyAccess->reset();

        $methods = [];
        $methodNames = [];
        foreach ($mapper->getStatements() as $statement) {
            $plan = $this->mapping->sql[$statement->getId()];
            $methods[] = $this->renderDataAccessMethod($mapper, $statement, $plan);
            $methodNames[$statement->getId()] = true;

            if ($plan->selectKey !== null) {
                $selectKeyName = $this->context->selectKeyMethodName($statement->getId());
                if (isset($methodNames[$selectKeyName])) {
                    throw new \RuntimeException("Duplicate data access method: {$selectKeyName}");
                }
                $methods[] = $this->renderSelectKeyMethod($mapper, $statement, $selectKeyName, $plan->selectKey);
                $methodNames[$selectKeyName] = true;
            }
        }

        $bodyWriter = new CodeWriter();
        $hasBody = false;
        if ($this->mapping->cache->needsQueryCache()) {
            $bodyWriter->addBlock($this->renderResultCacheSupport(), 0);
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

    private function renderClientCall(StatementIr|SelectKeyIr $statement, string $bind): string
    {
        $kind = $statement instanceof SelectKeyIr ? StatementIr::KIND_SELECT : $statement->getKind();
        $arguments = $bind === 'null' ? '$sql' : "\$sql, {$bind}";
        $read = $statement instanceof StatementIr ? ($this->mapping->reads->statements[$statement->getId()] ?? null) : null;
        if ($read?->stream) {
            if ($kind !== StatementIr::KIND_SELECT) {
                throw new \RuntimeException('Streaming is supported only for select statements');
            }
            if ($statement->getResultMapId() === null) {
                $arguments .= ', firstColumn: true';
            }
            return "\$client->selectStream({$arguments})";
        }

        if ($read?->cursor) {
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

    private function renderDataAccessMethod(MapperIr $mapper, StatementIr $statement, SqlPlan $plan): string
    {
        if ($statement->isBulk()) {
            return $this->renderBulkDataAccessMethod($mapper, $statement, $plan);
        }
        $read = $this->mapping->reads->statements[$statement->getId()] ?? null;
        $returnType = $read?->stream || $read?->cursor
            ? 'iterable' : 'array';
        $methodName = $statement->getId();
        [$signature] = $this->context->renderStatementParameters($mapper, $statement);
        $context = new ParamContext($statement, $this->mapping->bindings[$statement->getId()], $plan->keys);
        $client = var_export($statement->getClient(), true);
        $lines = [...$context->captureParameters(), "\$client = \$this->clientRegistry->get({$client});"];
        array_push($lines, ...$this->renderCapabilityGuardLines($statement));
        if ($statement->getLockMode() !== null) {
            // Binding a property or applying a policy can run application code.
            $lines[] = '$__lockScope = new \Archetype\Database\TransactionScope($client->getTransactionManager());';
        }

        $mysqlTest = self::MYSQL;
        $dialect = '';
        if ($read !== null && $statement->hasRuntimeSelectOptions()) {
            if ($plan->mysql?->mysqlEscapes) {
                // SQL assembly and optional clauses must share the same choice of quote rules.
                $lines[] = '$__mysql = ' . self::MYSQL . ';';
                $mysqlTest = '$__mysql';
                $dialect = ", dialect: (\$__mysql ? 'mysql' : 'portable')";
            } elseif ($plan->standard->mysqlEscapes) {
                $dialect = ", dialect: 'mysql'";
            }
        }
        [$setup, $bind] = $this->renderSqlPlan($statement, $plan, $context, $mysqlTest);
        array_push($lines, ...$setup);

        if ($read !== null) {
            array_push($lines, ...$this->renderSoftDeleteOption($statement, $context, $dialect));
            $options = $this->renderSelectOptions($read, $statement->getPolicyScopeParam(), $context, $dialect);
            if ($options !== [] && $bind !== '$bind') {
                // A dialect-specific expression can yield null, while options require an array.
                $values = $bind === 'null' ? '[]' : ($plan->mysql === null ? $bind : $bind . ' ?? []');
                $lines[] = '$bind = ' . $values . ';';
                $bind = '$bind';
            }
            array_push($lines, ...$options);
        }
        array_push($lines, ...$this->renderExecutionLines($statement, $bind, $plan, $dialect));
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

    /** @return array{list<string>, string} SQL setup and the expression for its bindings. */
    private function renderSqlPlan(
        StatementIr $statement,
        SqlPlan $plan,
        ParamContext $context,
        string $mysqlTest = self::MYSQL,
    ): array {
        if ($plan->mysql === null) {
            return $this->renderVariant($statement, $plan->standard, $context);
        }
        if ($plan->standard->nodes === null && $plan->standard->textParams === [] && $plan->mysql->textParams === []
            && $plan->standard->filters === [] && $plan->mysql->filters === []) {
            return $this->renderStaticChoice($plan->standard, $plan->mysql, $context, mysqlTest: $mysqlTest);
        }

        // Select once, before reading properties or entering a loop. Only the SQL setup differs.
        $lines = ['if (' . $mysqlTest . ') {'];
        foreach ([$plan->mysql, $plan->standard] as $variant) {
            if ($variant === $plan->standard) {
                $lines[] = '} else {';
            }
            [$setup, $bind] = $this->renderVariant($statement, $variant, $context);
            foreach ($setup as $line) {
                $lines[] = '    ' . $line;
            }
            if ($bind !== '$bind') {
                $lines[] = '    $bind = ' . ($bind === 'null' ? '[]' : $bind) . ';';
            }
        }
        $lines[] = '}';
        return [$lines, '$bind'];
    }

    /** @return array{list<string>, string} */
    private function renderStaticChoice(
        SqlVariant $standard,
        SqlVariant $mysql,
        ParamContext $context,
        bool $bulk = false,
        string $mysqlTest = self::MYSQL,
    ): array {
        $sql = var_export($standard->sql, true);
        $mysqlSql = var_export($mysql->sql, true);
        $bind = $this->renderBindings($standard, $context);
        if ($mysql->bindings === $standard->bindings) {
            return [['$sql = (' . $mysqlTest . " ? {$mysqlSql} : {$sql});"], $bind];
        }
        $mysqlBind = $this->renderBindings($mysql, $context);
        if ($bulk) {
            // Evaluate the dialect once, and the bindings only when the row is available.
            return [[
                '$__mysql = ' . $mysqlTest . ';',
                "\$sql = (\$__mysql ? {$mysqlSql} : {$sql});",
            ], "(\$__mysql ? {$mysqlBind} : {$bind})"];
        }
        return [[
            'if (' . $mysqlTest . ') {',
            "    \$sql = {$mysqlSql};",
            "    \$__bind = {$mysqlBind};",
            '} else {',
            "    \$sql = {$sql};",
            "    \$__bind = {$bind};",
            '}',
        ], '$__bind'];
    }

    /** @return array{list<string>, string} */
    private function renderVariant(StatementIr $statement, SqlVariant $variant, ParamContext $context): array
    {
        $renderer = new SqlNodeRenderer($this->context, $this->parameters, $variant);
        if ($variant->nodes !== null) {
            return [$renderer->renderDynamicSqlLines($statement, $context), '$bind'];
        }

        $lines = ['$sql = ' . $this->context->renderSqlNowdoc($variant->sql) . ';'];
        $bind = $this->renderBindings($variant, $context);
        if ($variant->textParams !== [] && $statement->getTextSubstitution() !== null) {
            $lines[] = '$bind = ' . ($bind === 'null' ? '[]' : $bind) . ';';
            $textMap = $this->parameters->renderTextParamMap($variant->textParams, $context);
            $mode = var_export($statement->getTextSubstitution(), true);
            $dialect = $variant->mysqlEscapes ? ", dialect: 'mysql'" : '';
            $lines[] = "\$sql = \\Archetype\\Codegen\\Runtime\\SqlHelper::replaceTextParams(\$sql, {$textMap}, {$mode}, \$bind{$dialect});";
            $bind = '$bind';
        }
        if ($variant->deferred !== null) {
            array_push($lines, ...$renderer->renderStatementPolicies($variant->deferred));
        }
        array_push($lines, ...$renderer->renderFilters());
        return [$lines, $bind];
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
        $options = array_map($context->variable(...), $read->modifiers);
        $criteriaParam = $options['criteria'] ?? null;
        $projectionParam = $options['projection'] ?? null;
        $paginationParam = $options['pagination'] ?? null;
        $lines = [];
        if ($policyScopeParam !== null) {
            $policyScopeParam = $context->variable($policyScopeParam);
            $lines[] = "\$__policyScope = {$policyScopeParam}->providePolicyScope();";
            $lines[] = "\$__policyWhere = \$__policyScope->getWhereClause();";
            $lines[] = "if (\$__policyWhere !== '') {";
            $lines[] = "    \$sql = \\Archetype\\Codegen\\Runtime\\SqlHelper::appendWhereClause(\$sql, \$__policyWhere{$dialect});";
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
            $lines[] = "\$sql = {$projectionParam}->apply(\$sql{$dialect});";
        }
        if ($criteriaParam !== null) {
            $page = '';
            if ($read->pageWithCriteria) {
                $page = ', ' . $paginationParam;
                $paginationParam = null;
            }
            $lines[] = "\$criteriaResult = {$criteriaParam}->apply(\$sql, \$bind{$page}{$dialect});";
            $lines[] = "\$sql = \$criteriaResult['sql'];";
            $lines[] = "\$bind = \$criteriaResult['bind'];";
        }
        if ($paginationParam !== null) {
            $lines[] = "\$paginationResult = {$paginationParam}->apply(\$sql, \$bind{$dialect});";
            $lines[] = "\$sql = \$paginationResult['sql'];";
            $lines[] = "\$bind = \$paginationResult['bind'];";
        }
        return $lines;
    }

    private function renderBulkDataAccessMethod(MapperIr $mapper, StatementIr $statement, SqlPlan $plan): string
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
        [$signature] = $this->context->renderStatementParameters($mapper, $statement);
        $context = new ParamContext($statement, $this->mapping->bindings[$statement->getId()], $plan->keys);
        if ($plan->mysql !== null) {
            [$setup, $bindExpr] = $this->renderStaticChoice($plan->standard, $plan->mysql, $context, bulk: true);
        } else {
            $setup = ['$sql = ' . $this->context->renderSqlNowdoc($plan->standard->sql) . ';'];
            $bindExpr = $this->renderBindings($plan->standard, $context);
        }
        $client = var_export($statement->getClient(), true);
        $clientMethod = match ($kind) {
            StatementIr::KIND_INSERT => 'insert',
            StatementIr::KIND_UPDATE => 'update',
            StatementIr::KIND_DELETE => 'delete',
        };

        $lines = $context->captureParameters();
        $lines[] = "\$client = \$this->clientRegistry->get({$client});";
        $lines = array_merge($lines, $this->renderCapabilityGuardLines($statement));
        array_push($lines, ...$setup);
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
        SqlPlan $plan,
        string $dialect,
    ): array {
        $lines = [];
        $resultCacheTtl = $statement->getResultCacheTtl();
        if ($plan->lock !== null) {
            $clauses = var_export($plan->lock, true);
            if ($plan->shareMode !== null) {
                $clauses .= ', ' . var_export($plan->shareMode, true);
            }
            if ($bindVar !== 'null' && $bindVar !== '$bind') {
                $lines[] = '$bind = ' . $bindVar . ';';
                $bindVar = '$bind';
            }
            $context = var_export('select ' . $statement->getId(), true);
            $lines[] = "\$sql = \\Archetype\\Codegen\\Runtime\\SqlHelper::appendLock(\$client, \$__lockScope, \$sql, {$context}, {$clauses}{$dialect});";
        }
        if ($bindVar === '$bind') {
            $lines[] = "\$bind = \$bind !== [] ? \$bind : null;";
        }
        if ($statement->getLockMode() !== null) {
            $lines[] = '$__rows = ' . $this->renderClientCall($statement, $bindVar) . ';';
            $lines[] = '$__lockScope->assertLock();';
            $lines[] = $this->mapping->reads->select($statement)->stream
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
        string $methodName,
        SqlPlan $plan,
    ): string {
        $selectKey = $statement->getSelectKey();
        if ($selectKey === null) {
            throw new \RuntimeException("Missing selectKey for method {$statement->getId()}");
        }
        [$signature] = $this->context->renderStatementParameters($mapper, $statement);
        $context = new ParamContext($statement, $this->mapping->bindings[$statement->getId()], $plan->keys);
        [$lines, $bind] = $this->renderSqlPlan($statement, $plan, $context);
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
        if ($this->mapping->reads->statements[$statement->getId()]->stream ?? false) {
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

    /** @return string[] */
    private function renderSoftDeleteOption(StatementIr $statement, ParamContext $context, string $dialect): array
    {
        $lines = [];
        $softDeleteColumn = $statement->getSoftDeleteColumn();
        $withDeletedParam = $statement->getWithDeletedParam();
        if ($softDeleteColumn !== null && $withDeletedParam !== null) {
            $clauseExpr = var_export($softDeleteColumn . ' IS NULL', true);
            $lines[] = "if ({$context->variable($withDeletedParam)} !== true) {";
            $lines[] = "    \$sql = \\Archetype\\Codegen\\Runtime\\SqlHelper::appendWhereClause(\$sql, {$clauseExpr}{$dialect});";
            $lines[] = "}";
        }
        return $lines;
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

    private function invalidatesQueries(StatementIr $statement): bool
    {
        return $this->mapping->cache->needsQueryCache()
            && $statement->getKind() !== StatementIr::KIND_SELECT
            && $statement->isResultCacheEvictEnabled();
    }

    private function renderResultCacheInvalidationCall(StatementIr $statement): string
    {
        $regions = $statement->getResultCacheEvictRegions();
        if ($regions === []) {
            return '$this->queryCache()->invalidate($__cacheTx);';
        }

        $regionsExpr = $this->context->renderStringList($regions);
        return "\$this->queryCache()->invalidate(\$__cacheTx, {$regionsExpr});";
    }

    private function renderResultCacheSupport(): string
    {
        $regions = $this->context->renderStringList($this->mapping->cache->queryRegions);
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
