<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Renderer;

use Archetype\Codegen\Generator\CodeWriter;
use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Generator\L2CollectionCachePlanner;
use Archetype\Codegen\Generator\Planner\CurrentKeyPlan;
use Archetype\Codegen\Generator\Planner\BatchEmissionPath;
use Archetype\Codegen\Generator\Planner\CollectionCacheMutationPlanner;
use Archetype\Codegen\Generator\Planner\LookupOldKeyPlan;
use Archetype\Codegen\Generator\Planner\RelationMutationEmissionPath;
use Archetype\Codegen\Generator\Planner\WhereOldKeyPlan;
use Archetype\Codegen\Generator\Planner\CrudCurrentKeyPlan;
use Archetype\Codegen\Generator\Planner\CrudCurrentKeySourceKind;
use Archetype\Codegen\Generator\Planner\CrudEmissionPath;
use Archetype\Codegen\Generator\Planner\CrudResolutionAvailability;
use Archetype\Codegen\Generator\Planner\CrudSide;
use Archetype\Codegen\Generator\Planner\CurrentKeyMode;
use Archetype\Codegen\Generator\Planner\RelationPlan;
use Archetype\Codegen\Generator\Planner\WriteGraphPlan;
use Archetype\Codegen\Generator\Planner\WriteMapColumnPlanner;
use Archetype\Codegen\Generator\ResultMapTokenPropertyResolver;
use Archetype\Codegen\Generator\WriteMapPropertyMatcher;
use Archetype\Codegen\Ir\EmbeddableMapIr;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Ir\WriteMapIr;

/**
 * @phpstan-import-type RelationMutation from L2CollectionCachePlanner
 */
final class MapperMethodRenderer
{
    private int $embeddableCounter = 0;

    public function __construct(
        private readonly GeneratorContext $context,
        private readonly RelationCodeRenderer $relationRenderer,
        private readonly CollectionCacheMutationPlanner $mutationPlanner,
        private readonly L2CollectionCachePlanner $collectionCachePlanner,
        private readonly L2CacheSyncRenderer $l2CacheSyncRenderer,
        private readonly IdentityMapRenderer $identityMapRenderer,
    ) {}

    public function render(
        StatementIr $statement,
        MapperIr $mapper,
        ?RelationPlan $relations,
        string $objectConstructorShort,
        bool $shareRows,
        WriteGraphPlan $graph,
    ): string {
        $this->embeddableCounter = 0;
        $methodName = $statement->getId();
        $params = $statement->getParamOrder();
        $method = $this->context->getInterfaceMethod($mapper, $methodName);
        $signature = $method ? $this->context->renderReflectionSignature($method) : $this->context->renderParamSignature($params);
        $args = $method ? $this->context->renderArgsListFromReflection($method) : $this->context->renderArgsList($params);

        $returnDecl = $this->context->renderReturnDecl($statement);
        if ($statement->getKind() === StatementIr::KIND_SELECT) {
            $resultMapId = $statement->getResultMapId();
            if ($resultMapId === null) {
                return $this->renderSelectScalarMethod($statement, $signature, $args, $returnDecl);
            }
            $resultMap = $mapper->getResultMap($resultMapId);
            if ($resultMap === null) {
                throw new \RuntimeException("Unknown resultMap id: {$resultMapId}");
            }
            $builder = $this->context->buildMethodName($resultMap);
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
            $identityEnabled = $mapper->tracksIdentity($statement);
            $dependencies = ['mapper' => ['self', '$this']];
            $guard = '';
            if ($identityEnabled && $statement->isStream()) {
                // The cursor opens now, but a caller may resume it after a rollback.
                $tx = $this->localVariable($statement, '__readTx');
                $header .= "\n" . CodeWriter::fromLines($this->identityMapRenderer->renderReadTransaction($statement, $tx, 8));
                $dependencies['__scope'] = [
                    '?\\Archetype\\Database\\TransactionScope',
                    $this->identityMapRenderer->readScope($tx),
                ];
                $guard = "                \$__scope?->assertCurrent();\n";
            }
            if ($shareRows) {
                $hydrate = $this->context->relationHydrator($methodName);
                $txParam = $identityEnabled ? ', ?\\Archetype\\Database\\TransactionExecutor $__readTx' : '';
                if ($statement->isStream()) {
                    $args = $identityEnabled ? '$row, $__scope?->executor' : '$row';
                    $loop = <<<PHP
            foreach (\$data as \$row) {
{$guard}                yield \$mapper->{$hydrate}({$args});
            }
PHP;
                    $header = $this->renderStreamMethod($header, $source, $loop, $dependencies);
                } else {
                    $header .= "\n        \$data = {$source};\n";
                    $header .= CodeWriter::fromLines($this->relationRenderer->renderHydrateRows($statement, '$data', '$items', 8));
                    $header .= "\n        return \$items;\n    }";
                }
                $header .= $relations !== null
                    ? "\n\n    private function {$hydrate}(iterable \$data): array\n    {"
                    : "\n\n    private function {$hydrate}(array \$row{$txParam}): object\n    {";
            } elseif ($relations !== null || (!$statement->isStream() && in_array($returnType, ['array', 'iterable'], true))) {
                $header .= "\n        \$data = {$source};";
            }
            if ($relations !== null) {
                return $this->relationRenderer->renderSelectWithRelations(
                    $statement,
                    $relations,
                    $header,
                    $shareRows,
                );
            }
            $idColumns = $resultMap->getIdColumns();
            $keyExpr = $this->context->renderInlineKeyExpr('$row', $idColumns, '');
            $typeLiteral = $this->context->identityTypeLiteral($resultMap);
            $stream = !$shareRows && $statement->isStream();
            $refresh = '';
            $isCollection = !$shareRows && in_array($returnType, ['array', 'iterable'], true);
            $bindings = $shareRows ? [] : $statement->getPrimaryKeyBindings();
            // A lookup runs before the SQL call, while all arguments are still live.
            $transaction = $bindings === [] ? '$__readTx' : $this->localVariable($statement, '__readTx');
            $register = $readTx = '';
            $locked = $statement->getLockMode() !== null;
            if ($identityEnabled) {
                $register = CodeWriter::fromLines($this->identityMapRenderer->renderRegistration(
                    $resultMap, $stream ? '$mapper' : '$this', '$__entity', '$__key', $stream ? 16 : ($isCollection ? 12 : 8),
                    $transaction, $locked,
                ));
                if (!$shareRows && !$stream) {
                    $readTx = CodeWriter::fromLines($this->identityMapRenderer->renderReadTransaction($statement, $transaction, 8)) . "\n";
                }
                if ($isCollection) {
                    $readTx .= '        $__scope = ' . $this->identityMapRenderer->readScope($transaction) . ";\n";
                }
            }
            if ($identityEnabled && $locked) {
                $indent = $stream ? 24 : ($isCollection ? 20 : 16);
                $writer = new CodeWriter(baseIndent: $indent);
                $writer->addLines($this->identityMapRenderer->renderLockedRefresh(
                    $resultMap, $stream ? '$mapper' : '$this', '$__existing', '$__key',
                ));
                $refresh = $writer->toString() . "\n";
            }
            $projectionScope = '';
            if (!$identityEnabled && $locked) {
                $client = var_export($statement->getClient(), true);
                $projectionScope = "new \\Archetype\\Database\\TransactionScope(\$this->dataAccess->transactionExecutor({$client}))";
                if (!$stream) {
                    $readTx = "        \$__scope = {$projectionScope};\n";
                }
            }
            if ($stream) {
                if (!$identityEnabled) {
                    $inputs = ['constructor' => [$objectConstructorShort, '$this->objectConstructor']];
                    $value = "\$constructor->{$builder}(\$row)";
                    $beforeYield = '';
                    if ($locked) {
                        $inputs['__scope'] = ['\Archetype\Database\TransactionScope', $projectionScope];
                        $beforeYield = "                \$__entity = {$value};\n                \$__scope->assertLock();\n";
                        $value = '$__entity';
                    }
                    $loop = <<<PHP
            foreach (\$data as \$row) {
{$beforeYield}                yield {$value};
            }
PHP;
                    return $this->renderStreamMethod($header, $source, $loop, $inputs);
                }
                $loop = <<<PHP
            \$__readTx = \$__scope?->executor;
            foreach (\$data as \$row) {
{$guard}                \$__key = {$keyExpr};
                if (\$__key !== null) {
                    \$__existing = \$mapper->identityStore->get({$typeLiteral}, \$__key);
                    if (\$__existing !== null) {
{$refresh}                        yield \$__existing;
                        continue;
                    }
                }
                \$__entity = \$mapper->objectConstructor->{$builder}(\$row);
{$register}
                yield \$__entity;
            }
PHP;
                return $this->renderStreamMethod($header, $source, $loop, $dependencies);
            }

            if ($isCollection) {
                if (!$identityEnabled) {
                    $check = $locked ? "            \$__scope->assertLock();\n" : '';
                    return <<<PHP
{$header}
{$readTx}        \$items = [];
        foreach (\$data as \$row) {
            \$items[] = \$this->objectConstructor->{$builder}(\$row);
{$check}        }
        return \$items;
    }
PHP;
                }
                return <<<PHP
{$header}
{$readTx}        \$items = [];
        foreach (\$data as \$row) {
            \$__key = {$keyExpr};
            if (\$__key !== null) {
                \$__existing = \$this->identityStore->get({$typeLiteral}, \$__key);
                if (\$__existing !== null) {
{$refresh}                    \$items[] = \$__existing;
                    continue;
                }
            }
            \$__entity = \$this->objectConstructor->{$builder}(\$row);
{$register}
            \$items[] = \$__entity;
        }
        return \$items;
    }
PHP;
            }
            $read = '';
            if (!$shareRows) {
                $empty = $returnAllowsNull ? 'return null;' : "throw new \\RuntimeException('No rows returned for {$methodName}');";
                $read = <<<PHP
        \$data = {$source};
        \$row = \$data[0] ?? null;
        if (\$row === null) {
            {$empty}
        }

PHP;
            }
            if (!$identityEnabled) {
                $value = "\$this->objectConstructor->{$builder}(\$row)";
                if ($locked) {
                    $read .= $readTx . "        \$__entity = {$value};\n        \$__scope->assertLock();\n";
                    $value = '$__entity';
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
                $key = $this->localVariable($statement, '__lookupKey');
                $existing = $this->localVariable($statement, '__existing');
                $keyExprForLookup = $this->context->renderKeyExpr($parts);
                $lookup = <<<PHP
        {$key} = {$keyExprForLookup};
        if ({$key} !== null) {
            {$existing} = \$this->identityStore->get({$typeLiteral}, {$key});
            if ({$existing} !== null) {
                return {$existing};
            }
        }

PHP;
                if ($resultMap->hasCache()) {
                    $lookup .= $readTx;
                    $readTx = '';
                    $cached = $this->localVariable($statement, '__cachedRow');
                    $registerHit = CodeWriter::fromLines($this->identityMapRenderer->renderRegistration(
                        $resultMap, '$this', '$__entity', $key, 16, null,
                    ));
                    $lookup .= <<<PHP
        if ({$transaction} === null && {$key} !== null) {
            {$cached} = \$this->l2EntityCacheLoadRow({$typeLiteral}, {$key});
            if ({$cached} !== null) {
                \$__entity = \$this->objectConstructor->{$builder}({$cached});
{$registerHit}
                return \$__entity;
            }
        }

PHP;
                    $store = <<<PHP
        if ({$transaction} === null && \$__key !== null) {
            \$this->l2EntityCacheStoreRow({$typeLiteral}, \$__key, \$row);
        }

PHP;
                }
            }
            $readTx .= '        $__scope = ' . $this->identityMapRenderer->readScope($transaction) . ";\n";
            if ($refresh !== '') {
                $read .= $readTx;
                $readTx = '';
            }
            return <<<PHP
{$header}
{$lookup}{$read}        \$__key = {$keyExpr};
        if (\$__key !== null) {
            \$__existing = \$this->identityStore->get({$typeLiteral}, \$__key);
            if (\$__existing !== null) {
{$refresh}                return \$__existing;
            }
        }
{$readTx}        \$__entity = \$this->objectConstructor->{$builder}(\$row);
{$register}
{$store}        return \$__entity;
    }
PHP;
        }

        $body = $this->renderDmlBody($mapper, $statement, $args);
        if ($graph->invalidatesLookups) {
            $inner = '';
            $helper = $graph->dmlHelpers[$methodName] ?? null;
            if ($helper !== null) {
                $inner = <<<PHP


    private function {$helper}({$signature}){$returnDecl}
    {
{$body}
    }
PHP;
                $return = $statement->getReturnType() === 'void' ? '' : 'return ';
                $body = "        {$return}\$this->{$helper}({$args});";
            }
            $tx = $this->localVariable($statement, '__tx');
            $client = var_export($statement->getClient(), true);
            $body = '    ' . str_replace("\n", "\n    ", $body);
            return <<<PHP
    public function {$methodName}({$signature}){$returnDecl}
    {
        {$tx} = \$this->dataAccess->transactionExecutor({$client});
        if ({$tx}->getLevel() > 0 && !{$tx} instanceof \\Archetype\\Database\\TransactionHookExecutor) {
            throw new \\LogicException('Direct writes with primary key lookup require transaction hooks.');
        }
        try {
{$body}
        } finally {
            \$this->invalidateLookups({$tx});
        }
    }{$inner}
PHP;
        }
        return <<<PHP
    public function {$methodName}({$signature}){$returnDecl}
    {
{$body}
    }
PHP;
    }

    /**
     * Execute the query immediately. A bound closure or use() would retain the mapper or
     * cursor after exhaustion. Move arguments to locals before mapping so that exceptions
     * with zend.exception_ignore_args=0 cannot keep these resources in the stack trace.
     *
     * @param array<string, array{string, string}> $dependencies Local name to [type, expression].
     */
    private function renderStreamMethod(
        string $header,
        string $source,
        string $loop,
        array $dependencies = [],
    ): string {
        $inputs = ['data' => ['iterable', $source]] + $dependencies;
        $parameters = $arguments = $slots = [];
        $locals = new CodeWriter(baseIndent: 12);
        foreach ($inputs as $local => [$type, $expression]) {
            $slot = '$' . $local . 'Arg';
            $parameters[] = $type . ' ' . $slot;
            $arguments[] = $expression;
            $slots[] = $slot;
            $locals->line("\${$local} = {$slot};");
        }
        $locals->line('unset(' . implode(', ', $slots) . ');');
        $setup = $locals->toString();
        $params = implode(', ', $parameters);
        $values = implode(', ', $arguments);
        return <<<PHP
{$header}
        return (static function ({$params}): iterable {
{$setup}
{$loop}
        })({$values});
    }
PHP;
    }

    private function renderSelectScalarMethod(
        StatementIr $statement,
        string $signature,
        string $args,
        string $returnDecl
    ): string {
        $methodName = $statement->getId();
        $returnType = $statement->getReturnType() ?? 'mixed';
        $returnAllowsNull = $statement->returnAllowsNull();
        $resultType = $statement->getSelectResultType() ?? 'mixed';
        $isStream = $statement->isStream();
        $castExpr = $this->context->renderScalarCastExpr('$value', $resultType);

        if ($returnType === 'void') {
            return <<<PHP
    public function {$methodName}({$signature}){$returnDecl}
    {
        \$this->dataAccess->{$methodName}({$args});
        return;
    }
PHP;
        }

        if ($isStream) {
            $nullValueBlock = $returnAllowsNull
                ? "                if (\$value === null) {\n                    yield null;\n                    continue;\n                }"
                : "                if (\$value === null) {\n                    throw new \\RuntimeException('Null value returned for {$methodName}');\n                }";
            $loop = <<<PHP
            foreach (\$data as \$value) {
{$nullValueBlock}
                yield {$castExpr};
            }
PHP;
            return $this->renderStreamMethod(
                "    public function {$methodName}({$signature}){$returnDecl}\n    {",
                "\$this->dataAccess->{$methodName}({$args})",
                $loop,
            );
        }

        $isCollection = $returnType === 'array' || $returnType === 'iterable';
        if ($resultType === 'array' && $returnType === 'mixed') {
            $isCollection = true;
        }
        if ($isCollection) {
            if ($resultType === 'array') {
                return <<<PHP
    public function {$methodName}({$signature}){$returnDecl}
    {
        return \$this->dataAccess->{$methodName}({$args});
    }
PHP;
            }
            return <<<PHP
    public function {$methodName}({$signature}){$returnDecl}
    {
        \$data = \$this->dataAccess->{$methodName}({$args});
        \$items = [];
        foreach (\$data as \$row) {
            \$value = is_array(\$row) ? reset(\$row) : \$row;
            if (\$value === null) {
                \$items[] = null;
                continue;
            }
            \$items[] = {$castExpr};
        }
        return \$items;
    }
PHP;
        }

        $nullBlock = $returnAllowsNull
            ? "        if (\$row === null) {\n            return null;\n        }"
            : "        if (\$row === null) {\n            throw new \\RuntimeException('No rows returned for {$methodName}');\n        }";

        if ($resultType === 'array') {
            return <<<PHP
    public function {$methodName}({$signature}){$returnDecl}
    {
        \$data = \$this->dataAccess->{$methodName}({$args});
        \$row = \$data[0] ?? null;
{$nullBlock}
        return \$row;
    }
PHP;
        }

        $nullValueBlock = $returnAllowsNull
            ? "        if (\$value === null) {\n            return null;\n        }"
            : "        if (\$value === null) {\n            throw new \\RuntimeException('Null value returned for {$methodName}');\n        }";

        return <<<PHP
    public function {$methodName}({$signature}){$returnDecl}
    {
        \$data = \$this->dataAccess->{$methodName}({$args});
        \$row = \$data[0] ?? null;
{$nullBlock}
        \$value = is_array(\$row) ? reset(\$row) : \$row;
{$nullValueBlock}
        return {$castExpr};
    }
PHP;
    }

    private function localVariable(StatementIr $statement, string $name): string
    {
        $parameters = $statement->getParamOrder();
        while (in_array($name, $parameters, true)) {
            $name = '_' . $name;
        }
        return '$' . $name;
    }

    private function renderDmlBody(
        MapperIr $mapper,
        StatementIr $statement,
        string $args,
    ): string {
        $type = $statement->getReturnType() ?? 'mixed';
        $result = $this->localVariable($statement, 'result');
        $returning = $statement->getReturning();
        [$before, $after] = $this->renderCollectionCacheSyncMutationParts($statement, $mapper);
        $writer = new CodeWriter(baseIndent: 8);
        $parameter = $statement->getSelectKey()?->getKeyFromParam();
        $provided = $parameter === null ? null : $this->renderScalarKey($writer, $statement, '$' . $parameter);
        $writer->addLines($before);
        $assign = $type === 'void' && $returning === null ? '' : "{$result} = ";
        $writer->line("{$assign}\$this->dataAccess->{$statement->getId()}({$args});");
        $writer->addLines($after);

        if ($returning === '*') {
            $this->renderReturningRows($writer, $mapper, $statement, $result);
        } elseif ($returning !== null || $statement->getSelectKey() !== null || $statement->requiresLastInsertId()) {
            $this->renderInsertKey($writer, $mapper, $statement, $args, $result, $provided);
        } elseif ($type === 'void') {
            $writer->line('return;');
        } elseif ($type === 'mixed') {
            $writer->line("return {$result};");
        } elseif ($type === 'bool') {
            $writer->line("return {$result}['rowCount'] > 0;");
        } else {
            $writer->line("return {$result}['rowCount'];");
        }
        return $writer->toString();
    }

    private function renderReturningRows(
        CodeWriter $writer,
        MapperIr $mapper,
        StatementIr $statement,
        string $result,
    ): void {
        $type = $statement->getReturnType();
        $mapId = $statement->getResultMapId();
        $map = $mapId === null ? null : $mapper->getResultMap($mapId);
        $rows = $this->localVariable($statement, 'rows');
        $row = $this->localVariable($statement, 'row');
        $writer->line("{$rows} = {$result}['rows'];");

        if ($type === 'iterable' || ($map !== null && $type === 'array')) {
            if ($map === null) {
                $writer->line("return {$rows};");
                return;
            }
            $items = $this->localVariable($statement, 'items');
            $builder = $this->context->buildMethodName($map);
            $writer->line("{$items} = [];");
            $writer->line("foreach ({$rows} as {$row}) {");
            $writer->line("    {$items}[] = \$this->objectConstructor->{$builder}({$row});");
            $writer->line('}');
            $writer->line("return {$items};");
            return;
        }

        $writer->line("{$row} = {$rows}[0] ?? null;");
        $writer->line("if ({$row} === null) {");
        $writer->line($statement->returnAllowsNull()
            ? '    return null;'
            : "    throw new \\RuntimeException('No rows returned for {$statement->getId()}');");
        $writer->line('}');
        $target = $statement->getAssignToParam();
        if ($map === null) {
            $writer->line("return {$row};");
        } elseif ($target === null) {
            $builder = $this->context->buildMethodName($map);
            $writer->line("return \$this->objectConstructor->{$builder}({$row});");
        } else {
            $hydrator = $this->context->hydrateMethodName($map);
            foreach ($map->getIdProperties() as $property) {
                $writer->addLines($this->context->renderKeyAssignment(
                    $mapper, $statement, $map->getType(), '$' . $target, $property, null, $map
                ));
            }
            $writer->line("\$this->objectConstructor->{$hydrator}(\${$target}, {$row});");
            $writer->line($type === 'void' ? 'return;' : "return \${$target};");
        }
    }

    private function renderInsertKey(
        CodeWriter $writer,
        MapperIr $mapper,
        StatementIr $statement,
        string $args,
        string $result,
        ?string $provided,
    ): void {
        $key = $statement->getSelectKey();
        $value = $provided;
        if ($statement->getReturning() !== null) {
            $row = $this->localVariable($statement, 'row');
            $writer->line("{$row} = {$result}['rows'][0] ?? null;");
            $value = $this->renderScalarKey($writer, $statement, "{$row} === null ? null : reset({$row})");
        } elseif ($provided !== null || ($key !== null && $key->getSql() !== '')) {
            // An ignored insert must never pick up a key from an earlier row.
            $writer->line("if ({$result}['rowCount'] === 0) {");
            $writer->line('    ' . $this->missingKeyAction($statement));
            $writer->line('}');
            if ($provided === null) {
                $row = $this->localVariable($statement, 'row');
                $query = $this->context->selectKeyMethodName($statement->getId());
                $writer->line("{$row} = \$this->dataAccess->{$query}({$args})[0] ?? null;");
                $value = $this->renderScalarKey($writer, $statement, "{$row} === null ? null : reset({$row})");
            }
        } else {
            $value = $this->renderScalarKey($writer, $statement, "{$result}['lastInsertId']");
        }
        $target = $key?->getKeyParam();
        $property = $key?->getKeyProperty();
        if ($target !== null && $property !== null) {
            $writer->addLines($this->context->renderKeyAssignment(
                $mapper, $statement, $key->getKeyParamType(), '$' . $target, $property, $value
            ));
        }
        $writer->line("return {$value};");
    }

    private function missingKeyAction(StatementIr $statement): string
    {
        return $statement->returnAllowsNull()
            ? 'return null;'
            : "throw new \\RuntimeException('No key returned for {$statement->getId()}');";
    }

    private function renderScalarKey(CodeWriter $writer, StatementIr $statement, string $source): string
    {
        $value = $this->localVariable($statement, 'value');
        $writer->line("{$value} = {$source};");
        $writer->line("if ({$value} === null) {");
        $writer->line('    ' . $this->missingKeyAction($statement));
        $writer->line('}');
        $type = $statement->getSelectKey()?->getResultType() ?? $statement->getReturnType();
        if ($type !== 'int' && $type !== 'string') {
            return $value;
        }
        // A scalar SQL result must round-trip, including the driver's zero sentinel.
        // IdentityKey treats integer zero as an unassigned entity ID later in the graph.
        $cast = $this->localVariable($statement, 'cast');
        $writer->line("{$cast} = ({$type}){$value};");
        $writer->line("if ((string){$cast} !== (string){$value}) {");
        $writer->line("    throw new \\UnexpectedValueException('Conversion changes identity for {$statement->getId()}');");
        $writer->line('}');
        return $cast;
    }

    /**
     * @return array{0:string[],1:string[]}
     */
    private function renderCollectionCacheSyncMutationParts(StatementIr $statement, MapperIr $mapper): array
    {
        [$ownerSetup, $ownerAction, $ownerCaptureVars] = $this->renderOwnerCrudCollectionCacheActions(
            $statement,
            $mapper
        );
        [$relationSetup, $relationAction, $relationCaptureVars] = $this->renderRelationMutationCollectionCacheActions(
            $statement,
            $mapper
        );
        [$targetSetup, $targetAction, $targetCaptureVars] = $this->renderTargetCrudCollectionCacheActions(
            $statement,
            $mapper
        );

        $setup = array_merge($ownerSetup, $relationSetup, $targetSetup);
        $action = array_merge($ownerAction, $relationAction, $targetAction);
        $captureVars = array_merge($ownerCaptureVars, $relationCaptureVars, $targetCaptureVars);

        if ($action === []) {
            return [[], []];
        }

        $captureVars = array_values(array_unique($captureVars));

        return [
            $setup,
            $this->l2CacheSyncRenderer->renderSyncAction([], $action, $captureVars, $statement->getClient()),
        ];
    }

    /**
     * @return array{0:string[],1:string[],2:string[]}
     */
    private function renderOwnerCrudCollectionCacheActions(StatementIr $statement, MapperIr $mapper): array
    {
        $configs = $this->collectionCachePlanner->buildOwnerCrudRelationConfigsByStatementId($mapper)[$statement->getId()] ?? [];
        if ($configs === []) {
            return [[], [], []];
        }

        $setup = [];
        $action = [];
        $captureVars = [];
        $counter = 1500;

        foreach ($configs as $config) {
            $counter++;
            $relationId = $config['relationId'];
            $relationIdLiteral = var_export($relationId, true);
            $ownerMapId = $config['ownerMapId'];
            $ownerMap = $mapper->getResultMap($ownerMapId);
            if ($ownerMap === null) {
                throw new \RuntimeException("Unknown owner resultMap id: {$ownerMapId}");
            }

            $paramOrder = $config['paramOrder'];
            $paramColumns = $config['paramColumns'];
            $ownerProperties = $config['ownerProperties'];
            $ownerLookup = $config['ownerLookup'];
            if ($paramOrder === [] || !is_array($ownerProperties) || count($paramColumns) !== count($paramOrder)) {
                $this->failCollectionCacheMutation($relationId, 'owner CRUD relation config');
            }

            // --- Resolution phase ---
            $currentKeyPlan = $this->mutationPlanner->planCrudOwnerCurrentKey(
                $mapper, $statement, $ownerMap, $paramOrder, $ownerProperties,
            );
            $currentResolved = $currentKeyPlan !== null
                ? $this->resolveCrudCurrentArgVars($currentKeyPlan, $mapper, $ownerMap, '$__colCacheOwnerArg', $counter)
                : null;
            $snapshotResolved = $this->resolveResultMapSnapshotVar($mapper, $statement, $ownerMap, $counter);
            $snapshotVar = null;
            $oldResolved = null;
            $whereOldResolved = null;
            $lookupOldResolved = null;
            if ($snapshotResolved !== null) {
                [$snapshotSetup, $snapshotVar, $snapshotCaptureVars] = $snapshotResolved;
                $setup = array_merge($setup, $snapshotSetup);
                $captureVars = array_merge($captureVars, $snapshotCaptureVars);
                $oldResolved = $this->resolveCollectionCacheSnapshotArgVars(
                    $paramOrder, $ownerProperties, $paramColumns, $snapshotVar,
                    '$__colCacheOwnerOldArg', $counter
                );
            }
            $kind = $statement->getKind();
            if (in_array($kind, [StatementIr::KIND_UPDATE, StatementIr::KIND_DELETE], true)) {
                $whereOldKeyPlan = $this->mutationPlanner->planCrudWhereOldRecovery(
                    $mapper, $statement, $ownerMap, $paramOrder, $paramColumns, $ownerProperties,
                );
                $whereOldResolved = $whereOldKeyPlan !== null
                    ? $this->resolveCrudWhereOldArgVars($whereOldKeyPlan, $mapper, $statement, $ownerMap, '$__colCacheOwnerWhereArg', $counter)
                    : null;

                $lookupKeyPlan = $this->mutationPlanner->planLookupOldRecovery(
                    $mapper, $statement, $ownerMap, $paramOrder, $paramColumns, $ownerProperties, $ownerLookup,
                );
                $lookupOldResolved = $lookupKeyPlan !== null
                    ? $this->resolveLookupOldArgVarsFromPlan($lookupKeyPlan, $mapper, $statement, $ownerMap, $paramOrder, '$__colCacheOwnerLookupOldArg', $counter)
                    : null;
            }

            // --- Planning phase: planner decides the emission path ---
            $availability = new CrudResolutionAvailability(
                currentResolved: $currentResolved !== null,
                snapshotResolved: $snapshotResolved !== null,
                snapshotOldResolved: $oldResolved !== null,
                whereOldResolved: $whereOldResolved !== null,
                lookupOldResolved: $lookupOldResolved !== null,
            );
            $emissionPlan = $this->mutationPlanner->planCrudEmission(
                $mapper, $statement, $ownerMap, $config, $availability, CrudSide::OWNER,
            );
            $stableExpr = $this->currentKeyModeToStableExpr($emissionPlan->currentKeyMode, $emissionPlan->guardFields);

            // --- Emission phase ---
            // DELETE pre-adds current/old setup unconditionally (matches original behavior)
            if ($kind === StatementIr::KIND_DELETE) {
                if ($currentResolved !== null) {
                    [$currentSetup, $currentArgVars, $currentCaptureVars] = $currentResolved;
                    $setup = array_merge($setup, $currentSetup);
                    $captureVars = array_merge($captureVars, $currentCaptureVars);
                }
                if ($oldResolved !== null) {
                    [$oldSetup, $oldArgVars, $oldCaptureVars] = $oldResolved;
                    $setup = array_merge($setup, $oldSetup);
                    $captureVars = array_merge($captureVars, $oldCaptureVars);
                }
            }

            match ($emissionPlan->path) {
                CrudEmissionPath::INSERT_CURRENT => (function () use (&$setup, &$action, &$captureVars, $currentResolved, $relationIdLiteral, $paramOrder, $counter) {
                    [$currentSetup, $currentArgVars, $currentCaptureVars] = $currentResolved;
                    $setup = array_merge($setup, $currentSetup);
                    $captureVars = array_merge($captureVars, $currentCaptureVars);
                    $action = array_merge($action, $this->l2CacheSyncRenderer->renderCollectionCacheKeyEvictAction(
                        $relationIdLiteral, $paramOrder, $currentArgVars, $counter
                    ));
                })(),

                CrudEmissionPath::UPDATE_SNAPSHOT_DUAL_FALLBACK_WHERE => (function () use (&$setup, &$action, &$captureVars, $currentResolved, $oldResolved, $whereOldResolved, $snapshotVar, $relationIdLiteral, $paramOrder, $counter) {
                    [$currentSetup, $currentArgVars, $currentCaptureVars] = $currentResolved;
                    [$oldSetup, $oldArgVars, $oldCaptureVars] = $oldResolved;
                    $setup = array_merge($setup, $currentSetup, $oldSetup);
                    $captureVars = array_merge($captureVars, $currentCaptureVars, $oldCaptureVars);
                    [$whereOldSetup, $whereOldArgVars, $whereOldCaptureVars] = $whereOldResolved;
                    $setup = array_merge($setup, $whereOldSetup);
                    $captureVars = array_merge($captureVars, $whereOldCaptureVars);
                    $action[] = "if (!is_array({$snapshotVar})) {";
                    foreach ($this->l2CacheSyncRenderer->renderCollectionCacheDualKeyEvictAction(
                        $relationIdLiteral, $paramOrder, $currentArgVars, $whereOldArgVars, $counter, 4
                    ) as $line) { $action[] = $line; }
                    $action[] = '} else {';
                    foreach ($this->l2CacheSyncRenderer->renderCollectionCacheDualKeyEvictAction(
                        $relationIdLiteral, $paramOrder, $currentArgVars, $oldArgVars, $counter, 4
                    ) as $line) { $action[] = $line; }
                    $action[] = '}';
                })(),

                CrudEmissionPath::UPDATE_SNAPSHOT_DUAL_FALLBACK_LOOKUP => (function () use (&$setup, &$action, &$captureVars, $currentResolved, $oldResolved, $lookupOldResolved, $snapshotVar, $relationIdLiteral, $paramOrder, $counter) {
                    [$currentSetup, $currentArgVars, $currentCaptureVars] = $currentResolved;
                    [$oldSetup, $oldArgVars, $oldCaptureVars] = $oldResolved;
                    $setup = array_merge($setup, $currentSetup, $oldSetup);
                    $captureVars = array_merge($captureVars, $currentCaptureVars, $oldCaptureVars);
                    [$lookupOldSetup, $lookupOldArgVars, $lookupOldCaptureVars] = $lookupOldResolved;
                    $setup = array_merge($setup, $lookupOldSetup);
                    $captureVars = array_merge($captureVars, $lookupOldCaptureVars);
                    $action[] = "if (!is_array({$snapshotVar})) {";
                    foreach ($this->l2CacheSyncRenderer->renderCollectionCacheDualKeyEvictAction(
                        $relationIdLiteral, $paramOrder, $currentArgVars, $lookupOldArgVars, $counter, 4
                    ) as $line) { $action[] = $line; }
                    $action[] = '} else {';
                    foreach ($this->l2CacheSyncRenderer->renderCollectionCacheDualKeyEvictAction(
                        $relationIdLiteral, $paramOrder, $currentArgVars, $oldArgVars, $counter, 4
                    ) as $line) { $action[] = $line; }
                    $action[] = '}';
                })(),

                CrudEmissionPath::UPDATE_SNAPSHOT_DUAL_FALLBACK_GUARDED => (function () use (&$setup, &$action, &$captureVars, $currentResolved, $oldResolved, $snapshotVar, $stableExpr, $relationIdLiteral, $paramOrder, $counter) {
                    [$currentSetup, $currentArgVars, $currentCaptureVars] = $currentResolved;
                    [$oldSetup, $oldArgVars, $oldCaptureVars] = $oldResolved;
                    $setup = array_merge($setup, $currentSetup, $oldSetup);
                    $captureVars = array_merge($captureVars, $currentCaptureVars, $oldCaptureVars);
                    $setup = array_merge($setup, $this->renderDynamicFieldsMutationGuardSetup($stableExpr, $relationIdLiteral, $snapshotVar));
                    $action[] = "if (!is_array({$snapshotVar})) {";
                    foreach ($this->renderGuardedCurrentKeyAction(
                        $stableExpr, $relationIdLiteral, $paramOrder, $currentArgVars, $counter, 4
                    ) as $line) { $action[] = $line; }
                    $action[] = '} else {';
                    foreach ($this->l2CacheSyncRenderer->renderCollectionCacheDualKeyEvictAction(
                        $relationIdLiteral, $paramOrder, $currentArgVars, $oldArgVars, $counter, 4
                    ) as $line) { $action[] = $line; }
                    $action[] = '}';
                })(),

                CrudEmissionPath::UPDATE_WHERE_DUAL => (function () use (&$setup, &$action, &$captureVars, $currentResolved, $whereOldResolved, $relationIdLiteral, $paramOrder, $counter) {
                    [$currentSetup, $currentArgVars, $currentCaptureVars] = $currentResolved;
                    [$whereOldSetup, $whereOldArgVars, $whereOldCaptureVars] = $whereOldResolved;
                    $setup = array_merge($setup, $currentSetup, $whereOldSetup);
                    $captureVars = array_merge($captureVars, $currentCaptureVars, $whereOldCaptureVars);
                    $action = array_merge($action, $this->l2CacheSyncRenderer->renderCollectionCacheDualKeyEvictAction(
                        $relationIdLiteral, $paramOrder, $currentArgVars, $whereOldArgVars, $counter
                    ));
                })(),

                CrudEmissionPath::UPDATE_LOOKUP_DUAL => (function () use (&$setup, &$action, &$captureVars, $currentResolved, $lookupOldResolved, $relationIdLiteral, $paramOrder, $counter) {
                    [$currentSetup, $currentArgVars, $currentCaptureVars] = $currentResolved;
                    [$lookupOldSetup, $lookupOldArgVars, $lookupOldCaptureVars] = $lookupOldResolved;
                    $setup = array_merge($setup, $currentSetup, $lookupOldSetup);
                    $captureVars = array_merge($captureVars, $currentCaptureVars, $lookupOldCaptureVars);
                    $action = array_merge($action, $this->l2CacheSyncRenderer->renderCollectionCacheDualKeyEvictAction(
                        $relationIdLiteral, $paramOrder, $currentArgVars, $lookupOldArgVars, $counter
                    ));
                })(),

                CrudEmissionPath::UPDATE_GUARDED_CURRENT => (function () use (&$setup, &$action, &$captureVars, $currentResolved, $stableExpr, $relationIdLiteral, $paramOrder, $counter) {
                    [$currentSetup, $currentArgVars, $currentCaptureVars] = $currentResolved;
                    $setup = array_merge($setup, $currentSetup);
                    $setup = array_merge($setup, $this->renderDynamicFieldsMutationGuardSetup($stableExpr, $relationIdLiteral));
                    $captureVars = array_merge($captureVars, $currentCaptureVars);
                    $action = array_merge($action, $this->renderGuardedCurrentKeyAction(
                        $stableExpr, $relationIdLiteral, $paramOrder, $currentArgVars, $counter
                    ));
                })(),

                CrudEmissionPath::DELETE_SNAPSHOT_DUAL_FALLBACK_WHERE => (function () use (&$setup, &$action, &$captureVars, $currentResolved, $oldResolved, $whereOldResolved, $snapshotVar, $relationIdLiteral, $paramOrder, $counter) {
                    [, $currentArgVars,] = $currentResolved;
                    [, $oldArgVars,] = $oldResolved;
                    [$whereOldSetup, $whereOldArgVars, $whereOldCaptureVars] = $whereOldResolved;
                    $setup = array_merge($setup, $whereOldSetup);
                    $captureVars = array_merge($captureVars, $whereOldCaptureVars);
                    $action[] = "if (!is_array({$snapshotVar})) {";
                    foreach ($this->l2CacheSyncRenderer->renderCollectionCacheDualKeyEvictAction(
                        $relationIdLiteral, $paramOrder, $currentArgVars, $whereOldArgVars, $counter, 4
                    ) as $line) { $action[] = $line; }
                    $action[] = '} else {';
                    foreach ($this->l2CacheSyncRenderer->renderCollectionCacheDualKeyEvictAction(
                        $relationIdLiteral, $paramOrder, $currentArgVars, $oldArgVars, $counter, 4
                    ) as $line) { $action[] = $line; }
                    $action[] = '}';
                })(),

                CrudEmissionPath::DELETE_SNAPSHOT_DUAL_FALLBACK_LOOKUP => (function () use (&$setup, &$action, &$captureVars, $currentResolved, $oldResolved, $lookupOldResolved, $snapshotVar, $relationIdLiteral, $paramOrder, $counter) {
                    [, $currentArgVars,] = $currentResolved;
                    [, $oldArgVars,] = $oldResolved;
                    [$lookupOldSetup, $lookupOldArgVars, $lookupOldCaptureVars] = $lookupOldResolved;
                    $setup = array_merge($setup, $lookupOldSetup);
                    $captureVars = array_merge($captureVars, $lookupOldCaptureVars);
                    $action[] = "if (!is_array({$snapshotVar})) {";
                    foreach ($this->l2CacheSyncRenderer->renderCollectionCacheDualKeyEvictAction(
                        $relationIdLiteral, $paramOrder, $currentArgVars, $lookupOldArgVars, $counter, 4
                    ) as $line) { $action[] = $line; }
                    $action[] = '} else {';
                    foreach ($this->l2CacheSyncRenderer->renderCollectionCacheDualKeyEvictAction(
                        $relationIdLiteral, $paramOrder, $currentArgVars, $oldArgVars, $counter, 4
                    ) as $line) { $action[] = $line; }
                    $action[] = '}';
                })(),

                CrudEmissionPath::DELETE_SNAPSHOT_DUAL_FALLBACK_CURRENT => (function () use (&$action, $currentResolved, $oldResolved, $snapshotVar, $relationIdLiteral, $paramOrder, $counter) {
                    [, $currentArgVars,] = $currentResolved;
                    [, $oldArgVars,] = $oldResolved;
                    $action[] = "if (!is_array({$snapshotVar})) {";
                    foreach ($this->l2CacheSyncRenderer->renderCollectionCacheKeyEvictAction(
                        $relationIdLiteral, $paramOrder, $currentArgVars, $counter, 4
                    ) as $line) { $action[] = $line; }
                    $action[] = '} else {';
                    foreach ($this->l2CacheSyncRenderer->renderCollectionCacheDualKeyEvictAction(
                        $relationIdLiteral, $paramOrder, $currentArgVars, $oldArgVars, $counter, 4
                    ) as $line) { $action[] = $line; }
                    $action[] = '}';
                })(),

                CrudEmissionPath::DELETE_WHERE_DUAL => (function () use (&$setup, &$action, &$captureVars, $currentResolved, $whereOldResolved, $relationIdLiteral, $paramOrder, $counter) {
                    [, $currentArgVars,] = $currentResolved;
                    [$whereOldSetup, $whereOldArgVars, $whereOldCaptureVars] = $whereOldResolved;
                    $setup = array_merge($setup, $whereOldSetup);
                    $captureVars = array_merge($captureVars, $whereOldCaptureVars);
                    $action = array_merge($action, $this->l2CacheSyncRenderer->renderCollectionCacheDualKeyEvictAction(
                        $relationIdLiteral, $paramOrder, $currentArgVars, $whereOldArgVars, $counter
                    ));
                })(),

                CrudEmissionPath::DELETE_LOOKUP_DUAL => (function () use (&$setup, &$action, &$captureVars, $currentResolved, $lookupOldResolved, $relationIdLiteral, $paramOrder, $counter) {
                    [, $currentArgVars,] = $currentResolved;
                    [$lookupOldSetup, $lookupOldArgVars, $lookupOldCaptureVars] = $lookupOldResolved;
                    $setup = array_merge($setup, $lookupOldSetup);
                    $captureVars = array_merge($captureVars, $lookupOldCaptureVars);
                    $action = array_merge($action, $this->l2CacheSyncRenderer->renderCollectionCacheDualKeyEvictAction(
                        $relationIdLiteral, $paramOrder, $currentArgVars, $lookupOldArgVars, $counter
                    ));
                })(),

                CrudEmissionPath::DELETE_CURRENT_ONLY => (function () use (&$action, $currentResolved, $relationIdLiteral, $paramOrder, $counter) {
                    [, $currentArgVars,] = $currentResolved;
                    $action = array_merge($action, $this->l2CacheSyncRenderer->renderCollectionCacheKeyEvictAction(
                        $relationIdLiteral, $paramOrder, $currentArgVars, $counter
                    ));
                })(),

                CrudEmissionPath::DELETE_WHERE_ONLY => (function () use (&$setup, &$action, &$captureVars, $whereOldResolved, $relationIdLiteral, $paramOrder, $counter) {
                    [$whereOldSetup, $whereOldArgVars, $whereOldCaptureVars] = $whereOldResolved;
                    $setup = array_merge($setup, $whereOldSetup);
                    $captureVars = array_merge($captureVars, $whereOldCaptureVars);
                    $action = array_merge($action, $this->l2CacheSyncRenderer->renderCollectionCacheKeyEvictAction(
                        $relationIdLiteral, $paramOrder, $whereOldArgVars, $counter
                    ));
                })(),

                CrudEmissionPath::DELETE_LOOKUP_ONLY => (function () use (&$setup, &$action, &$captureVars, $lookupOldResolved, $relationIdLiteral, $paramOrder, $counter) {
                    [$lookupOldSetup, $lookupOldArgVars, $lookupOldCaptureVars] = $lookupOldResolved;
                    $setup = array_merge($setup, $lookupOldSetup);
                    $captureVars = array_merge($captureVars, $lookupOldCaptureVars);
                    $action = array_merge($action, $this->l2CacheSyncRenderer->renderCollectionCacheKeyEvictAction(
                        $relationIdLiteral, $paramOrder, $lookupOldArgVars, $counter
                    ));
                })(),

                default => null, // FAIL handled by planner validation
            };
        }

        return [$setup, $action, $captureVars];
    }

    /**
     * @return array{0:string[],1:string[],2:string[]}
     */
    private function renderRelationMutationCollectionCacheActions(StatementIr $statement, MapperIr $mapper): array
    {
        $plans = $this->collectionCachePlanner->buildMutationRelationConfigsByStatementId($mapper)[$statement->getId()] ?? [];
        if ($plans === []) {
            return [[], [], []];
        }

        $setup = [];
        $action = [];
        $captureVars = [];
        $counter = 0;
        $normalizedBatchParams = [];

        foreach ($plans as $plan) {
            $counter++;
            $relationId = $plan['relationId'];
            $relationIdLiteral = var_export($relationId, true);
            $ownerMapId = $plan['ownerMapId'];
            $ownerMap = $mapper->getResultMap($ownerMapId);
            if ($ownerMap === null) {
                throw new \RuntimeException("Unknown owner resultMap id: {$ownerMapId}");
            }

            $paramOrder = $plan['paramOrder'];
            $paramColumns = $plan['paramColumns'];
            $ownerProperties = $plan['ownerProperties'];
            $targetProperties = $plan['targetProperties'];
            $mutationType = $plan['mutationType'];
            $batchParam = $plan['batchParam'] ?? '';
            if ($paramOrder === [] || count($paramColumns) !== count($paramOrder)) {
                $this->failCollectionCacheMutation($relationId, 'relation mutation param mapping');
            }

            if ($batchParam !== '') {
                if (!isset($normalizedBatchParams[$batchParam])) {
                    $setup = array_merge($setup, $this->renderIterableParamSnapshotSetup($batchParam, $counter));
                    $normalizedBatchParams[$batchParam] = true;
                }

                [$batchSetup, $batchAction, $batchCaptureVars] = $this->renderBatchRelationMutationCollectionCacheAction(
                    $mapper,
                    $statement,
                    $plan,
                    $counter
                );
                $setup = array_merge($setup, $batchSetup);
                $action = array_merge($action, $batchAction);
                $captureVars = array_merge($captureVars, $batchCaptureVars);
                continue;
            }

            // Planner validates discovery shape; renderer materializes from plans
            $ownerCurrentKeyPlan = is_array($ownerProperties)
                ? $this->mutationPlanner->planCurrentKey($mapper, $ownerMap, $paramOrder, $ownerProperties)
                : null;
            $ownerResolved = $ownerCurrentKeyPlan !== null
                ? $this->resolveCurrentArgVarsFromPlan(
                    $ownerCurrentKeyPlan, $mapper, $statement, $ownerMap, '$__colCacheArg', $counter,
                )
                : null;

            $targetResolved = null;
            $lookupResolved = null;
            if ($ownerResolved === null) {
                $targetMapId = $plan['targetMapId'];
                $targetMap = $targetMapId !== '' ? $mapper->getResultMap($targetMapId) : null;
                if ($targetMapId !== '' && $targetMap === null) {
                    throw new \RuntimeException("Unknown target resultMap id: {$targetMapId}");
                }

                if ($targetMap !== null && is_array($targetProperties)) {
                    $targetCurrentKeyPlan = $this->mutationPlanner->planCurrentKey($mapper, $targetMap, $paramOrder, $targetProperties);
                    $targetResolved = $targetCurrentKeyPlan !== null
                        ? $this->resolveCurrentArgVarsFromPlan(
                            $targetCurrentKeyPlan, $mapper, $statement, $targetMap, '$__colCacheTargetArg', $counter,
                        )
                        : null;
                }

                // Link gate stays in renderer (discovery gating, not planner)
                if ($targetResolved === null && $targetMap !== null && $mutationType !== 'link') {
                    $lookupKeyPlan = $this->mutationPlanner->planLookupOldRecovery(
                        $mapper, $statement, $targetMap, $paramOrder, $paramColumns,
                        is_array($targetProperties) ? $targetProperties : null,
                        $plan['targetLookup'],
                    );
                    $lookupResolved = $lookupKeyPlan !== null
                        ? $this->resolveLookupOldArgVarsFromPlan(
                            $lookupKeyPlan, $mapper, $statement, $targetMap, $paramOrder,
                            '$__colCacheTargetLookupOldArg', $counter,
                        )
                        : null;
                }
            }

            // Planner selects path from resolved sources
            $emissionPath = $this->mutationPlanner->planRelationMutationEmission(
                $ownerResolved !== null,
                $targetResolved !== null,
                $lookupResolved !== null,
                $mutationType,
                $relationId,
            );

            $resolved = match ($emissionPath) {
                RelationMutationEmissionPath::OWNER_CURRENT => $ownerResolved,
                RelationMutationEmissionPath::TARGET_CURRENT => $targetResolved,
                RelationMutationEmissionPath::TARGET_LOOKUP => $lookupResolved,
            };

            [$relationSetup, $argVars, $relationCaptureVars] = $resolved;
            $setup = array_merge($setup, $relationSetup);
            $captureVars = array_merge($captureVars, $relationCaptureVars);
            $action = array_merge(
                $action,
                $this->l2CacheSyncRenderer->renderCollectionCacheKeyEvictAction(
                    $relationIdLiteral,
                    $paramOrder,
                    $argVars,
                    $counter
                )
            );
        }

        return [$setup, $action, $captureVars];
    }

    /**
     * @return array{0:string[],1:string[],2:string[]}
     */
    private function renderTargetCrudCollectionCacheActions(StatementIr $statement, MapperIr $mapper): array
    {
        $configs = $this->collectionCachePlanner->buildTargetCrudRelationConfigsByStatementId($mapper)[$statement->getId()] ?? [];
        if ($configs === []) {
            return [[], [], []];
        }

        $setup = [];
        $action = [];
        $captureVars = [];
        $counter = 2000;

        foreach ($configs as $config) {
            $counter++;
            $relationId = $config['relationId'];
            $relationIdLiteral = var_export($relationId, true);
            $targetMapId = $config['targetMapId'];
            $targetMap = $mapper->getResultMap($targetMapId);
            if ($targetMap === null) {
                throw new \RuntimeException("Unknown target resultMap id: {$targetMapId}");
            }

            $paramOrder = $config['paramOrder'];
            $paramColumns = $config['paramColumns'];
            $targetProperties = $config['targetProperties'];
            if ($paramOrder === [] || count($paramColumns) !== count($paramOrder)) {
                $this->failCollectionCacheMutation($relationId, 'target CRUD relation config');
            }

            // --- Resolution phase ---
            $targetCurrentKeyPlan = $this->mutationPlanner->planCrudTargetCurrentKey(
                $mapper, $statement, $targetMap, $paramOrder, $targetProperties, $paramColumns,
            );
            $currentResolved = $targetCurrentKeyPlan !== null
                ? $this->resolveCrudCurrentArgVars($targetCurrentKeyPlan, $mapper, $targetMap, '$__colCacheTargetArg', $counter)
                : null;
            $whereOldResolved = null;
            $lookupOldResolved = null;
            $kind = $statement->getKind();
            if (in_array($kind, [StatementIr::KIND_UPDATE, StatementIr::KIND_DELETE], true)) {
                $whereOldKeyPlan = $this->mutationPlanner->planCrudWhereOldRecovery(
                    $mapper, $statement, $targetMap, $paramOrder, $paramColumns, $targetProperties,
                );
                $whereOldResolved = $whereOldKeyPlan !== null
                    ? $this->resolveCrudWhereOldArgVars($whereOldKeyPlan, $mapper, $statement, $targetMap, '$__colCacheTargetWhereArg', $counter)
                    : null;

                $lookupKeyPlan = $this->mutationPlanner->planLookupOldRecovery(
                    $mapper, $statement, $targetMap, $paramOrder, $paramColumns,
                    is_array($targetProperties) ? $targetProperties : null,
                    $config['targetLookup'],
                );
                $lookupOldResolved = $lookupKeyPlan !== null
                    ? $this->resolveLookupOldArgVarsFromPlan($lookupKeyPlan, $mapper, $statement, $targetMap, $paramOrder, '$__colCacheTargetLookupOldArg', $counter)
                    : null;
            }
            $snapshotResolved = $this->resolveResultMapSnapshotVar($mapper, $statement, $targetMap, $counter);
            $snapshotVar = null;
            $oldResolved = null;
            if ($snapshotResolved !== null && is_array($targetProperties)) {
                [$snapshotSetup, $snapshotVar, $snapshotCaptureVars] = $snapshotResolved;
                $setup = array_merge($setup, $snapshotSetup);
                $captureVars = array_merge($captureVars, $snapshotCaptureVars);
                $oldResolved = $this->resolveCollectionCacheSnapshotArgVars(
                    $paramOrder, $targetProperties, $paramColumns, $snapshotVar,
                    '$__colCacheTargetOldArg', $counter
                );
            }

            // --- Planning phase ---
            $availability = new CrudResolutionAvailability(
                currentResolved: $currentResolved !== null,
                snapshotResolved: $snapshotResolved !== null,
                snapshotOldResolved: $oldResolved !== null,
                whereOldResolved: $whereOldResolved !== null,
                lookupOldResolved: $lookupOldResolved !== null,
            );
            $emissionPlan = $this->mutationPlanner->planCrudEmission(
                $mapper, $statement, $targetMap, $config, $availability, CrudSide::TARGET,
            );
            $stableExpr = $this->currentKeyModeToStableExpr($emissionPlan->currentKeyMode, $emissionPlan->guardFields);

            // --- Emission phase ---
            // DELETE pre-adds current/old setup unconditionally (matches original behavior)
            if ($kind === StatementIr::KIND_DELETE) {
                if ($currentResolved !== null) {
                    [$currentSetup, $currentArgVars, $currentCaptureVars] = $currentResolved;
                    $setup = array_merge($setup, $currentSetup);
                    $captureVars = array_merge($captureVars, $currentCaptureVars);
                }
                if ($oldResolved !== null) {
                    [$oldSetup, $oldArgVars, $oldCaptureVars] = $oldResolved;
                    $setup = array_merge($setup, $oldSetup);
                    $captureVars = array_merge($captureVars, $oldCaptureVars);
                }
            }

            match ($emissionPlan->path) {
                CrudEmissionPath::INSERT_CURRENT => (function () use (&$setup, &$action, &$captureVars, $currentResolved, $relationIdLiteral, $paramOrder, $counter) {
                    [$currentSetup, $currentArgVars, $currentCaptureVars] = $currentResolved;
                    $setup = array_merge($setup, $currentSetup);
                    $captureVars = array_merge($captureVars, $currentCaptureVars);
                    $action = array_merge($action, $this->l2CacheSyncRenderer->renderCollectionCacheKeyEvictAction(
                        $relationIdLiteral, $paramOrder, $currentArgVars, $counter
                    ));
                })(),

                // Target UPDATE snapshot paths: pre-resolve WHERE/lookup setup BEFORE the if block
                CrudEmissionPath::UPDATE_SNAPSHOT_DUAL_FALLBACK_WHERE => (function () use (&$setup, &$action, &$captureVars, $currentResolved, $oldResolved, $whereOldResolved, $snapshotVar, $relationIdLiteral, $paramOrder, $counter) {
                    [$currentSetup, $currentArgVars, $currentCaptureVars] = $currentResolved;
                    [$oldSetup, $oldArgVars, $oldCaptureVars] = $oldResolved;
                    $setup = array_merge($setup, $currentSetup, $oldSetup);
                    $captureVars = array_merge($captureVars, $currentCaptureVars, $oldCaptureVars);
                    [$whereOldSetup, $whereOldArgVars, $whereOldCaptureVars] = $whereOldResolved;
                    $setup = array_merge($setup, $whereOldSetup);
                    $captureVars = array_merge($captureVars, $whereOldCaptureVars);
                    $action[] = "if (!is_array({$snapshotVar})) {";
                    foreach ($this->l2CacheSyncRenderer->renderCollectionCacheDualKeyEvictAction(
                        $relationIdLiteral, $paramOrder, $currentArgVars, $whereOldArgVars, $counter, 4
                    ) as $line) { $action[] = $line; }
                    $action[] = '} else {';
                    foreach ($this->l2CacheSyncRenderer->renderCollectionCacheDualKeyEvictAction(
                        $relationIdLiteral, $paramOrder, $currentArgVars, $oldArgVars, $counter, 4
                    ) as $line) { $action[] = $line; }
                    $action[] = '}';
                })(),

                CrudEmissionPath::UPDATE_SNAPSHOT_DUAL_FALLBACK_LOOKUP => (function () use (&$setup, &$action, &$captureVars, $currentResolved, $oldResolved, $lookupOldResolved, $snapshotVar, $relationIdLiteral, $paramOrder, $counter) {
                    [$currentSetup, $currentArgVars, $currentCaptureVars] = $currentResolved;
                    [$oldSetup, $oldArgVars, $oldCaptureVars] = $oldResolved;
                    $setup = array_merge($setup, $currentSetup, $oldSetup);
                    $captureVars = array_merge($captureVars, $currentCaptureVars, $oldCaptureVars);
                    [$lookupOldSetup, $lookupOldArgVars, $lookupOldCaptureVars] = $lookupOldResolved;
                    $setup = array_merge($setup, $lookupOldSetup);
                    $captureVars = array_merge($captureVars, $lookupOldCaptureVars);
                    $action[] = "if (!is_array({$snapshotVar})) {";
                    foreach ($this->l2CacheSyncRenderer->renderCollectionCacheDualKeyEvictAction(
                        $relationIdLiteral, $paramOrder, $currentArgVars, $lookupOldArgVars, $counter, 4
                    ) as $line) { $action[] = $line; }
                    $action[] = '} else {';
                    foreach ($this->l2CacheSyncRenderer->renderCollectionCacheDualKeyEvictAction(
                        $relationIdLiteral, $paramOrder, $currentArgVars, $oldArgVars, $counter, 4
                    ) as $line) { $action[] = $line; }
                    $action[] = '}';
                })(),

                CrudEmissionPath::UPDATE_SNAPSHOT_DUAL_FALLBACK_GUARDED => (function () use (&$setup, &$action, &$captureVars, $currentResolved, $oldResolved, $snapshotVar, $stableExpr, $relationIdLiteral, $paramOrder, $counter) {
                    [$currentSetup, $currentArgVars, $currentCaptureVars] = $currentResolved;
                    [$oldSetup, $oldArgVars, $oldCaptureVars] = $oldResolved;
                    $setup = array_merge($setup, $currentSetup, $oldSetup);
                    $captureVars = array_merge($captureVars, $currentCaptureVars, $oldCaptureVars);
                    $setup = array_merge($setup, $this->renderDynamicFieldsMutationGuardSetup($stableExpr, $relationIdLiteral, $snapshotVar));
                    $action[] = "if (!is_array({$snapshotVar})) {";
                    foreach ($this->renderGuardedCurrentKeyAction(
                        $stableExpr, $relationIdLiteral, $paramOrder, $currentArgVars, $counter, 4
                    ) as $line) { $action[] = $line; }
                    $action[] = '} else {';
                    foreach ($this->l2CacheSyncRenderer->renderCollectionCacheDualKeyEvictAction(
                        $relationIdLiteral, $paramOrder, $currentArgVars, $oldArgVars, $counter, 4
                    ) as $line) { $action[] = $line; }
                    $action[] = '}';
                })(),

                CrudEmissionPath::UPDATE_WHERE_DUAL => (function () use (&$setup, &$action, &$captureVars, $currentResolved, $whereOldResolved, $relationIdLiteral, $paramOrder, $counter) {
                    [$currentSetup, $currentArgVars, $currentCaptureVars] = $currentResolved;
                    [$whereOldSetup, $whereOldArgVars, $whereOldCaptureVars] = $whereOldResolved;
                    $setup = array_merge($setup, $currentSetup, $whereOldSetup);
                    $captureVars = array_merge($captureVars, $currentCaptureVars, $whereOldCaptureVars);
                    $action = array_merge($action, $this->l2CacheSyncRenderer->renderCollectionCacheDualKeyEvictAction(
                        $relationIdLiteral, $paramOrder, $currentArgVars, $whereOldArgVars, $counter
                    ));
                })(),

                CrudEmissionPath::UPDATE_LOOKUP_DUAL => (function () use (&$setup, &$action, &$captureVars, $currentResolved, $lookupOldResolved, $relationIdLiteral, $paramOrder, $counter) {
                    [$currentSetup, $currentArgVars, $currentCaptureVars] = $currentResolved;
                    [$lookupOldSetup, $lookupOldArgVars, $lookupOldCaptureVars] = $lookupOldResolved;
                    $setup = array_merge($setup, $currentSetup, $lookupOldSetup);
                    $captureVars = array_merge($captureVars, $currentCaptureVars, $lookupOldCaptureVars);
                    $action = array_merge($action, $this->l2CacheSyncRenderer->renderCollectionCacheDualKeyEvictAction(
                        $relationIdLiteral, $paramOrder, $currentArgVars, $lookupOldArgVars, $counter
                    ));
                })(),

                CrudEmissionPath::UPDATE_GUARDED_CURRENT => (function () use (&$setup, &$action, &$captureVars, $currentResolved, $stableExpr, $relationIdLiteral, $paramOrder, $counter) {
                    [$currentSetup, $currentArgVars, $currentCaptureVars] = $currentResolved;
                    $setup = array_merge($setup, $currentSetup);
                    $setup = array_merge($setup, $this->renderDynamicFieldsMutationGuardSetup($stableExpr, $relationIdLiteral));
                    $captureVars = array_merge($captureVars, $currentCaptureVars);
                    $action = array_merge($action, $this->renderGuardedCurrentKeyAction(
                        $stableExpr, $relationIdLiteral, $paramOrder, $currentArgVars, $counter
                    ));
                })(),

                CrudEmissionPath::DELETE_SNAPSHOT_DUAL_FALLBACK_WHERE => (function () use (&$setup, &$action, &$captureVars, $currentResolved, $oldResolved, $whereOldResolved, $snapshotVar, $relationIdLiteral, $paramOrder, $counter) {
                    [, $currentArgVars,] = $currentResolved;
                    [, $oldArgVars,] = $oldResolved;
                    [$whereOldSetup, $whereOldArgVars, $whereOldCaptureVars] = $whereOldResolved;
                    $setup = array_merge($setup, $whereOldSetup);
                    $captureVars = array_merge($captureVars, $whereOldCaptureVars);
                    $action[] = "if (!is_array({$snapshotVar})) {";
                    foreach ($this->l2CacheSyncRenderer->renderCollectionCacheDualKeyEvictAction(
                        $relationIdLiteral, $paramOrder, $currentArgVars, $whereOldArgVars, $counter, 4
                    ) as $line) { $action[] = $line; }
                    $action[] = '} else {';
                    foreach ($this->l2CacheSyncRenderer->renderCollectionCacheDualKeyEvictAction(
                        $relationIdLiteral, $paramOrder, $currentArgVars, $oldArgVars, $counter, 4
                    ) as $line) { $action[] = $line; }
                    $action[] = '}';
                })(),

                CrudEmissionPath::DELETE_SNAPSHOT_DUAL_FALLBACK_LOOKUP => (function () use (&$setup, &$action, &$captureVars, $currentResolved, $oldResolved, $lookupOldResolved, $snapshotVar, $relationIdLiteral, $paramOrder, $counter) {
                    [, $currentArgVars,] = $currentResolved;
                    [, $oldArgVars,] = $oldResolved;
                    [$lookupOldSetup, $lookupOldArgVars, $lookupOldCaptureVars] = $lookupOldResolved;
                    $setup = array_merge($setup, $lookupOldSetup);
                    $captureVars = array_merge($captureVars, $lookupOldCaptureVars);
                    $action[] = "if (!is_array({$snapshotVar})) {";
                    foreach ($this->l2CacheSyncRenderer->renderCollectionCacheDualKeyEvictAction(
                        $relationIdLiteral, $paramOrder, $currentArgVars, $lookupOldArgVars, $counter, 4
                    ) as $line) { $action[] = $line; }
                    $action[] = '} else {';
                    foreach ($this->l2CacheSyncRenderer->renderCollectionCacheDualKeyEvictAction(
                        $relationIdLiteral, $paramOrder, $currentArgVars, $oldArgVars, $counter, 4
                    ) as $line) { $action[] = $line; }
                    $action[] = '}';
                })(),

                CrudEmissionPath::DELETE_SNAPSHOT_DUAL_FALLBACK_CURRENT => (function () use (&$action, $currentResolved, $oldResolved, $snapshotVar, $relationIdLiteral, $paramOrder, $counter) {
                    [, $currentArgVars,] = $currentResolved;
                    [, $oldArgVars,] = $oldResolved;
                    $action[] = "if (!is_array({$snapshotVar})) {";
                    foreach ($this->l2CacheSyncRenderer->renderCollectionCacheKeyEvictAction(
                        $relationIdLiteral, $paramOrder, $currentArgVars, $counter, 4
                    ) as $line) { $action[] = $line; }
                    $action[] = '} else {';
                    foreach ($this->l2CacheSyncRenderer->renderCollectionCacheDualKeyEvictAction(
                        $relationIdLiteral, $paramOrder, $currentArgVars, $oldArgVars, $counter, 4
                    ) as $line) { $action[] = $line; }
                    $action[] = '}';
                })(),

                CrudEmissionPath::DELETE_WHERE_DUAL => (function () use (&$setup, &$action, &$captureVars, $currentResolved, $whereOldResolved, $relationIdLiteral, $paramOrder, $counter) {
                    [, $currentArgVars,] = $currentResolved;
                    [$whereOldSetup, $whereOldArgVars, $whereOldCaptureVars] = $whereOldResolved;
                    $setup = array_merge($setup, $whereOldSetup);
                    $captureVars = array_merge($captureVars, $whereOldCaptureVars);
                    $action = array_merge($action, $this->l2CacheSyncRenderer->renderCollectionCacheDualKeyEvictAction(
                        $relationIdLiteral, $paramOrder, $currentArgVars, $whereOldArgVars, $counter
                    ));
                })(),

                CrudEmissionPath::DELETE_LOOKUP_DUAL => (function () use (&$setup, &$action, &$captureVars, $currentResolved, $lookupOldResolved, $relationIdLiteral, $paramOrder, $counter) {
                    [, $currentArgVars,] = $currentResolved;
                    [$lookupOldSetup, $lookupOldArgVars, $lookupOldCaptureVars] = $lookupOldResolved;
                    $setup = array_merge($setup, $lookupOldSetup);
                    $captureVars = array_merge($captureVars, $lookupOldCaptureVars);
                    $action = array_merge($action, $this->l2CacheSyncRenderer->renderCollectionCacheDualKeyEvictAction(
                        $relationIdLiteral, $paramOrder, $currentArgVars, $lookupOldArgVars, $counter
                    ));
                })(),

                CrudEmissionPath::DELETE_CURRENT_ONLY => (function () use (&$action, $currentResolved, $relationIdLiteral, $paramOrder, $counter) {
                    [, $currentArgVars,] = $currentResolved;
                    $action = array_merge($action, $this->l2CacheSyncRenderer->renderCollectionCacheKeyEvictAction(
                        $relationIdLiteral, $paramOrder, $currentArgVars, $counter
                    ));
                })(),

                CrudEmissionPath::DELETE_LOOKUP_ONLY => (function () use (&$setup, &$action, &$captureVars, $lookupOldResolved, $relationIdLiteral, $paramOrder, $counter) {
                    [$lookupOldSetup, $lookupOldArgVars, $lookupOldCaptureVars] = $lookupOldResolved;
                    $setup = array_merge($setup, $lookupOldSetup);
                    $captureVars = array_merge($captureVars, $lookupOldCaptureVars);
                    $action = array_merge($action, $this->l2CacheSyncRenderer->renderCollectionCacheKeyEvictAction(
                        $relationIdLiteral, $paramOrder, $lookupOldArgVars, $counter
                    ));
                })(),

                CrudEmissionPath::DELETE_WHERE_ONLY => (function () use (&$setup, &$action, &$captureVars, $whereOldResolved, $relationIdLiteral, $paramOrder, $counter) {
                    [$whereOldSetup, $whereOldArgVars, $whereOldCaptureVars] = $whereOldResolved;
                    $setup = array_merge($setup, $whereOldSetup);
                    $captureVars = array_merge($captureVars, $whereOldCaptureVars);
                    $action = array_merge($action, $this->l2CacheSyncRenderer->renderCollectionCacheKeyEvictAction(
                        $relationIdLiteral, $paramOrder, $whereOldArgVars, $counter
                    ));
                })(),

                default => null, // FAIL handled by planner validation
            };
        }

        return [$setup, $action, $captureVars];
    }

    /**
     * @param RelationMutation $plan
     * @return array{0:string[],1:string[],2:string[]}
     */
    private function renderBatchRelationMutationCollectionCacheAction(
        MapperIr $mapper,
        StatementIr $statement,
        array $plan,
        int $counter
    ): array {
        $relationId = $plan['relationId'];
        $relationIdLiteral = var_export($relationId, true);
        $batchParam = $plan['batchParam'] ?? '';
        $targetMapId = $plan['targetMapId'];
        $targetMap = $targetMapId !== '' ? $mapper->getResultMap($targetMapId) : null;
        if ($batchParam === '' || $targetMap === null) {
            throw new \RuntimeException(
                "Cached collection relation '{$relationId}' requires deterministic batch invalidation metadata."
            );
        }

        $paramOrder = $plan['paramOrder'];
        $paramColumns = $plan['paramColumns'];
        $targetProperties = $plan['targetProperties'];
        $mutationType = $plan['mutationType'];
        $batchParamVar = '$' . $batchParam;
        $itemVar = '$__colCacheBatchItem' . $counter;
        $fallbackVar = '$__colCacheBatchFallback' . $counter;
        $itemHasNullVar = '$__colCacheBatchHasNull' . $counter;
        $keysVar = '$__colCacheBatchKeys' . $counter;
        $oldKeysVar = '$__colCacheBatchOldKeys' . $counter;
        $resolvedKeyVar = '$__colCacheBatchResolvedKey' . $counter;
        $resolvedOldKeyVar = '$__colCacheBatchResolvedOldKey' . $counter;
        $currentKeyPlan = is_array($targetProperties)
            ? $this->mutationPlanner->planCurrentKey($mapper, $targetMap, $paramOrder, $targetProperties)
            : null;
        $currentResolved = $currentKeyPlan !== null
            ? $this->resolveCollectionCacheResultMapArgVarsFromObjectVar(
                $currentKeyPlan, $mapper, $targetMap, $itemVar, '$__colCacheBatchTargetArg', $counter,
            )
            : null;

        $lookupResolved = null;
        if ($mutationType !== 'link' && $mutationType !== 'insert_batch') {
            $lookupKeyPlan = $this->mutationPlanner->planLookupOldRecovery(
                $mapper, $statement, $targetMap, $paramOrder, $paramColumns,
                is_array($targetProperties) ? $targetProperties : null,
                $plan['targetLookup'],
            );
            $lookupResolved = $lookupKeyPlan !== null
                ? $this->resolveResultMapLookupOldArgVarsFromObjectVar(
                    $lookupKeyPlan, $mapper, $targetMap, $itemVar, $paramOrder, '$__colCacheBatchTargetLookupArg', $counter,
                )
                : null;
        }

        // Planner decides the batch strategy
        $batchPlan = $this->mutationPlanner->planBatchEmission(
            $mapper, $statement, $targetMap, $plan,
            $currentResolved !== null, $lookupResolved !== null, $mutationType,
        );

        $setup = [];
        $setup[] = "{$fallbackVar} = false;";
        $setup[] = "{$keysVar} = [];";
        if ($batchPlan->path === BatchEmissionPath::UPDATE_DUAL) {
            $setup[] = "{$oldKeysVar} = [];";
        }
        $setup[] = "foreach ({$batchParamVar} as {$itemVar}) {";

        // Emit based on planner's strategy — runtime null guards stay here
        match ($batchPlan->path) {
            BatchEmissionPath::UPDATE_DUAL => (function () use (
                &$setup, $currentResolved, $lookupResolved,
                $relationId, $mutationType, $paramOrder,
                $itemHasNullVar, $fallbackVar, $keysVar, $oldKeysVar,
                $resolvedKeyVar, $resolvedOldKeyVar, $relationIdLiteral, $counter,
            ): void {
                [$currentItemSetup, $currentArgVars] = $currentResolved;
                [$lookupItemSetup, $lookupArgVars] = $lookupResolved;
                foreach ($currentItemSetup as $line) {
                    $setup[] = '    ' . $line;
                }
                foreach ($lookupItemSetup as $line) {
                    $setup[] = '    ' . $line;
                }
                $setup[] = "    {$itemHasNullVar} = false;";
                foreach ($paramOrder as $paramName) {
                    $currentArgVar = $currentArgVars[$paramName] ?? null;
                    $lookupArgVar = $lookupArgVars[$paramName] ?? null;
                    if (!is_string($currentArgVar) || $currentArgVar === '' || !is_string($lookupArgVar) || $lookupArgVar === '') {
                        throw new \RuntimeException(
                            "Cached collection relation '{$relationId}' batch mutation '{$mutationType}' requires deterministic old/new key args."
                        );
                    }
                    $setup[] = "    if ({$currentArgVar} === null || {$lookupArgVar} === null) {";
                    $setup[] = "        {$itemHasNullVar} = true;";
                    $setup[] = '    }';
                }
                $setup[] = "    if ({$itemHasNullVar}) {";
                $setup[] = "        {$fallbackVar} = true;";
                $setup[] = '        break;';
                $setup[] = '    }';
                foreach ($this->renderBatchCollectionCacheKeySetCaptureSetup(
                    $relationIdLiteral, $keysVar, $resolvedKeyVar,
                    $paramOrder, $currentArgVars, $counter, 4,
                ) as $line) {
                    $setup[] = $line;
                }
                foreach ($this->renderBatchCollectionCacheKeySetCaptureSetup(
                    $relationIdLiteral, $oldKeysVar, $resolvedOldKeyVar,
                    $paramOrder, $lookupArgVars, $counter + 10000, 4,
                ) as $line) {
                    $setup[] = $line;
                }
            })(),

            BatchEmissionPath::UPDATE_STABLE_CURRENT => $this->emitBatchSingleKeySetLoop(
                $setup, $currentResolved, $relationId, $mutationType,
                $paramOrder, $itemHasNullVar, $fallbackVar, $keysVar,
                $resolvedKeyVar, $relationIdLiteral, $counter, 'current-key',
            ),

            BatchEmissionPath::UPDATE_STABLE_LOOKUP => $this->emitBatchSingleKeySetLoop(
                $setup, $lookupResolved, $relationId, $mutationType,
                $paramOrder, $itemHasNullVar, $fallbackVar, $keysVar,
                $resolvedKeyVar, $relationIdLiteral, $counter, 'lookup-key',
            ),

            BatchEmissionPath::SINGLE_CURRENT => $this->emitBatchSingleKeySetLoop(
                $setup, $currentResolved, $relationId, $mutationType,
                $paramOrder, $itemHasNullVar, $fallbackVar, $keysVar,
                $resolvedKeyVar, $relationIdLiteral, $counter, 'current-key',
            ),

            BatchEmissionPath::SINGLE_LOOKUP => $this->emitBatchSingleKeySetLoop(
                $setup, $lookupResolved, $relationId, $mutationType,
                $paramOrder, $itemHasNullVar, $fallbackVar, $keysVar,
                $resolvedKeyVar, $relationIdLiteral, $counter, 'lookup-key',
            ),
        };
        $setup[] = '}';

        $action = [];
        $action[] = "if ({$fallbackVar}) {";
        $action[] = "    throw new \\RuntimeException('Cached collection relation {$relationId} batch mutation {$mutationType} requires non-null deterministic key values.');";
        $action[] = '} else {';
        $action[] = "    foreach (array_keys({$keysVar}) as {$resolvedKeyVar}) {";
        $action[] = "        \$this->l2CollectionCacheEvict({$relationIdLiteral}, {$resolvedKeyVar});";
        $action[] = '    }';
        if ($batchPlan->path === BatchEmissionPath::UPDATE_DUAL) {
            $action[] = "    foreach (array_keys({$oldKeysVar}) as {$resolvedOldKeyVar}) {";
            $action[] = "        if (!isset({$keysVar}[{$resolvedOldKeyVar}])) {";
            $action[] = "            \$this->l2CollectionCacheEvict({$relationIdLiteral}, {$resolvedOldKeyVar});";
            $action[] = '        }';
            $action[] = '    }';
        }
        $action[] = '}';

        $captureVars = [$fallbackVar, $keysVar];
        if ($batchPlan->path === BatchEmissionPath::UPDATE_DUAL) {
            $captureVars[] = $oldKeysVar;
        }

        return [$setup, $action, $captureVars];
    }

    /**
     * @param string[] $paramOrder
     * @param string[] $setup
     * @param array{string[],array<string,string>}|null $resolved
     */
    private function emitBatchSingleKeySetLoop(
        array &$setup,
        ?array $resolved,
        string $relationId,
        string $mutationType,
        array $paramOrder,
        string $itemHasNullVar,
        string $fallbackVar,
        string $keysVar,
        string $resolvedKeyVar,
        string $relationIdLiteral,
        int $counter,
        string $argKindLabel,
    ): void {
        [$itemSetup, $argVars] = $resolved;
        foreach ($itemSetup as $line) {
            $setup[] = '    ' . $line;
        }
        $setup[] = "    {$itemHasNullVar} = false;";
        foreach ($paramOrder as $paramName) {
            $argVar = $argVars[$paramName] ?? null;
            if (!is_string($argVar) || $argVar === '') {
                throw new \RuntimeException(
                    "Cached collection relation '{$relationId}' batch mutation '{$mutationType}' requires deterministic {$argKindLabel} args."
                );
            }
            $setup[] = "    if ({$argVar} === null) {";
            $setup[] = "        {$itemHasNullVar} = true;";
            $setup[] = '    }';
        }
        $setup[] = "    if ({$itemHasNullVar}) {";
        $setup[] = "        {$fallbackVar} = true;";
        $setup[] = '        break;';
        $setup[] = '    }';
        foreach ($this->renderBatchCollectionCacheKeySetCaptureSetup(
            $relationIdLiteral, $keysVar, $resolvedKeyVar,
            $paramOrder, $argVars, $counter, 4,
        ) as $line) {
            $setup[] = $line;
        }
    }

    /**
     * @return string[]
     */
    private function renderIterableParamSnapshotSetup(string $paramName, int $counter): array
    {
        $paramVar = '$' . $paramName;
        $snapshotVar = '$__colCacheBatchItems' . $counter;
        $sourceVar = '$__colCacheBatchSource' . $counter;

        return [
            "{$snapshotVar} = [];",
            "if (is_iterable({$paramVar})) {",
            "    foreach ({$paramVar} as {$sourceVar}) {",
            "        {$snapshotVar}[] = {$sourceVar};",
            '    }',
            '}',
            "{$paramVar} = {$snapshotVar};",
        ];
    }

    /**
     * @param string[] $paramOrder
     * @param array<string, string> $argVars
     * @return string[]
     */
    private function renderBatchCollectionCacheKeySetCaptureSetup(
        string $relationIdLiteral,
        string $keysVar,
        string $keyVar,
        array $paramOrder,
        array $argVars,
        int $counter,
        int $indent = 0
    ): array {
        $pad = str_repeat(' ', $indent);
        $paramsVar = '$__colCacheParams' . $counter;
        $lines = [];
        $lines[] = "{$pad}{$paramsVar} = [];";
        foreach ($paramOrder as $paramName) {
            $argVar = $argVars[$paramName];
            $paramNameLiteral = var_export($paramName, true);
            $lines[] = "{$pad}{$paramsVar}[{$paramNameLiteral}] = {$argVar};";
        }
        $lines[] = "{$pad}{$keyVar} = \$this->l2CollectionCacheKey({$relationIdLiteral}, {$paramsVar});";
        $lines[] = "{$pad}if ({$keyVar} !== null) {";
        $lines[] = "{$pad}    {$keysVar}[{$keyVar}] = true;";
        $lines[] = "{$pad}}";

        return $lines;
    }

    /**
     * Materialize lookup old-key arg vars from a planner-validated plan.
     *
     * @param string[] $paramOrder
     * @return array{0:string[],1:array<string, string>}|null
     */
    private function resolveResultMapLookupOldArgVarsFromObjectVar(
        LookupOldKeyPlan $plan,
        MapperIr $mapper,
        ResultMapIr $resultMap,
        string $objectVar,
        array $paramOrder,
        string $varPrefix,
        int $counter
    ): ?array {
        $setup = [];
        $lookupArgVars = [];

        foreach ($plan->lookupArgs as $idx => $arg) {
            $expr = $this->renderResultMapObjectReadExpr($mapper, $resultMap, $objectVar, $arg['property'], typeKnown: false);
            if ($expr === null) {
                return null;
            }

            $lookupArgVar = '$__targetLookupArg' . $counter . '_' . $idx;
            $setup[] = "{$lookupArgVar} = is_object({$objectVar}) ? ({$expr}) : null;";
            $lookupArgVars[] = $lookupArgVar;
        }

        $lookupHasNullVar = '$__targetLookupHasNull' . $counter;
        $lookupRowsVar = '$__targetLookupRows' . $counter;
        $lookupRowVar = '$__targetLookupRow' . $counter;
        $setup[] = "{$lookupHasNullVar} = false;";
        foreach ($lookupArgVars as $lookupArgVar) {
            $setup[] = "if ({$lookupArgVar} === null) {";
            $setup[] = "    {$lookupHasNullVar} = true;";
            $setup[] = '}';
        }
        $setup[] = "{$lookupRowVar} = null;";
        $setup[] = "if (!{$lookupHasNullVar}) {";
        $setup[] = "    {$lookupRowsVar} = \$this->dataAccess->{$plan->statementId}(" . implode(', ', $lookupArgVars) . ');';
        $setup[] = "    {$lookupRowVar} = is_array({$lookupRowsVar}) ? ({$lookupRowsVar}[0] ?? null) : null;";
        $setup[] = '}';

        $argVars = [];
        foreach ($paramOrder as $idx => $paramName) {
            $candidates = $plan->rowCandidates[$paramName] ?? null;
            if ($candidates === null || $candidates === []) {
                return null;
            }

            $argVar = $varPrefix . $counter . '_' . $idx;
            $setup[] = "{$argVar} = " . $this->renderLookupRowValueExprFromCandidates($lookupRowVar, $candidates) . ';';
            $argVars[$paramName] = $argVar;
        }

        return [$setup, $argVars];
    }

    /**
     * @param string[] $candidates ordered column candidates (from planner)
     */
    private function renderLookupRowValueExprFromCandidates(string $lookupRowVar, array $candidates): string
    {
        $expr = 'null';
        foreach (array_reverse($candidates) as $candidate) {
            $candidateLiteral = var_export($candidate, true);
            $expr = "is_array({$lookupRowVar}) && array_key_exists({$candidateLiteral}, {$lookupRowVar}) ? {$lookupRowVar}[{$candidateLiteral}] : ({$expr})";
        }

        return $expr;
    }

    /**
     * Materialize non-batch relation mutation current-key arg vars from a planner plan.
     *
     * Uses statement-param resolution (not object-var reads like batch).
     *
     * @return array{0:string[],1:array<string, string>,2:string[]}|null
     */
    private function resolveCurrentArgVarsFromPlan(
        CurrentKeyPlan $plan,
        MapperIr $mapper,
        StatementIr $statement,
        ResultMapIr $resultMap,
        string $varPrefix,
        int $counter,
    ): ?array {
        $paramTypes = $this->resolveMethodParamTypes($mapper, $statement);
        $statementParams = $statement->getParamOrder();
        $objectParam = $this->resolveTypedObjectParamName($paramTypes, ltrim($resultMap->getType(), '\\'));

        $setup = [];
        $argVars = [];
        $captureVars = [];

        foreach (array_keys($plan->paramProperties) as $idx => $paramName) {
            $property = $plan->paramProperties[$paramName];

            $expr = $this->resolveCollectionCacheResultMapParamExpr(
                $mapper, $statementParams, $resultMap, $paramTypes, $objectParam,
                $paramName, $property,
            );
            if ($expr === null) {
                return null;
            }

            $argVar = $varPrefix . $counter . '_' . $idx;
            $setup[] = "{$argVar} = {$expr};";
            $captureVars[] = $argVar;
            $argVars[$paramName] = $argVar;
        }

        return [$setup, $argVars, $captureVars];
    }

    /**
     * Materialize non-batch relation mutation lookup old-key arg vars from a planner plan.
     *
     * Uses statement-param resolution for lookup args and pre-computed candidates for row extraction.
     *
     * @param string[] $paramOrder
     * @return array{0:string[],1:array<string, string>,2:string[]}|null
     */
    private function resolveLookupOldArgVarsFromPlan(
        LookupOldKeyPlan $plan,
        MapperIr $mapper,
        StatementIr $statement,
        ResultMapIr $resultMap,
        array $paramOrder,
        string $varPrefix,
        int $counter,
    ): ?array {
        $paramTypes = $this->resolveMethodParamTypes($mapper, $statement);
        $statementParams = $statement->getParamOrder();
        $objectParam = $this->resolveTypedObjectParamName($paramTypes, ltrim($resultMap->getType(), '\\'));

        $setup = [];
        $captureVars = [];
        $lookupArgVars = [];

        foreach ($plan->lookupArgs as $idx => $arg) {
            $expr = $this->resolveCollectionCacheResultMapParamExpr(
                $mapper, $statementParams, $resultMap, $paramTypes, $objectParam,
                $arg['paramName'], $arg['property'],
            );
            if ($expr === null) {
                return null;
            }

            $lookupArgVar = '$__targetLookupArg' . $counter . '_' . $idx;
            $setup[] = "{$lookupArgVar} = {$expr};";
            $lookupArgVars[] = $lookupArgVar;
        }

        $lookupHasNullVar = '$__targetLookupHasNull' . $counter;
        $lookupRowsVar = '$__targetLookupRows' . $counter;
        $lookupRowVar = '$__targetLookupRow' . $counter;
        $setup[] = "{$lookupHasNullVar} = false;";
        foreach ($lookupArgVars as $lookupArgVar) {
            $setup[] = "if ({$lookupArgVar} === null) {";
            $setup[] = "    {$lookupHasNullVar} = true;";
            $setup[] = '}';
        }
        $setup[] = "{$lookupRowVar} = null;";
        $setup[] = "if (!{$lookupHasNullVar}) {";
        $setup[] = "    {$lookupRowsVar} = \$this->dataAccess->{$plan->statementId}(" . implode(', ', $lookupArgVars) . ');';
        $setup[] = "    {$lookupRowVar} = is_array({$lookupRowsVar}) ? ({$lookupRowsVar}[0] ?? null) : null;";
        $setup[] = '}';

        $argVars = [];
        foreach ($paramOrder as $idx => $paramName) {
            $candidates = $plan->rowCandidates[$paramName] ?? null;
            if ($candidates === null || $candidates === []) {
                return null;
            }

            $argVar = $varPrefix . $counter . '_' . $idx;
            $setup[] = "{$argVar} = " . $this->renderLookupRowValueExprFromCandidates($lookupRowVar, $candidates) . ';';
            $captureVars[] = $argVar;
            $argVars[$paramName] = $argVar;
        }

        return [$setup, $argVars, $captureVars];
    }

    /**
     * Materialize CRUD current-key arg vars from explicit per-param source plan.
     *
     * No try-chain — planner has already selected the exact source kind.
     *
     * @return array{0:string[],1:array<string, string>,2:string[]}|null
     */
    private function resolveCrudCurrentArgVars(
        CrudCurrentKeyPlan $plan,
        MapperIr $mapper,
        ResultMapIr $resultMap,
        string $varPrefix,
        int $counter,
    ): ?array {
        $setup = [];
        $argVars = [];
        $captureVars = [];

        foreach ($plan->paramSources as $idx => $source) {
            $expr = match ($source['sourceKind']) {
                CrudCurrentKeySourceKind::SCALAR_PARAM => '$' . $source['sourceParam'],
                CrudCurrentKeySourceKind::RESULT_MAP_OBJECT_READ => $this->renderResultMapObjectReadExpr(
                    $mapper, $resultMap, '$' . $source['sourceParam'], $source['property'],
                ),
                CrudCurrentKeySourceKind::WRITE_MAP_OBJECT_READ => $this->renderWriteMapObjectReadExpr(
                    '$' . $source['sourceParam'], $source['property'],
                ),
            };

            if ($expr === null) {
                return null;
            }

            $argVar = $varPrefix . $counter . '_' . $idx;
            $setup[] = "{$argVar} = {$expr};";
            $captureVars[] = $argVar;
            $argVars[$source['paramName']] = $argVar;
        }

        return [$setup, $argVars, $captureVars];
    }

    /**
     * Materialize CRUD WHERE old-key arg vars from a planner plan.
     *
     * Exactly-first-match semantics: for each param, takes the first
     * token that resolves to a non-null expression and stops.
     *
     * @return array{0:string[],1:array<string, string>,2:string[]}|null
     */
    private function resolveCrudWhereOldArgVars(
        WhereOldKeyPlan $plan,
        MapperIr $mapper,
        StatementIr $statement,
        ResultMapIr $resultMap,
        string $varPrefix,
        int $counter,
    ): ?array {
        $setup = [];
        $argVars = [];
        $captureVars = [];

        foreach (array_keys($plan->paramTokens) as $idx => $paramName) {
            $tuples = $plan->paramTokens[$paramName];
            $expr = null;

            foreach ($tuples as $tuple) {
                $expr = $this->resolveStatementParamTokenExpr($mapper, $statement, $resultMap, $tuple['token']);
                if ($expr !== null) {
                    break; // first-match: take first resolvable token
                }
            }

            if ($expr === null) {
                return null;
            }

            $argVar = $varPrefix . $counter . '_' . $idx;
            $setup[] = "{$argVar} = {$expr};";
            $captureVars[] = $argVar;
            $argVars[$paramName] = $argVar;
        }

        return [$setup, $argVars, $captureVars];
    }

    /**
     * Materialize current-key arg vars from a planner-validated plan.
     *
     * @return array{0:string[],1:array<string, string>}|null
     */
    private function resolveCollectionCacheResultMapArgVarsFromObjectVar(
        CurrentKeyPlan $plan,
        MapperIr $mapper,
        ResultMapIr $resultMap,
        string $objectVar,
        string $varPrefix,
        int $counter,
    ): ?array {
        $setup = [];
        $argVars = [];

        foreach (array_keys($plan->paramProperties) as $idx => $paramName) {
            $property = $plan->paramProperties[$paramName];

            $expr = $this->renderResultMapObjectReadExpr($mapper, $resultMap, $objectVar, $property, typeKnown: false);
            if ($expr === null) {
                return null;
            }

            $argVar = $varPrefix . $counter . '_' . $idx;
            $setup[] = "{$argVar} = is_object({$objectVar}) ? ({$expr}) : null;";
            $argVars[$paramName] = $argVar;
        }

        return [$setup, $argVars];
    }

    /**
     * @param string[] $statementParams
     * @param array<string, ?string> $paramTypes
     */
    private function resolveCollectionCacheResultMapParamExpr(
        MapperIr $mapper,
        array $statementParams,
        ResultMapIr $resultMap,
        array $paramTypes,
        ?string $objectParam,
        string $paramName,
        string $property
    ): ?string {
        $expr = null;
        if (in_array($paramName, $statementParams, true)) {
            $expr = $this->resolveDirectResultMapParamExpr($mapper, $resultMap, $paramName, $property, $paramTypes);
        }
        if ($expr === null && !str_contains($property, '.') && in_array($property, $statementParams, true)) {
            $expr = $this->resolveDirectResultMapParamExpr($mapper, $resultMap, $property, $property, $paramTypes);
        }
        if ($expr === null && $objectParam !== null) {
            $expr = $this->renderResultMapObjectReadExpr($mapper, $resultMap, '$' . $objectParam, $property);
        }

        return $expr;
    }

    private function resolveStatementParamTokenExpr(
        MapperIr $mapper,
        StatementIr $statement,
        ResultMapIr $resultMap,
        string $token
    ): ?string {
        $root = $this->context->rootParamName($token);
        if (!in_array($token, $statement->getParamNames(), true)) {
            return null;
        }

        $paramTypes = $this->resolveMethodParamTypes($mapper, $statement);
        $typeName = $paramTypes[$root] ?? null;
        if ($root === $token) {
            if (array_key_exists($root, $paramTypes)) {
                return $typeName === null ? '$' . $root : null;
            }

            $objectParam = $this->resolveTypedObjectParamName($paramTypes, ltrim($resultMap->getType(), '\\'));
            if ($objectParam === null) {
                return null;
            }

            $writeMap = $this->resolveWriteMap($mapper, $statement);
            $writeMapColumns = WriteMapColumnPlanner::plan($mapper, $writeMap);
            $writeProperty = WriteMapPropertyMatcher::propertyForToken($writeMapColumns, $token);
            if (!is_string($writeProperty) || $writeProperty === '') {
                return null;
            }

            return $this->renderWriteMapObjectReadExpr('$' . $objectParam, $writeProperty);
        }

        $property = substr($token, strlen($root) + 1);
        if ($property === '') {
            return null;
        }
        if ($typeName === ltrim($resultMap->getType(), '\\')) {
            $property = $this->normalizeStatementObjectTokenProperty($mapper, $statement, $resultMap, $property);
            if ($property === null) {
                return null;
            }
            return $this->renderResultMapObjectReadExpr($mapper, $resultMap, '$' . $root, $property);
        }

        $property = $this->normalizeStatementTokenProperty($mapper, $statement, $resultMap, $property);
        if ($property === null) {
            return null;
        }

        return $this->renderWriteMapObjectReadExpr('$' . $root, $property);
    }

    private function relationIdFromLiteral(string $relationIdLiteral): string
    {
        return stripslashes(trim($relationIdLiteral, "'"));
    }

    /**
     * Build a PHP guard expression from planner-provided guard field names.
     *
     * @param string[] $guardFields
     */
    private function renderGuardExprFromFields(array $guardFields): string
    {
        return implode(' && ', array_map(
            static fn(string $name): string => '!array_key_exists(' . var_export($name, true) . ', $fields)',
            $guardFields
        ));
    }

    /**
     * Convert planner's CurrentKeyMode + guardFields to the stableExpr string
     * that emission helpers (renderDynamicFieldsMutationGuardSetup, renderGuardedCurrentKeyAction) expect.
     *
     * @param string[]|null $guardFields
     */
    private function currentKeyModeToStableExpr(CurrentKeyMode $mode, ?array $guardFields): ?string
    {
        return match ($mode) {
            CurrentKeyMode::STABLE => 'true',
            CurrentKeyMode::GUARDED => $this->renderGuardExprFromFields($guardFields ?? []),
            CurrentKeyMode::UNAVAILABLE => null,
        };
    }

    /**
     * @return string[]
     */
    private function renderDynamicFieldsMutationGuardSetup(
        ?string $stableExpr,
        string $relationIdLiteral,
        ?string $snapshotVar = null
    ): array {
        if ($stableExpr === null || $stableExpr === 'true') {
            return [];
        }

        $relationId = $this->relationIdFromLiteral($relationIdLiteral);
        $message = var_export(
            "Cached collection relation '{$relationId}' requires deterministic old-key source when dynamic fields mutate collection key.",
            true
        );

        if ($snapshotVar !== null) {
            return [
                "if (!is_array({$snapshotVar}) && !({$stableExpr})) {",
                "    throw new \\RuntimeException({$message});",
                '}',
            ];
        }

        return [
            "if (!({$stableExpr})) {",
            "    throw new \\RuntimeException({$message});",
            '}',
        ];
    }

    /**
     * @param string[] $paramOrder
     * @param array<string, string> $argVars
     * @return string[]
     */
    private function renderGuardedCurrentKeyAction(
        string $stableExpr,
        string $relationIdLiteral,
        array $paramOrder,
        array $argVars,
        int $counter,
        int $indent = 0
    ): array {
        if ($stableExpr === 'true') {
            return $this->l2CacheSyncRenderer->renderCollectionCacheKeyEvictAction(
                $relationIdLiteral,
                $paramOrder,
                $argVars,
                $counter,
                $indent
            );
        }

        $lines = [];
        $pad = str_repeat(' ', $indent);
        $runtimeIndent = $indent + 4;
        $runtimePad = str_repeat(' ', $runtimeIndent);
        $relationId = $this->relationIdFromLiteral($relationIdLiteral);

        $lines[] = "{$pad}if ({$stableExpr}) {";
        foreach ($this->l2CacheSyncRenderer->renderCollectionCacheKeyEvictAction(
            $relationIdLiteral,
            $paramOrder,
            $argVars,
            $counter,
            $runtimeIndent
        ) as $line) {
            $lines[] = $line;
        }
        $lines[] = "{$pad}} else {";
        $lines[] = "{$runtimePad}throw new \\RuntimeException(" . var_export(
            "Cached collection relation '{$relationId}' requires deterministic old-key source when dynamic fields mutate collection key.",
            true
        ) . ');';
        $lines[] = "{$pad}}";

        return $lines;
    }

    private function failCollectionCacheMutation(string $relationId, string $context): never
    {
        throw new \RuntimeException(
            "Cached collection relation '{$relationId}' requires deterministic collection-key invalidation for {$context}."
        );
    }

    /**
     * @param array<string, ?string> $paramTypes
     */
    private function resolveDirectResultMapParamExpr(
        MapperIr $mapper,
        ResultMapIr $resultMap,
        string $paramName,
        string $property,
        array $paramTypes
    ): ?string {
        $typeName = $paramTypes[$paramName] ?? null;
        if ($typeName === null) {
            return '$' . $paramName;
        }

        if ($typeName !== ltrim($resultMap->getType(), '\\')) {
            return null;
        }

        return $this->renderResultMapObjectReadExpr($mapper, $resultMap, '$' . $paramName, $property);
    }

    private function renderResultMapObjectReadExpr(
        MapperIr $mapper,
        ResultMapIr $resultMap,
        string $objectVar,
        string $property,
        bool $typeKnown = true
    ): ?string {
        if (str_contains($property, '.')) {
            [$root, $child] = explode('.', $property, 2);
            $embeddable = $resultMap->findEmbeddable($root);
            if ($embeddable === null) {
                return null;
            }

            $embeddableMap = $mapper->getEmbeddableMap($embeddable->getMapId());
            if ($embeddableMap === null) {
                return null;
            }

            $rootExpr = $this->context->renderMappedRead($mapper, $resultMap, $objectVar, $root, $typeKnown);
            $tempVar = '$__emb' . $this->embeddableCounter++;
            $childExpr = $this->renderEmbeddableObjectReadExpr($mapper, $embeddableMap, $tempVar, $child, $typeKnown);

            return "(($tempVar = {$rootExpr}) === null ? null : {$childExpr})";
        }

        return $this->context->renderMappedRead($mapper, $resultMap, $objectVar, $property, $typeKnown);
    }

    private function renderEmbeddableObjectReadExpr(
        MapperIr $mapper,
        EmbeddableMapIr $embeddableMap,
        string $objectVar,
        string $property,
        bool $typeKnown
    ): string {
        if (str_contains($property, '.')) {
            [$root, $child] = explode('.', $property, 2);
            $tempVar = '$__emb' . $this->embeddableCounter++;
            $rootExpr = $this->renderEmbeddableObjectReadExpr($mapper, $embeddableMap, $objectVar, $root, $typeKnown);
            $childExpr = $this->renderEmbeddableObjectReadExpr($mapper, $embeddableMap, $tempVar, $child, $typeKnown);

            return "(($tempVar = {$rootExpr}) === null ? null : {$childExpr})";
        }

        return $this->context->renderMappedRead($mapper, $embeddableMap, $objectVar, $property, $typeKnown);
    }

    /**
     * @return array<string, ?string>
     */
    private function resolveMethodParamTypes(MapperIr $mapper, StatementIr $statement): array
    {
        $method = $this->context->getInterfaceMethod($mapper, $statement->getId());
        if ($method === null) {
            return [];
        }

        $paramTypes = [];
        foreach ($method->getParameters() as $param) {
            $paramType = $param->getType();
            if (!$paramType instanceof \ReflectionNamedType || $paramType->isBuiltin()) {
                $paramTypes[$param->getName()] = null;
                continue;
            }
            $paramTypes[$param->getName()] = ltrim($paramType->getName(), '\\');
        }

        return $paramTypes;
    }

    /**
     * @param array<string, ?string> $paramTypes
     */
    private function resolveTypedObjectParamName(array $paramTypes, string $normalizedType): ?string
    {
        foreach ($paramTypes as $name => $typeName) {
            if ($typeName === $normalizedType) {
                return $name;
            }
        }

        return null;
    }

    /**
     * @return array{0:string[],1:string,2:string[]}|null
     */
    private function resolveResultMapSnapshotVar(
        MapperIr $mapper,
        StatementIr $statement,
        ResultMapIr $resultMap,
        int $counter
    ): ?array {
        $idColumns = $resultMap->getIdColumns();
        $idProperties = $resultMap->getIdProperties();
        if ($idColumns === [] || count($idColumns) !== count($idProperties)) {
            return null;
        }

        $paramTypes = $this->resolveMethodParamTypes($mapper, $statement);
        $statementParams = $statement->getParamOrder();
        $objectParam = $this->resolveTypedObjectParamName($paramTypes, ltrim($resultMap->getType(), '\\'));
        $setup = [];
        $parts = [];

        foreach ($idColumns as $idx => $column) {
            $property = $idProperties[$idx] ?? null;
            if (!is_string($property) || $property === '') {
                return null;
            }

            $expr = null;
            if ($objectParam !== null) {
                $expr = $this->renderResultMapObjectReadExpr($mapper, $resultMap, '$' . $objectParam, $property);
            }
            if ($expr === null) {
                foreach (array_values(array_unique([$property, $column])) as $candidate) {
                    if (!in_array($candidate, $statementParams, true)) {
                        continue;
                    }
                    $expr = $this->resolveDirectResultMapParamExpr(
                        $mapper,
                        $resultMap,
                        $candidate,
                        $property,
                        $paramTypes
                    );
                    if ($expr !== null) {
                        break;
                    }
                }
            }
            if ($expr === null) {
                return null;
            }

            $valueVar = '$__targetKeyPart' . $counter . '_' . $idx;
            $setup[] = "{$valueVar} = {$expr};";
            $parts[] = $valueVar;
        }

        $keyExpr = $this->context->renderKeyExpr($parts);
        $keyVar = '$__targetKey' . $counter;
        $snapshotVar = '$__targetSnapshot' . $counter;
        $typeLiteral = var_export(ltrim($resultMap->getType(), '\\'), true);
        $setup[] = "{$keyVar} = {$keyExpr};";
        $setup[] = "{$snapshotVar} = {$keyVar} !== null ? \$this->snapshotStore->get({$typeLiteral}, {$keyVar}) : null;";

        return [$setup, $snapshotVar, [$snapshotVar]];
    }

    /**
     * @param string[] $paramOrder
     * @param array<string, string> $properties
     * @param array<string,string> $paramColumns
     * @return array{0:string[],1:array<string, string>,2:string[]}|null
     */
    private function resolveCollectionCacheSnapshotArgVars(
        array $paramOrder,
        array $properties,
        array $paramColumns,
        string $snapshotVar,
        string $varPrefix,
        int $counter
    ): ?array {
        $setup = [];
        $argVars = [];
        $captureVars = [];

        foreach ($paramOrder as $idx => $paramName) {
            $property = $properties[$paramName] ?? null;
            if (!is_string($property) || $property === '') {
                return null;
            }

            $column = $paramColumns[$paramName] ?? null;
            if (!is_string($column) || $column === '') {
                return null;
            }

            $snapshotExpr = $this->renderSnapshotLookupExpr($property, $column, $snapshotVar);
            if ($snapshotExpr === null) {
                return null;
            }

            $argVar = $varPrefix . $counter . '_' . $idx;
            $setup[] = "{$argVar} = {$snapshotExpr};";
            $captureVars[] = $argVar;
            $argVars[$paramName] = $argVar;
        }

        return [$setup, $argVars, $captureVars];
    }

    private function renderWriteMapObjectReadExpr(string $objectVar, string $property): ?string
    {
        if (str_contains($property, '.')) {
            [$root, $child] = explode('.', $property, 2);
            $rootExpr = $this->renderWriteMapObjectReadExpr($objectVar, $root);
            if ($rootExpr === null) {
                return null;
            }

            $tempVar = '$__emb' . $this->embeddableCounter++;
            $childExpr = $this->renderWriteMapObjectReadExpr($tempVar, $child);
            if ($childExpr === null) {
                return null;
            }

            return "(($tempVar = {$rootExpr}) === null ? null : {$childExpr})";
        }

        return $this->context->renderReflectionReadExpr($objectVar, $property);
    }

    private function renderSnapshotLookupExpr(string $property, string $column, string $snapshotVar): ?string
    {
        $candidates = [];
        if ($property !== '' && !str_contains($property, '.')) {
            $candidates[] = $property;
        }
        if ($column !== '' && !in_array($column, $candidates, true)) {
            $candidates[] = $column;
        }
        if ($candidates === []) {
            return null;
        }

        $expr = 'null';
        for ($idx = count($candidates) - 1; $idx >= 0; $idx--) {
            $keyExpr = var_export($candidates[$idx], true);
            $expr = "(is_array({$snapshotVar}) && array_key_exists({$keyExpr}, {$snapshotVar}) ? {$snapshotVar}[{$keyExpr}] : {$expr})";
        }

        return $expr;
    }

    private function normalizeStatementTokenProperty(
        MapperIr $mapper,
        StatementIr $statement,
        ResultMapIr $resultMap,
        string $property
    ): ?string {
        $writeMap = $this->resolveWriteMap($mapper, $statement);
        $writeMapColumns = [];
        if ($writeMap !== null && $this->normalizeClassName($writeMap->getType()) === ltrim($resultMap->getType(), '\\')) {
            $writeMapColumns = WriteMapColumnPlanner::plan($mapper, $writeMap);
        }

        return ResultMapTokenPropertyResolver::normalize($resultMap, $writeMapColumns, $property);
    }

    private function normalizeStatementObjectTokenProperty(
        MapperIr $mapper,
        StatementIr $statement,
        ResultMapIr $resultMap,
        string $property
    ): ?string {
        $writeMap = $this->resolveWriteMap($mapper, $statement);
        $writeMapColumns = [];
        if ($writeMap !== null && $this->normalizeClassName($writeMap->getType()) === ltrim($resultMap->getType(), '\\')) {
            $writeMapColumns = WriteMapColumnPlanner::plan($mapper, $writeMap);
        }

        return ResultMapTokenPropertyResolver::normalizeOrOriginal($resultMap, $writeMapColumns, $property);
    }

    private function resolveWriteMap(MapperIr $mapper, StatementIr $statement): ?WriteMapIr
    {
        $writeMapId = $statement->getWriteMapId();
        if ($writeMapId === null) {
            return null;
        }

        return $mapper->getWriteMap($writeMapId);
    }

    private function normalizeClassName(string $name): string
    {
        return ltrim($name, '\\');
    }
}
