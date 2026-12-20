<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Renderer;

use Archetype\Codegen\Generator\CodeWriter;
use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Generator\MethodScope;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Planning\CompiledSelect;

final class IdentityMapRenderer
{
    public function __construct(
        private readonly GeneratorContext $context,
        private readonly MappedStateRenderer $access,
    ) {}

    /** @return list<string> Resolve the statement's connection once for the whole result. */
    public function renderReadTransaction(CompiledSelect $statement, string $variable, int $indent = 0): array
    {
        $client = var_export($statement->client, true);
        $pad = str_repeat(' ', $indent);
        return [
            "{$pad}{$variable} = \$this->dataAccess->transactionExecutor({$client});",
            "{$pad}if ({$variable}->getLevel() === 0) {",
            "{$pad}    {$variable} = null;",
            "{$pad}}",
        ];
    }

    public function readScope(string $transaction): string
    {
        return "{$transaction} === null ? null : new \\Archetype\\Database\\TransactionScope({$transaction})";
    }

    public function scopeCheck(MethodScope $scope, bool $locked): string
    {
        $guard = $scope->local('__scope');
        return $locked ? "{$guard}->assertLock();" : "{$guard}?->assertCurrent();";
    }

    /** @return list<string> */
    public function renderRegistration(
        ResultMapIr $map,
        string $mapper,
        string $entity,
        string $key,
        int $indent,
        ?MethodScope $scope,
        bool $locked = false,
    ): array {
        $pad = str_repeat(' ', $indent);
        $type = $this->context->identityTypeLiteral($map);
        $snapshot = $this->context->methods($map)->snapshot;
        // A mapped getter can throw. Never publish a new identity before its snapshot exists.
        $value = "{$mapper}->{$snapshot}({$entity})";
        $checks = [];
        if ($scope !== null) {
            $newSnapshot = $scope->local('__newSnapshot');
            $checks[] = "{$pad}{$newSnapshot} = {$value};";
            $checks[] = $pad . $this->scopeCheck($scope, $locked);
            $value = $newSnapshot;
        }
        $transaction = $scope?->local('__readTx') ?? 'null';
        return [
            ...$checks,
            "{$pad}{$mapper}->snapshotStore->put({$type}, {$key}, {$value}, null, {$transaction});",
            "{$pad}{$mapper}->identityStore->put({$type}, {$key}, {$entity}, {$transaction});",
        ];
    }

    /** @return list<string> */
    public function renderLockedRefresh(
        ResultMapIr $map,
        string $mapper,
        string $entity,
        string $key,
        MethodScope $scope,
        string $prefix = "''",
    ): array {
        $type = $this->context->identityTypeLiteral($map);
        $snapshot = $this->context->methods($map)->snapshot;
        $hydrate = $this->context->methods($map)->hydrate;
        $before = $scope->local('__beforeRefresh');
        $after = $scope->local('__afterRefresh');
        $failure = $scope->local('__failure');
        $guard = $scope->local('__scope');
        $tx = $scope->local('__readTx');
        $row = $scope->local('row');
        return [
            "{$before} = {$mapper}->{$snapshot}({$entity});",
            "if ({$mapper}->snapshotStore->get({$type}, {$key}) !== {$before}) {",
            "    throw new \\LogicException('Cannot refresh a locked ' . {$type} . ' with unsaved changes or a missing snapshot.');",
            "}",
            "try {",
            "    {$mapper}->objectConstructor->{$hydrate}({$entity}, {$row}, {$prefix});",
            "    {$after} = {$mapper}->{$snapshot}({$entity});",
            "    {$guard}->assertLock();",
            "} catch (\\Throwable {$failure}) {",
            "    if ({$mapper}->identityStore->get({$type}, {$key}) === {$entity}) {",
            "        {$mapper}->snapshotStore->discard({$type}, {$key});",
            "    }",
            "    {$mapper}->identityStore->discard({$type}, {$key}, {$entity});",
            "    throw {$failure};",
            "}",
            "if ({$after} !== {$before}) {",
            "    if ({$tx} !== null) {",
            "        {$mapper}->identityStore->discard({$type}, {$key}, {$entity}, {$tx});",
            "        {$mapper}->snapshotStore->discard({$type}, {$key}, {$tx});",
            "    }",
            "    {$mapper}->snapshotStore->put({$type}, {$key}, {$after});",
            "}",
        ];
    }

    /**
     * @param array<string, ResultMapIr> $targets
     * @return string[]
     */
    public function render(MapperIr $mapper, array $targets): array
    {
        $methods = [];
        if ($targets !== []) {
            $methods[] = $this->renderLookupInvalidation($targets);
        }
        foreach ($mapper->getResultMaps() as $resultMap) {
            if ($resultMap->getIdColumns() === []) {
                continue;
            }
            $methods[] = $this->renderIdentityMethod($mapper, $resultMap, 'attach');
            $methods[] = $this->renderIdentityMethod($mapper, $resultMap, 'merge');
        }
        return $methods;
    }

    /**
     * @return string[]
     */
    public function renderInterfaceMethods(MapperIr $mapper): array
    {
        if (!$this->context->symbols->attachMerge) {
            return [];
        }
        return [
            $this->renderDispatch($mapper, 'attach'),
            $this->renderDispatch($mapper, 'merge'),
        ];
    }

    /** @param array<string,ResultMapIr> $targets */
    private function renderLookupInvalidation(array $targets): string
    {
        $local = [];
        $regions = [];
        foreach ($targets as $target) {
            $type = $this->context->identityTypeLiteral($target);
            $local[] = "            \$this->identityStore->removeType({$type});";
            $local[] = "            \$this->snapshotStore->removeType({$type});";
            if ($target->hasCache()) {
                $regions[] = "            \$this->l2EntityCacheEvictTypeRegion({$type});";
            }
        }
        $clear = implode("\n", $local);
        $sync = '';
        if ($regions !== []) {
            $evict = implode("\n", $regions);
            $sync = <<<PHP

        \$evict = function (): void {
{$evict}
        };
        if (\$active) {
            \$tx->addAfterCommitCallback(\$evict, synchronize: true);
        } else {
            \$evict();
        }
PHP;
        }
        return <<<PHP
    private function invalidateLookups(\\Archetype\\Database\\TransactionExecutor \$tx): void
    {
        \$clear = function (): void {
{$clear}
        };
        \$clear();
        \$active = \$tx instanceof \\Archetype\\Database\\TransactionHookExecutor && \$tx->getLevel() > 0;
        if (\$active) {
            \$tx->addAfterRollbackCallback(\$clear);
        }{$sync}
    }
PHP;
    }

    /** @param 'attach'|'merge' $operation */
    private function renderIdentityMethod(MapperIr $mapper, ResultMapIr $resultMap, string $operation): string
    {
        $entityType = '\\' . ltrim($resultMap->getType(), '\\');
        $method = $this->context->methods($resultMap)->{$operation};
        $returnType = $operation === 'merge' ? $entityType : 'void';
        $typeLiteral = $this->context->identityTypeLiteral($resultMap);
        $lines = $this->access->renderIdentityKeyLines($resultMap, '$entity');
        $lines[] = 'if ($__key === null) {';
        $lines[] = "    throw new \\RuntimeException('Cannot {$operation} entity without id key.');";
        $lines[] = '}';
        $lines[] = "\$__existing = \$this->identityStore->managedForWrite({$typeLiteral}, \$__key, \$entity);";
        $lines[] = 'if ($__existing !== null) {';
        if ($operation === 'merge') {
            $lines[] = '    return $__existing;';
        } else {
            $lines[] = '    if ($__existing !== $entity) {';
            $lines[] = "        throw new \\RuntimeException('Identity map already has a different instance.');";
            $lines[] = '    }';
            $lines[] = '    return;';
        }
        $lines[] = '}';
        array_push($lines, ...$this->renderRegistration($resultMap, '$this', '$entity', '$__key', 0, null));
        if ($operation === 'merge') {
            $lines[] = 'return $entity;';
        }

        $body = CodeWriter::fromLines($lines, baseIndent: 8);
        return <<<PHP
    public function {$method}({$entityType} \$entity): {$returnType}
    {
{$body}
    }
PHP;
    }

    /** @param 'attach'|'merge' $operation */
    private function renderDispatch(MapperIr $mapper, string $operation): string
    {
        $returnType = $operation === 'merge' ? 'object' : 'void';
        $lines = [];
        foreach ($mapper->getResultMaps() as $resultMap) {
            if ($resultMap->getIdColumns() === []) {
                continue;
            }
            $entityType = '\\' . ltrim($resultMap->getType(), '\\');
            $method = $this->context->methods($resultMap)->{$operation};
            $lines[] = "if (\$entity::class === {$entityType}::class) {";
            if ($operation === 'merge') {
                $lines[] = "    return \$this->{$method}(\$entity);";
            } else {
                $lines[] = "    \$this->{$method}(\$entity);";
                $lines[] = '    return;';
            }
            $lines[] = '}';
        }
        $lines[] = "throw new \\RuntimeException('Unsupported entity for {$operation}: ' . \$entity::class);";

        $body = CodeWriter::fromLines($lines, baseIndent: 8);
        return <<<PHP
    public function {$operation}(object \$entity): {$returnType}
    {
{$body}
    }
PHP;
    }
}
