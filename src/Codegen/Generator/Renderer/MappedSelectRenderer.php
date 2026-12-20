<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Renderer;

use Archetype\Codegen\Generator\CodeWriter;
use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Generator\MethodScope;
use Archetype\Codegen\Generator\StatementParameters;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Php\GeneratedNames;
use Archetype\Codegen\Planning\MapperReadPlan;
use Archetype\Codegen\Planning\StatementReadPlan;

/** @internal Generate object hydration, identity lookup and transaction-aware cursor handling. */
final readonly class MappedSelectRenderer
{
    public function __construct(
        private GeneratorContext $context,
        private MapperReadPlan $reads,
        private IdentityMapRenderer $identityMapRenderer,
    ) {}

    public function render(
        StatementIr $statement,
        StatementReadPlan $plan,
        StatementParameters $parameters,
        string $returnDecl,
        string $objectConstructorShort,
    ): string {
        $methodName = $statement->getId();
        $signature = $parameters->declaration;
        $args = $parameters->arguments;
        $resultMap = $plan->map ?? throw new \LogicException("Missing result map for '{$methodName}'");
        $relations = $plan->relations;
        $shareRows = $plan->shareRows;
        $builder = $this->context->methods($resultMap)->build;
        $returnType = $statement->getReturnType();
        $returnAllowsNull = $statement->returnAllowsNull();
        if ($returnType === 'void') {
            return <<<PHP
    public function {$methodName}({$signature}){$returnDecl}
    {
        \$this->dataAccess->{$methodName}({$args});
        return;
    }
PHP;
        }
        if (in_array($returnType, ['int', 'float', 'string', 'bool'], true)) {
            throw new \RuntimeException("Unsupported select return type: {$returnType}");
        }
        $header = "    public function {$methodName}({$signature}){$returnDecl}\n    {";
        $source = "\$this->dataAccess->{$methodName}({$args})";
        $outer = $parameters->scope();
        // Stream cursors are mapped in a static closure with its own parameters.
        $scope = $plan->stream ? new MethodScope() : $outer;
        $identityEnabled = $plan->tracksIdentity;
        $dependencies = ['mapper' => ['self', '$this']];
        $guard = '';
        if ($identityEnabled && $plan->stream) {
            // The cursor opens now, but a caller may resume it after a rollback.
            $tx = $outer->local('__readTx');
            $header .= "\n" . CodeWriter::fromLines($this->identityMapRenderer->renderReadTransaction($statement, $tx, 8));
            $dependencies['__scope'] = [
                '?\\Archetype\\Database\\TransactionScope',
                $this->identityMapRenderer->readScope($tx),
            ];
            $guard = "                {$scope->local('__scope')}?->assertCurrent();\n";
        }
        $data = $scope->local('data');
        if ($shareRows) {
            $hydrate = GeneratedNames::relationHydrator($methodName);
            if ($plan->stream) {
                $row = $scope->local('row');
                $mapper = $scope->local('mapper');
                $arguments = $identityEnabled ? "{$row}, {$scope->local('__scope')}?->executor" : $row;
                $loop = <<<PHP
            foreach ({$data} as {$row}) {
{$guard}                yield {$mapper}->{$hydrate}({$arguments});
            }
PHP;
                $header = StreamMethodRenderer::render($scope, $header, $source, $loop, $dependencies);
            } else {
                $items = $scope->fresh('items');
                $renderer = new RelationCodeRenderer($this->context, $this->reads, $this->identityMapRenderer, $scope);
                $header .= "\n        {$data} = {$source};\n";
                $header .= CodeWriter::fromLines($renderer->renderHydrateRows($statement, $data, $items, 8));
                $header .= "\n        return {$items};\n    }";
            }
            // The shared hydrator has no repository arguments. Its parameters are generated here.
            $scope = new MethodScope();
            $txParam = $identityEnabled ? ', ?\\Archetype\\Database\\TransactionExecutor ' . $scope->local('__readTx') : '';
            $header .= $relations !== null
                ? "\n\n    private function {$hydrate}(iterable {$scope->local('data')}): array\n    {"
                : "\n\n    private function {$hydrate}(array {$scope->local('row')}{$txParam}): object\n    {";
        } elseif ($relations !== null || (!$plan->stream && $plan->collection)) {
            $header .= "\n        {$data} = {$source};";
        }
        if ($relations !== null) {
            $renderer = new RelationCodeRenderer($this->context, $this->reads, $this->identityMapRenderer, $scope);
            return $renderer->renderSelectWithRelations($statement, $relations, $header, $shareRows);
        }

        $row = $scope->local('row');
        $items = $scope->local('items');
        $entity = $scope->local('__entity');
        $key = $scope->local('__key');
        $existing = $scope->local('__existing');
        $transaction = $scope->local('__readTx');
        $readScope = $scope->local('__scope');
        $mapper = $scope->local('mapper');
        $idColumns = $resultMap->getIdColumns();
        $keyExpr = $this->context->renderInlineKeyExpr($row, $idColumns, '');
        $typeLiteral = $this->context->identityTypeLiteral($resultMap);
        $stream = !$shareRows && $plan->stream;
        $refresh = '';
        $isCollection = !$shareRows && $plan->collection;
        $bindings = $plan->lookup;
        $register = $readTx = '';
        $locked = $plan->locked;
        if ($identityEnabled) {
            $register = CodeWriter::fromLines($this->identityMapRenderer->renderRegistration(
                $resultMap, $stream ? $mapper : '$this', $entity, $key, $stream ? 16 : ($isCollection ? 12 : 8),
                $scope, $locked,
            ));
            if (!$shareRows && !$stream) {
                $readTx = CodeWriter::fromLines($this->identityMapRenderer->renderReadTransaction($statement, $transaction, 8)) . "\n";
            }
            if ($isCollection) {
                $readTx .= "        {$readScope} = " . $this->identityMapRenderer->readScope($transaction) . ";\n";
            }
        }
        if ($identityEnabled && $locked) {
            $indent = $stream ? 24 : ($isCollection ? 20 : 16);
            $writer = new CodeWriter(baseIndent: $indent);
            $writer->addLines($this->identityMapRenderer->renderLockedRefresh(
                $resultMap, $stream ? $mapper : '$this', $existing, $key, $scope,
            ));
            $refresh = $writer->toString() . "\n";
        }
        $projectionScope = '';
        if (!$identityEnabled && $locked) {
            $client = var_export($statement->getClient(), true);
            $projectionScope = "new \\Archetype\\Database\\TransactionScope(\$this->dataAccess->transactionExecutor({$client}))";
            if (!$stream) {
                $readTx = "        {$readScope} = {$projectionScope};\n";
            }
        }
        if ($stream) {
            if (!$identityEnabled) {
                $inputs = ['constructor' => [$objectConstructorShort, '$this->objectConstructor']];
                $value = "{$scope->local('constructor')}->{$builder}({$row})";
                $beforeYield = '';
                if ($locked) {
                    $inputs['__scope'] = ['\Archetype\Database\TransactionScope', $projectionScope];
                    $beforeYield = "                {$entity} = {$value};\n                {$readScope}->assertLock();\n";
                    $value = $entity;
                }
                $loop = <<<PHP
            foreach ({$data} as {$row}) {
{$beforeYield}                yield {$value};
            }
PHP;
                return StreamMethodRenderer::render($scope, $header, $source, $loop, $inputs);
            }
            $loop = <<<PHP
            {$transaction} = {$readScope}?->executor;
            foreach ({$data} as {$row}) {
{$guard}                {$key} = {$keyExpr};
                if ({$key} !== null) {
                    {$existing} = {$mapper}->identityStore->get({$typeLiteral}, {$key});
                    if ({$existing} !== null) {
{$refresh}                        yield {$existing};
                        continue;
                    }
                }
                {$entity} = {$mapper}->objectConstructor->{$builder}({$row});
{$register}
                yield {$entity};
            }
PHP;
            return StreamMethodRenderer::render($scope, $header, $source, $loop, $dependencies);
        }

        if ($isCollection) {
            if (!$identityEnabled) {
                $check = $locked ? "            {$readScope}->assertLock();\n" : '';
                return <<<PHP
{$header}
{$readTx}        {$items} = [];
        foreach ({$data} as {$row}) {
            {$items}[] = \$this->objectConstructor->{$builder}({$row});
{$check}        }
        return {$items};
    }
PHP;
            }
            return <<<PHP
{$header}
{$readTx}        {$items} = [];
        foreach ({$data} as {$row}) {
            {$key} = {$keyExpr};
            if ({$key} !== null) {
                {$existing} = \$this->identityStore->get({$typeLiteral}, {$key});
                if ({$existing} !== null) {
{$refresh}                    {$items}[] = {$existing};
                    continue;
                }
            }
            {$entity} = \$this->objectConstructor->{$builder}({$row});
{$register}
            {$items}[] = {$entity};
        }
        return {$items};
    }
PHP;
        }
        $read = '';
        if (!$shareRows) {
            $empty = $returnAllowsNull ? 'return null;' : "throw new \\RuntimeException('No rows returned for {$methodName}');";
            $read = <<<PHP
        {$data} = {$source};
        {$row} = {$data}[0] ?? null;
        if ({$row} === null) {
            {$empty}
        }

PHP;
        }
        if (!$identityEnabled) {
            $value = "\$this->objectConstructor->{$builder}({$row})";
            if ($locked) {
                $read .= $readTx . "        {$entity} = {$value};\n        {$readScope}->assertLock();\n";
                $value = $entity;
            }
            return <<<PHP
{$header}
{$read}        return {$value};
    }
PHP;
        }
        $lookup = '';
        $store = '';
        if ($bindings !== []) {
            $parts = array_map(static fn(string $name): string => '$' . $name, array_keys($bindings));
            $lookupKey = $scope->fresh('__lookupKey');
            $keyExprForLookup = $this->context->renderKeyExpr($parts);
            $lookup = <<<PHP
        {$lookupKey} = {$keyExprForLookup};
        if ({$lookupKey} !== null) {
            {$existing} = \$this->identityStore->get({$typeLiteral}, {$lookupKey});
            if ({$existing} !== null) {
                return {$existing};
            }
        }

PHP;
            if ($resultMap->hasCache()) {
                $lookup .= $readTx;
                $readTx = '';
                $cached = $scope->fresh('__cachedRow');
                $registerHit = CodeWriter::fromLines($this->identityMapRenderer->renderRegistration(
                    $resultMap, '$this', $entity, $lookupKey, 16, null,
                ));
                $lookup .= <<<PHP
        if ({$transaction} === null && {$lookupKey} !== null) {
            {$cached} = \$this->l2EntityCacheLoadRow({$typeLiteral}, {$lookupKey});
            if ({$cached} !== null) {
                {$entity} = \$this->objectConstructor->{$builder}({$cached});
{$registerHit}
                return {$entity};
            }
        }

PHP;
                $store = <<<PHP
        if ({$transaction} === null && {$key} !== null) {
            \$this->l2EntityCacheStoreRow({$typeLiteral}, {$key}, {$row});
        }

PHP;
            }
        }
        $readTx .= "        {$readScope} = " . $this->identityMapRenderer->readScope($transaction) . ";\n";
        if ($refresh !== '') {
            $read .= $readTx;
            $readTx = '';
        }
        return <<<PHP
{$header}
{$lookup}{$read}        {$key} = {$keyExpr};
        if ({$key} !== null) {
            {$existing} = \$this->identityStore->get({$typeLiteral}, {$key});
            if ({$existing} !== null) {
{$refresh}                return {$existing};
            }
        }
{$readTx}        {$entity} = \$this->objectConstructor->{$builder}({$row});
{$register}
{$store}        return {$entity};
    }
PHP;
    }
}
