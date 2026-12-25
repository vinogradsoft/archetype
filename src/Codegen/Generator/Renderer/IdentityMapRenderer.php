<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Renderer;

use Archetype\Codegen\Generator\CodeWriter;
use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Generator\MethodScope;
use Archetype\Codegen\Generator\PhpLiteral;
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

    public function readProperties(ResultMapIr $map, string $entity): string
    {
        $objects = $this->context->mapping->objects;
        $mask = static fn(ResultMapIr $target): string => WriteStateRenderer::renderFieldMask($objects->results[$target->getId()]->loaded);
        $base = $mask($map);
        $cases = [];
        foreach ($objects->discriminators[$map->getId()]->targets ?? [] as $target) {
            $type = '\\' . ltrim($target->getType(), '\\');
            $cases[] = "{$type}::class => " . $mask($target);
        }
        return $cases === [] ? $base : "match ({$entity}::class) { " . implode(', ', $cases) . ", default => {$base} }";
    }

    /** @return list<string> */
    public function renderTypeCheck(ResultMapIr $map, string $mapper, string $entity, string $row, string $prefix): array
    {
        if ($map->hasDiscriminator()) {
            $check = $this->context->methods($map)->assertType;
            return ["{$mapper}->objectConstructor->{$check}({$entity}, {$row}, {$prefix});"];
        }
        if ($map->getDiscriminatorRootId() === null) {
            return [];
        }
        $type = '\\' . ltrim($map->getType(), '\\');
        return [
            "if (!{$entity} instanceof {$type}) {",
            "    throw new \\LogicException('Incompatible discriminator type ' . {$entity}::class . ', expected ' . {$type}::class);",
            "}",
        ];
    }

    /** @return list<string> */
    public function renderExisting(
        ResultMapIr $map,
        string $mapper,
        string $entity,
        string $key,
        MethodScope $scope,
        bool $locked,
        string $prefix = "''",
    ): array {
        $row = $scope->local('row');
        $checks = $this->renderTypeCheck($map, $mapper, $entity, $row, $prefix);
        if ($locked) {
            return [...$checks, ...$this->renderLockedRefresh($map, $mapper, $entity, $key, $scope, $prefix)];
        }
        $type = $this->context->identityTypeLiteral($map);
        $properties = $this->readProperties($map, $entity);
        $methods = $this->context->methods($map);
        $reader = $this->snapshotReader($methods->snapshot);
        $extra = $this->initialPropertiesArgument($map, completing: true);
        return [
            ...$checks,
            "if (!{$mapper}->snapshotStore->covers({$entity}, {$properties})) {",
            "    {$mapper}->context->completeRead({$type}, {$key}, {$entity}, {$properties}, {$row}, {$prefix},",
            "        {$mapper}->objectConstructor->{$methods->hydrate}(...), {$reader}, {$scope->local('__scope')}{$extra});",
            "}",
        ];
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
        bool $attached = false,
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
        $properties = $attached ? 'null' : $this->readProperties($map, $entity);
        $extra = $attached ? '' : $this->initialPropertiesArgument($map);
        $reader = $this->snapshotReader($snapshot);
        $projection = "['fields' => {$properties}, 'reader' => {$reader}]";
        return [
            ...$checks,
            $attached
                ? "{$pad}{$mapper}->snapshotStore->setBaseline({$type}, {$key}, {$entity}, {$value});"
                : "{$pad}{$mapper}->snapshotStore->put({$type}, {$key}, {$value}, null, {$transaction});",
            "{$pad}{$mapper}->snapshotStore->recordRead({$entity}, {$projection}{$extra});",
            "{$pad}{$mapper}->identityStore->put({$type}, {$key}, {$entity}, {$transaction});",
        ];
    }

    private function initialPropertiesArgument(ResultMapIr $map, bool $completing = false): string
    {
        $initial = $this->context->mapping->objects->initialProperties($map, $completing);
        return $initial === [] ? '' : ', ' . PhpLiteral::renderStringList($initial);
    }

    private function snapshotReader(string $method): string
    {
        return "[\\{$this->context->symbols->mapper}::class, '{$method}']";
    }

    /** @return list<string> */
    private function renderLockedRefresh(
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
        $ids = WriteStateRenderer::renderFieldMask(array_fill_keys($map->getIdProperties(), true));
        $parts = [];
        foreach ($map->getIdProperties() as $property) {
            $parts[] = $this->access->renderIdentityRead($map, $entity, $property);
        }
        $actual = '\\Archetype\\Mapper\\IdentityKey::encode([' . implode(', ', $parts) . '])';
        $incomplete = isset($this->context->mapping->objects->untrackedRefresh[$map->getId()]);
        $discard = $incomplete ? "{$tx} !== null" : "{$tx} !== null && {$after} !== {$before}";
        return [
            "if ({$actual} !== {$key}) {",
            "    throw new \\LogicException('Managed entity identifier changed for ' . {$entity}::class);",
            "}",
            "{$before} = {$mapper}->{$snapshot}({$entity});",
            "if (!{$mapper}->snapshotStore->matches({$type}, {$key}, {$before}, {$ids})) {",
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
            "{$mapper}->snapshotStore->recordLoaded({$entity}, {$this->readProperties($map, $entity)});",
            "if ({$discard}) {",
            "    {$mapper}->identityStore->discard({$type}, {$key}, {$entity}, {$tx});",
            "    {$mapper}->snapshotStore->discard({$type}, {$key}, {$tx});",
            "}",
            "if ({$after} !== {$before}) {",
            "    {$mapper}->snapshotStore->put({$type}, {$key}, {$after}, array_fill_keys(array_keys({$after}), true));",
            "}",
        ];
    }

    /** @return list<string> */
    public function render(): array
    {
        $methods = [];
        foreach ($this->context->symbols->identityMaps as $map) {
            $methods[] = $this->renderIdentityMethod($map, 'attach');
            $methods[] = $this->renderIdentityMethod($map, 'merge');
        }
        if ($this->context->symbols->attachMerge) {
            $methods[] = $this->renderDispatch('attach');
            $methods[] = $this->renderDispatch('merge');
        }
        return $methods;
    }

    /** @param 'attach'|'merge' $operation */
    private function renderIdentityMethod(ResultMapIr $resultMap, string $operation): string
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
        array_push($lines, ...$this->renderRegistration($resultMap, '$this', '$entity', '$__key', 0, null, attached: true));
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
    private function renderDispatch(string $operation): string
    {
        $returnType = $operation === 'merge' ? 'object' : 'void';
        $lines = [];
        foreach ($this->context->symbols->identityMaps as $resultMap) {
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
