<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator;

use Archetype\Codegen\Generator\Renderer\CacheDependencies;
use Archetype\Codegen\Generator\Renderer\ParameterRenderer;
use Archetype\Codegen\Generator\Renderer\PropertyAccessRenderer;
use Archetype\Codegen\Generator\Renderer\SqlPlanRenderer;
use Archetype\Codegen\Generator\Renderer\WriteStateRenderer;
use Archetype\Codegen\Php\GeneratedNames;
use Archetype\Codegen\Planning\CompiledDml;
use Archetype\Codegen\Planning\CompiledSelect;
use Archetype\Codegen\Planning\CompiledStatement;
use Archetype\Codegen\Planning\DmlResult;
use Archetype\Codegen\Planning\SqlPlan;
use Archetype\Database\ClientRegistryInterface;

final class DataAccessGenerator
{
    private PropertyAccessRenderer $propertyAccess;
    private SqlPlanRenderer $sql;

    public function __construct(
        private readonly GeneratorContext $context,
        private readonly PhpClassWriter $classes,
    ) {
        $this->propertyAccess = new PropertyAccessRenderer($this->context);
        $this->sql = new SqlPlanRenderer(new ParameterRenderer($this->propertyAccess));
    }

    public function render(string $dataAccessClass): string
    {
        $mapper = $this->context->mapping->mapper;
        $namespace = GeneratedNames::namespaceOf($dataAccessClass);
        $class = GeneratedNames::shortClass($dataAccessClass);

        $this->propertyAccess->reset();

        $methods = [];
        foreach ($this->context->mapping->statements as $statement) {
            $methods[] = $this->renderDataAccessMethod($statement);
            if ($statement instanceof CompiledDml && $statement->sql->selectKey !== null) {
                $methods[] = $this->renderSelectKeyMethod($statement, $statement->sql->selectKey);
            }
        }

        $bodyWriter = new CodeWriter();
        $hasBody = false;
        if ($this->context->mapping->cache->needsQueryCache()) {
            $bodyWriter->addBlock($this->renderResultCacheSupport(), 0);
            $hasBody = true;
        }
        if ($this->context->mapping->symbols->transactionAccess) {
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
        $cacheParameters = CacheDependencies::parameters($this->context->mapping->cache->needsQueryCache(), promote: true);
        $body = $bodyWriter->toString();

        $body = <<<PHP
    public function __construct(
        private readonly ClientRegistryInterface \$clientRegistry{$cacheParameters},
    ) {}

{$body}
PHP;
        return $this->classes->render($namespace, $class, $body, imports: [ClientRegistryInterface::class]);
    }

    private function renderClientCall(CompiledStatement $statement, ParamContext $context, string $bind): string
    {
        $client = $context->client;
        $arguments = $bind === 'null' ? $context->sql : "{$context->sql}, {$bind}";
        if ($statement instanceof CompiledSelect && $statement->options->stream) {
            if ($statement->map === null) {
                $arguments .= ', firstColumn: true';
            }
            return "{$client}->selectStream({$arguments})";
        }

        if ($statement instanceof CompiledSelect && $statement->cursor) {
            return "{$client} instanceof \\Archetype\\Database\\ProviderCapabilitiesProvider"
                . " && !{$client}->providerCapabilities()->supports(\\Archetype\\Database\\ProviderCapabilities::FEATURE_STREAM)\n"
                . "            ? {$client}->select({$arguments})\n"
                . "            : {$client}->selectStream({$arguments})";
        }

        return "{$client}->{$statement->kind}({$arguments})";
    }

    private function renderDataAccessMethod(CompiledStatement $statement): string
    {
        $plan = $statement->sql;
        $returnType = $statement instanceof CompiledSelect && ($statement->options->stream || $statement->cursor)
            ? 'iterable' : 'array';
        $methodName = $statement->id;
        $parameters = $this->context->executionParameters($statement);
        $convertedKeys = $this->context->mapping->writes->convertedKeys[$methodName] ?? [];
        $context = new ParamContext(
            $parameters->scope($statement->bindNames), $statement->bindings, $plan->keys, $convertedKeys,
        );
        $client = var_export($statement->client, true);
        $lines = ["{$context->client} = \$this->clientRegistry->get({$client});"];
        array_push($lines, ...$this->renderCapabilityGuardLines($statement, $context));
        $tracked = $statement instanceof CompiledDml && $statement->trackedBulk !== null;
        $guard = $tracked || ($statement instanceof CompiledDml && $statement->guardBindings);
        if ($plan->lock !== null) {
            $scope = $context->scope->local('__lockScope');
            $lines[] = "{$scope} = new \\Archetype\\Database\\TransactionScope({$context->client}->getTransactionManager());";
        }

        [$setup, $bind] = $this->sql->render($statement, $plan, $context);
        $declaration = $parameters->declaration;
        if ($guard) {
            if (!$tracked && $bind !== 'null' && $bind !== $context->bind) {
                $setup[] = "{$context->bind} = {$bind};";
                $bind = $context->bind;
            }
            $setup = WriteStateRenderer::guardSetup($context->scope, "{$context->client}->getTransactionManager()", $setup);
        }
        array_push($lines, ...$setup);
        if ($tracked) {
            $declaration .= ", array &{$context->scope->local('__written')} = []";
            if ($statement->trackedBulk->needsKeys) {
                $declaration .= ", ?array {$context->scope->local('__bulkKeys')} = null";
            }
        }
        if ($statement instanceof CompiledDml && $statement->captureBindings) {
            // Direct and graph calls share the exact values sent to the client.
            $declaration .= ($declaration === '' ? '' : ', ') . "?array &{$context->bind} = null";
            if ($bind !== $context->bind) {
                $lines[] = "{$context->bind} = {$bind};";
                $bind = $context->bind;
            }
        }
        if ($statement instanceof CompiledDml && $statement->singleRow !== null) {
            // A lazy client factory can run application code between the identity check and binding.
            $changed = [];
            foreach ($statement->singleRow->keyBindings as $i => $key) {
                $expected = $context->scope->fresh('__expectedId' . $i);
                $declaration .= ", mixed {$expected} = null";
                $changed[] = "{$bind}['{$key}'] !== {$expected}";
            }
            // DataAccess can also be used without managed state. A supplied ID can itself be null.
            $arity = count($statement->parameterOrder);
            $lines[] = "if (func_num_args() > {$arity} && (" . implode(' || ', $changed) . ')) {';
            $lines[] = "    throw new \\RuntimeException('Entity identifier changed before executing {$methodName}.');";
            $lines[] = '}';
        }
        if ($statement instanceof CompiledDml && $statement->keyInputs !== []) {
            // Compare only active bindings. A field mask can leave an owner's new value unsaved.
            $expected = $context->scope->local('__expectedKeys');
            $key = $context->scope->fresh('__binding');
            $value = $context->scope->fresh('__expectedValue');
            $actual = "{$bind}[{$key}]";
            $cases = [];
            foreach ($convertedKeys as $name => $path) {
                $cases[] = var_export($name, true) . " => {$context->rawKey($path)} ?? null";
            }
            if ($cases !== []) {
                $actual = "(match ({$key}) { " . implode(', ', $cases) . ", default => {$actual} })";
            }
            $declaration .= ", array {$expected} = []";
            $lines[] = "foreach ({$expected} as {$key} => {$value}) {";
            $lines[] = "    if (array_key_exists({$key}, {$bind} ?? []) && {$actual} !== {$value}) {";
            $lines[] = "        throw new \\RuntimeException('Managed key changed before executing {$methodName}.');";
            $lines[] = '    }';
            $lines[] = '}';
        }
        $dialect = '';
        if ($statement instanceof CompiledSelect && $statement->runtimeOptions) {
            $dialect = $this->sql->optionDialect($plan, $context);
            array_push($lines, ...$this->renderSoftDeleteOption($statement, $context, $dialect));
            $options = $this->renderSelectOptions($statement, $context, $dialect);
            if ($options !== [] && $bind !== $context->bind) {
                // A dialect-specific expression can yield null, while options require an array.
                $values = $bind === 'null' ? '[]' : ($plan->alternatives === [] ? $bind : $bind . ' ?? []');
                $lines[] = "{$context->bind} = {$values};";
                $bind = $context->bind;
            }
            array_push($lines, ...$options);
        }
        if ($plan->checkMySqlPolicyQuotes) {
            $check = "\\Archetype\\Sql\\SqlBoundaries::assertMySqlPolicyQuotes({$context->sql}, '{$methodName}');";
            if ($plan->useClientSyntax) {
                $lines[] = "if ({$context->syntax} === 'mysql' || {$context->syntax} === 'portable') {";
                $lines[] = "    {$check}";
                $lines[] = "}";
            } else {
                $lines[] = $check;
            }
        }
        $execution = $statement instanceof CompiledDml && $statement->bulkParam !== null
            ? $this->renderBulkExecution($statement, $context, $bind)
            : $this->renderExecutionLines($statement, $context, $bind, $dialect);
        $body = CodeWriter::fromLines([...$lines, ...$execution], 8);

        return <<<PHP
    public function {$methodName}({$declaration}): {$returnType}
    {
{$body}
    }
PHP;
    }

    /** @return list<string> */
    private function renderSelectOptions(
        CompiledSelect $read,
        ParamContext $context,
        string $dialect,
    ): array {
        $policyScopeParam = $read->options->policyScopeParam;
        if ($read->bindings->modifiers === [] && $policyScopeParam === null) {
            return [];
        }
        $options = array_map(static fn(string $name): string => '$' . $name, $read->bindings->modifiers);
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
            if ($read->sql->useClientSyntax && !$read->sql->requiresClientDialect) {
                $lines[] = "    if ({$context->syntax} === 'portable') {";
                $lines[] = "        \\Archetype\\Sql\\SqlBoundaries::assertPortable({$where}, '{$read->id}');";
                $lines[] = '    }';
            }
            $lines[] = "    {$sql} = \\Archetype\\Sql\\SqlClauses::appendWhereClause({$sql}, {$where}{$dialect});";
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
    private function renderBulkExecution(CompiledDml $statement, ParamContext $context, string $bindExpr): array
    {
        $kind = $statement->kind;
        $bulkParam = $statement->bulkParam;
        $item = $context->scope->local('__bulkItem');
        $total = $context->scope->fresh('__totalRowCount');
        $lastId = $context->scope->fresh('__lastInsertId');
        $result = $context->scope->fresh('__result');
        $lines = ["{$total} = 0;"];
        if ($statement->trackedBulk !== null) {
            $index = $context->scope->local('__position');
            $written = $context->scope->local('__written');
            $lines[] = "{$written} = [];";
        }
        if ($kind === CompiledDml::INSERT) {
            $lines[] = "{$lastId} = null;";
        }
        $arguments = $context->sql;
        $bind = $context->scope->fresh('__bind');
        if ($bindExpr !== 'null') {
            $arguments .= ', ' . $bind;
        }
        if ($statement->trackedBulk !== null) {
            $count = $context->scope->local('__batchSize');
            $loop = ["for ({$index} = 0; {$index} < {$count}; ++{$index}) {"];
        } else {
            $loop = ["foreach (\${$bulkParam} as {$item}) {"];
        }
        if ($bindExpr !== 'null') {
            $loop[] = "    {$bind} = {$bindExpr};";
        }
        if ($statement->trackedBulk !== null) {
            // A thrown call may have reached the server. Binding failures and
            // items after the failed call cannot have changed any rows.
            $loop[] = "    {$written}[{$index}] = true;";
        }
        $loop[] = "    {$result} = {$context->client}->{$kind}({$arguments});";
        if ($statement->trackedBulk !== null) {
            $loop[] = "    if ({$result}['rowCount'] === 0) {";
            $loop[] = "        unset({$written}[{$index}]);";
            $loop[] = "    }";
        }
        $loop[] = "    {$total} += (int)({$result}['rowCount'] ?? 0);";
        if ($kind === CompiledDml::INSERT) {
            $loop[] = "    if (array_key_exists('lastInsertId', {$result}) && {$result}['lastInsertId'] !== null) {";
            $loop[] = "        {$lastId} = (string){$result}['lastInsertId'];";
            $loop[] = "    }";
        }
        $loop[] = "}";
        array_push($lines, ...$this->withQueryInvalidation($statement, $context, $loop));
        if ($kind === CompiledDml::INSERT) {
            $lines[] = "return ['lastInsertId' => {$lastId}, 'rowCount' => {$total}, 'rows' => []];";
        } else {
            $lines[] = "return ['rowCount' => {$total}];";
        }
        return $lines;
    }

    /** @return list<string> */
    private function renderExecutionLines(
        CompiledStatement $statement,
        ParamContext $context,
        string $bindVar,
        string $dialect,
    ): array {
        $lines = [];
        $client = $context->client;
        $sql = $context->sql;
        $bind = $context->bind;
        $plan = $statement->sql;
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
            $label = var_export('select ' . $statement->id, true);
            $lines[] = "{$sql} = \\Archetype\\Codegen\\Runtime\\SqlExecution::appendLock({$client}, {$lock}, {$sql}, {$label}, {$clauses}{$dialect});";
        }
        if ($bindVar === $bind && !($statement instanceof CompiledDml && $statement->captureBindings)) {
            $lines[] = "{$bind} = {$bind} !== [] ? {$bind} : null;";
        }
        if ($statement instanceof CompiledSelect && $plan->lock !== null) {
            $lock = $context->scope->local('__lockScope');
            $rows = $context->scope->fresh('__rows');
            $lines[] = "{$rows} = " . $this->renderClientCall($statement, $context, $bindVar) . ';';
            $lines[] = "{$lock}->assertLock();";
            $lines[] = $statement->options->stream
                ? "return {$lock}->guardLockedRows({$rows});"
                : "return {$rows};";
        } elseif ($statement instanceof CompiledSelect && $statement->queryCache !== null) {
            $cache = $statement->queryCache;
            $region = var_export($cache->region, true);
            $source = var_export($statement->client, true);
            $read = $cache->read ? 'true' : 'false';
            $ttl = $cache->writeTtl ?? 'null';
            if ($bindVar !== $bind) {
                $lines[] = "{$bind} = {$bindVar};";
                $lines[] = "{$bind} = {$bind} !== [] ? {$bind} : null;";
            }
            $lines[] = "return \$this->queryCache()->select({$client}, {$source}, {$sql}, {$bind}, {$region}, read: {$read}, ttl: {$ttl});";
        } else {
            $call = ['return ' . $this->renderClientCall($statement, $context, $bindVar) . ';'];
            array_push($lines, ...($statement instanceof CompiledDml
                ? $this->withQueryInvalidation($statement, $context, $call)
                : $call));
        }
        return $lines;
    }

    private function renderSelectKeyMethod(CompiledDml $statement, SqlPlan $plan): string
    {
        $methodName = GeneratedNames::selectKey($statement->id);
        $parameters = $this->context->parameters($statement);
        $context = new ParamContext(
            $parameters->scope($statement->bindNames), $statement->bindings, $plan->keys,
        );
        [$lines, $bind] = $this->sql->render($statement, $plan, $context);
        $client = var_export($statement->client, true);
        $connection = "\$this->clientRegistry->get({$client})";
        $key = $statement->insert->selectKey;
        if ($key->scope !== null || $key->dialects !== []) {
            $connection = "\\Archetype\\Database\\ReadWriteSplitClient::primaryOf({$connection})";
        }
        array_unshift($lines, "{$context->client} = {$connection};");
        if ($bind === $context->bind) {
            $bind = "{$bind} !== [] ? {$bind} : null";
        }
        $arguments = $bind === 'null' ? $context->sql : "{$context->sql}, {$bind}";
        $lines[] = "return {$context->client}->select({$arguments});";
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
    private function renderCapabilityGuardLines(CompiledStatement $statement, ParamContext $context): array
    {
        $client = $context->client;
        $contextExpr = var_export($statement->kind . ' ' . $statement->id, true);
        $lines = [];

        if ($statement instanceof CompiledSelect && $statement->options->stream) {
            $lines[] = "\\Archetype\\Codegen\\Runtime\\SqlExecution::assertClientFeature({$client}, \\Archetype\\Database\\ProviderCapabilities::FEATURE_STREAM, {$contextExpr});";
        }
        if (!$statement instanceof CompiledDml) {
            return $lines;
        }
        $keyDialects = $statement->insert->selectKey->dialects ?? [];
        if ($keyDialects !== [] && $this->context->mapping->dialect === null) {
            $allowed = PhpLiteral::renderStringList($keyDialects);
            $lines[] = "\\Archetype\\Codegen\\Runtime\\SqlExecution::assertSelectKeyDialect({$client}, {$allowed}, {$contextExpr});";
        }
        if ($statement->bulkParam !== null) {
            $lines[] = "\\Archetype\\Codegen\\Runtime\\SqlExecution::assertClientFeature({$client}, \\Archetype\\Database\\ProviderCapabilities::FEATURE_BULK, {$contextExpr});";
        }
        if ($statement->insert?->upsert !== null) {
            $lines[] = "\\Archetype\\Codegen\\Runtime\\SqlExecution::assertClientFeature({$client}, \\Archetype\\Database\\ProviderCapabilities::FEATURE_UPSERT, {$contextExpr});";
        }
        if ($statement->insert?->returning !== null) {
            $lines[] = "\\Archetype\\Codegen\\Runtime\\SqlExecution::assertClientFeature({$client}, \\Archetype\\Database\\ProviderCapabilities::FEATURE_RETURNING, {$contextExpr});";
        } elseif ($statement->result === DmlResult::LastInsertId) {
            $hint = var_export("insert {$statement->id}, specify returning or selectKey for the key", true);
            $lines[] = "\\Archetype\\Codegen\\Runtime\\SqlExecution::assertClientFeature({$client}, \\Archetype\\Database\\ProviderCapabilities::FEATURE_LAST_INSERT_ID, {$hint});";
        }

        return $lines;
    }

    /** @return string[] */
    private function renderSoftDeleteOption(CompiledSelect $statement, ParamContext $context, string $dialect): array
    {
        $lines = [];
        $softDeleteColumn = $statement->options->softDeleteColumn;
        $withDeletedParam = $statement->options->withDeletedParam;
        if ($softDeleteColumn !== null && $withDeletedParam !== null) {
            $clauseExpr = var_export($softDeleteColumn . ' IS NULL', true);
            $sql = $context->sql;
            $lines[] = "if (\${$withDeletedParam} !== true) {";
            $lines[] = "    {$sql} = \\Archetype\\Sql\\SqlClauses::appendWhereClause({$sql}, {$clauseExpr}{$dialect});";
            $lines[] = "}";
        }
        return $lines;
    }

    /**
     * @param list<string> $execution
     * @return list<string>
     */
    private function withQueryInvalidation(CompiledDml $statement, ParamContext $context, array $execution): array
    {
        $regions = $statement->invalidateQueries;
        if ($regions === null) {
            return $execution;
        }
        $arguments = "{$context->client}->getTransactionManager()";
        if ($regions !== []) {
            $arguments .= ', ' . PhpLiteral::renderStringList($regions);
        }
        $finish = $context->scope->fresh('__finishInvalidation');
        $guard = $statement->bulkParam === null ? '' : "\${$statement->bulkParam} === [] ? null : ";
        $lines = ["{$finish} = {$guard}\$this->queryCache()->beforeWrite({$arguments});", 'try {'];
        foreach ($execution as $line) {
            $lines[] = '    ' . $line;
        }
        // A client can lose the reply after commit. A failed batch may already have committed earlier rows.
        $lines[] = '} finally {';
        $lines[] = "    {$finish}?->__invoke();";
        $lines[] = '}';
        return $lines;
    }

    private function renderResultCacheSupport(): string
    {
        $regions = PhpLiteral::renderStringList($this->context->mapping->cache->queryRegions);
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
