<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Renderer;

use Archetype\Codegen\Generator\CodeWriter;
use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\StatementIr;

final class IdentityMapRenderer
{
    public function __construct(
        private readonly GeneratorContext $context
    ) {}

    /** @return list<string> Resolve the statement's connection once for the whole result. */
    public function renderReadTransaction(StatementIr $statement, string $variable = '$__readTx', int $indent = 0): array
    {
        $client = var_export($statement->getClient(), true);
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

    public function scopeCheck(bool $locked): string
    {
        return $locked ? '$__scope->assertLock();' : '$__scope?->assertCurrent();';
    }

    /** @return list<string> */
    public function renderRegistration(
        ResultMapIr $map,
        string $mapper,
        string $entity,
        string $key,
        int $indent,
        ?string $transaction = '$__readTx',
        bool $locked = false,
    ): array {
        $pad = str_repeat(' ', $indent);
        $type = $this->context->identityTypeLiteral($map);
        $snapshot = $this->context->snapshotMethodName($map);
        // A mapped getter can throw. Never publish a new identity before its snapshot exists.
        $value = "{$mapper}->{$snapshot}({$entity})";
        $checks = [];
        if ($transaction !== null) {
            $checks[] = "{$pad}\$__newSnapshot = {$value};";
            $checks[] = $pad . $this->scopeCheck($locked);
            $value = '$__newSnapshot';
        }
        $transaction ??= 'null';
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
        string $prefix = "''",
    ): array {
        $type = $this->context->identityTypeLiteral($map);
        $snapshot = $this->context->snapshotMethodName($map);
        $hydrate = $this->context->hydrateMethodName($map);
        return [
            "\$__beforeRefresh = {$mapper}->{$snapshot}({$entity});",
            "if ({$mapper}->snapshotStore->get({$type}, {$key}) !== \$__beforeRefresh) {",
            "    throw new \\LogicException('Cannot refresh a locked ' . {$type} . ' with unsaved changes or a missing snapshot.');",
            "}",
            "try {",
            "    {$mapper}->objectConstructor->{$hydrate}({$entity}, \$row, {$prefix});",
            "    \$__afterRefresh = {$mapper}->{$snapshot}({$entity});",
            '    $__scope->assertLock();',
            "} catch (\\Throwable \$__failure) {",
            "    if ({$mapper}->identityStore->get({$type}, {$key}) === {$entity}) {",
            "        {$mapper}->snapshotStore->discard({$type}, {$key});",
            "    }",
            "    {$mapper}->identityStore->discard({$type}, {$key}, {$entity});",
            "    throw \$__failure;",
            "}",
            "if (\$__afterRefresh !== \$__beforeRefresh) {",
            "    if (\$__readTx !== null) {",
            "        {$mapper}->identityStore->discard({$type}, {$key}, {$entity}, \$__readTx);",
            "        {$mapper}->snapshotStore->discard({$type}, {$key}, \$__readTx);",
            "    }",
            "    {$mapper}->snapshotStore->put({$type}, {$key}, \$__afterRefresh);",
            "}",
        ];
    }

    /**
     * @return string[]
     */
    public function render(MapperIr $mapper): array
    {
        $methods = [];
        $targets = $mapper->lookupWriteTargets();
        if ($targets !== []) {
            $methods[] = $this->renderLookupInvalidation($targets);
        }
        foreach ($mapper->getResultMaps() as $resultMap) {
            if ($resultMap->getIdColumns() === []) {
                continue;
            }
            $methods[] = $this->renderAttach($mapper, $resultMap);
            $methods[] = $this->renderMerge($mapper, $resultMap);
        }
        return $methods;
    }

    /**
     * @return string[]
     */
    public function renderInterfaceMethods(MapperIr $mapper): array
    {
        if (!$this->shouldImplementInterface($mapper)) {
            return [];
        }
        return [
            $this->renderInterfaceAttach($mapper),
            $this->renderInterfaceMerge($mapper),
        ];
    }

    public function shouldImplementInterface(MapperIr $mapper): bool
    {
        if ($this->hasStatementName($mapper, 'attach') || $this->hasStatementName($mapper, 'merge')) {
            return false;
        }
        foreach ($mapper->getResultMaps() as $resultMap) {
            if ($resultMap->getIdColumns() !== []) {
                return true;
            }
        }
        return false;
    }

    private function hasStatementName(MapperIr $mapper, string $name): bool
    {
        foreach ($mapper->getStatements() as $statement) {
            if ($statement->getId() === $name) {
                return true;
            }
        }
        return false;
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

    private function renderAttach(MapperIr $mapper, ResultMapIr $resultMap): string
    {
        $entityType = '\\' . ltrim($resultMap->getType(), '\\');
        $method = $this->context->attachMethodName($resultMap);
        $typeLiteral = $this->context->identityTypeLiteral($resultMap);
        $lines = $this->context->renderIdentityKeyLines($mapper, $resultMap, '$entity');
        $lines[] = "if (\$__key === null) {";
        $lines[] = "    throw new \\RuntimeException('Cannot attach entity without id key.');";
        $lines[] = "}";
        $lines[] = "\$__existing = \$this->identityStore->managedForWrite({$typeLiteral}, \$__key, \$entity);";
        $lines[] = "if (\$__existing !== null) {";
        $lines[] = "    if (\$__existing !== \$entity) {";
        $lines[] = "        throw new \\RuntimeException('Identity map already has a different instance.');";
        $lines[] = "    }";
        $lines[] = "    return;";
        $lines[] = "}";
        array_push($lines, ...$this->renderRegistration($resultMap, '$this', '$entity', '$__key', 0, null));

        $body = CodeWriter::fromLines($lines);
        return <<<PHP
    public function {$method}({$entityType} \$entity): void
    {
{$body}
    }
PHP;
    }

    private function renderMerge(MapperIr $mapper, ResultMapIr $resultMap): string
    {
        $entityType = '\\' . ltrim($resultMap->getType(), '\\');
        $method = $this->context->mergeMethodName($resultMap);
        $typeLiteral = $this->context->identityTypeLiteral($resultMap);
        $lines = $this->context->renderIdentityKeyLines($mapper, $resultMap, '$entity');
        $lines[] = "if (\$__key === null) {";
        $lines[] = "    throw new \\RuntimeException('Cannot merge entity without id key.');";
        $lines[] = "}";
        $lines[] = "\$__existing = \$this->identityStore->managedForWrite({$typeLiteral}, \$__key, \$entity);";
        $lines[] = "if (\$__existing !== null) {";
        $lines[] = "    return \$__existing;";
        $lines[] = "}";
        array_push($lines, ...$this->renderRegistration($resultMap, '$this', '$entity', '$__key', 0, null));
        $lines[] = "return \$entity;";

        $body = CodeWriter::fromLines($lines);
        return <<<PHP
    public function {$method}({$entityType} \$entity): {$entityType}
    {
{$body}
    }
PHP;
    }

    private function renderInterfaceAttach(MapperIr $mapper): string
    {
        $lines = [];
        foreach ($mapper->getResultMaps() as $resultMap) {
            if ($resultMap->getIdColumns() === []) {
                continue;
            }
            $entityType = '\\' . ltrim($resultMap->getType(), '\\');
            $method = $this->context->attachMethodName($resultMap);
            $lines[] = "if (\$entity::class === {$entityType}::class) {";
            $lines[] = "    \$this->{$method}(\$entity);";
            $lines[] = "    return;";
            $lines[] = "}";
        }
        $lines[] = "throw new \\RuntimeException('Unsupported entity for attach: ' . \$entity::class);";

        $body = CodeWriter::fromLines($lines);
        return <<<PHP
    public function attach(object \$entity): void
    {
{$body}
    }
PHP;
    }

    private function renderInterfaceMerge(MapperIr $mapper): string
    {
        $lines = [];
        foreach ($mapper->getResultMaps() as $resultMap) {
            if ($resultMap->getIdColumns() === []) {
                continue;
            }
            $entityType = '\\' . ltrim($resultMap->getType(), '\\');
            $method = $this->context->mergeMethodName($resultMap);
            $lines[] = "if (\$entity::class === {$entityType}::class) {";
            $lines[] = "    return \$this->{$method}(\$entity);";
            $lines[] = "}";
        }
        $lines[] = "throw new \\RuntimeException('Unsupported entity for merge: ' . \$entity::class);";

        $body = CodeWriter::fromLines($lines);
        return <<<PHP
    public function merge(object \$entity): object
    {
{$body}
    }
PHP;
    }
}
