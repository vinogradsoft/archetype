<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Renderer;

use Archetype\Codegen\Generator\CodeWriter;
use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Generator\MethodScope;
use Archetype\Codegen\Generator\StatementParameters;
use Archetype\Codegen\Php\GeneratedNames;
use Archetype\Codegen\Planning\CompiledSelect;

/** @internal Generate object hydration, identity lookup and transaction-aware cursor handling. */
final readonly class MappedSelectRenderer
{
    public function __construct(
        private GeneratorContext $context,
        private IdentityMapRenderer $identityMapRenderer,
    ) {}

    public function render(
        CompiledSelect $statement,
        StatementParameters $parameters,
        string $returnDecl,
        string $objectConstructorShort,
    ): string {
        $methodName = $statement->id;
        $signature = $parameters->declaration;
        $args = $parameters->arguments;
        $resultMap = $statement->map ?? throw new \LogicException("Missing result map for '{$methodName}'");
        $relations = $statement->relations;
        $shareRows = $statement->shareRows;
        $builder = $this->context->methods($resultMap)->build;
        $returnAllowsNull = $statement->allowsNull;
        $header = "    public function {$methodName}({$signature}){$returnDecl}\n    {";
        $source = "\$this->dataAccess->{$methodName}({$args})";
        $outer = $parameters->scope();
        // Stream cursors are mapped in a static closure with its own parameters.
        $scope = $statement->options->stream ? new MethodScope() : $outer;
        $identityEnabled = $statement->tracksIdentity;
        $dependencies = ['mapper' => ['self', '$this']];
        $guard = '';
        if ($identityEnabled && $statement->options->stream) {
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
        $depths = $relations->depths ?? [];
        if ($shareRows || $depths !== []) {
            $hydrate = GeneratedNames::relationHydrator($methodName);
            if ($statement->options->stream) {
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
                $renderer = new RelationSelectRenderer($this->context, $this->identityMapRenderer, $scope);
                $header .= "\n        {$data} = {$source};\n";
                $header .= CodeWriter::fromLines($renderer->renderHydrateRows($statement, $data, $items, 8));
                $header .= "\n        return {$items};\n    }";
            }
            // The shared hydrator has no repository arguments. Its parameters are generated here.
            $scope = new MethodScope();
            $txParam = $identityEnabled ? ', ?\\Archetype\\Database\\TransactionExecutor ' . $scope->local('__readTx') : '';
            $depth = '';
            foreach ($depths as $index) {
                $depth .= ', int ' . $scope->local('__depth' . $index) . ' = 0';
            }
            $return = $shareRows ? ': array' : $returnDecl;
            $header .= $relations !== null
                ? "\n\n    private function {$hydrate}(iterable {$scope->local('data')}{$depth}){$return}\n    {"
                : "\n\n    private function {$hydrate}(array {$scope->local('row')}{$txParam}): object\n    {";
        } elseif ($relations !== null || (!$statement->options->stream && $statement->result->isCollection())) {
            $header .= "\n        {$data} = {$source};";
        }
        if ($relations !== null) {
            $renderer = new RelationCodeRenderer($this->context, $this->identityMapRenderer, $scope);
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
        $stream = !$shareRows && $statement->options->stream;
        $refresh = '';
        $isCollection = !$shareRows && $statement->result->isCollection();
        $bindings = $statement->reuseIdentity ? $statement->lookup->bindings : [];
        $register = $readTx = '';
        $locked = $statement->sql->lock !== null;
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
        if ($identityEnabled) {
            $indent = $stream ? 24 : ($isCollection ? 20 : 16);
            $writer = new CodeWriter(baseIndent: $indent);
            $writer->addLines($this->identityMapRenderer->renderExisting(
                $resultMap, $stream ? $mapper : '$this', $existing, $key, $scope, $locked,
            ));
            $refresh = $writer->toString() . "\n";
        }
        $projectionScope = '';
        if (!$identityEnabled && $locked) {
            $client = var_export($statement->client, true);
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
            $properties = $this->identityMapRenderer->readProperties($resultMap, $existing);
            $compatible = '';
            $discriminator = $this->context->mapping->objects->discriminators[$resultMap->getId()] ?? null;
            if ($discriminator !== null) {
                $classes = [];
                foreach ($discriminator->targets as $target) {
                    $classes[] = '\\' . ltrim($target->getType(), '\\') . '::class';
                }
                if ($discriminator->useBase) {
                    $classes[] = '\\' . ltrim($resultMap->getType(), '\\') . '::class';
                }
                $compatible = " && in_array({$existing}::class, [" . implode(', ', $classes) . "], true)";
            }
            $lookup = <<<PHP
        {$lookupKey} = {$keyExprForLookup};
        if ({$lookupKey} !== null) {
            {$existing} = \$this->identityStore->get({$typeLiteral}, {$lookupKey});
            if ({$existing} !== null{$compatible} && \$this->snapshotStore->covers({$existing}, {$properties})) {
                return {$existing};
            }
        }

PHP;
            if ($resultMap->hasCache()) {
                $sourceId = var_export($methodName, true);
                $lookup .= $readTx;
                $readTx = '';
                $cached = $scope->fresh('__cachedRow');
                $registerHit = CodeWriter::fromLines($this->identityMapRenderer->renderRegistration(
                    $resultMap, '$this', $entity, $lookupKey, 16, null,
                ));
                $lookup .= <<<PHP
        if ({$transaction} === null && {$lookupKey} !== null && {$existing} === null) {
            {$cached} = \$this->l2EntityCacheLoadRow({$typeLiteral}, {$lookupKey}, {$sourceId});
            if (is_array({$cached})) {
                {$entity} = \$this->objectConstructor->{$builder}({$cached});
{$registerHit}
                return {$entity};
            }
        }

PHP;
                $store = <<<PHP
        if ({$transaction} === null && {$key} !== null) {
            \$this->l2EntityCacheStoreRow({$typeLiteral}, {$key}, {$sourceId}, {$row});
        }

PHP;
            }
        }
        $readTx .= "        {$readScope} = " . $this->identityMapRenderer->readScope($transaction) . ";\n";
        $read .= $readTx;
        return <<<PHP
{$header}
{$lookup}{$read}        {$key} = {$keyExpr};
        if ({$key} !== null) {
            {$existing} = \$this->identityStore->get({$typeLiteral}, {$key});
            if ({$existing} !== null) {
{$refresh}                return {$existing};
            }
        }
        {$entity} = \$this->objectConstructor->{$builder}({$row});
{$register}
{$store}        return {$entity};
    }
PHP;
    }
}
