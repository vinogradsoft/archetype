<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Renderer;

use Archetype\Codegen\Generator\CodeWriter;
use Archetype\Codegen\Generator\GeneratedNames;
use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Generator\Planner\StatementReadPlan;
use Archetype\Codegen\Ir\StatementIr;

/** @internal Generate object hydration, identity lookup and transaction-aware cursor handling. */
final readonly class MappedSelectRenderer
{
    public function __construct(
        private GeneratorContext $context,
        private RelationCodeRenderer $relationRenderer,
        private IdentityMapRenderer $identityMapRenderer,
    ) {}

    public function render(
        StatementIr $statement,
        StatementReadPlan $plan,
        string $signature,
        string $args,
        string $returnDecl,
        string $objectConstructorShort,
    ): string {
        $methodName = $statement->getId();
        $resultMap = $plan->map ?? throw new \LogicException("Missing result map for '{$methodName}'");
        $relations = $plan->relations;
        $shareRows = $plan->shareRows;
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
        $identityEnabled = $plan->tracksIdentity;
        $dependencies = ['mapper' => ['self', '$this']];
        $guard = '';
        if ($identityEnabled && $plan->stream) {
            // The cursor opens now, but a caller may resume it after a rollback.
            $tx = GeneratedNames::localVariable($statement, '__readTx');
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
            if ($plan->stream) {
                $args = $identityEnabled ? '$row, $__scope?->executor' : '$row';
                $loop = <<<PHP
            foreach (\$data as \$row) {
{$guard}                yield \$mapper->{$hydrate}({$args});
            }
PHP;
                $header = StreamMethodRenderer::render($header, $source, $loop, $dependencies);
            } else {
                $header .= "\n        \$data = {$source};\n";
                $header .= CodeWriter::fromLines($this->relationRenderer->renderHydrateRows($statement, '$data', '$items', 8));
                $header .= "\n        return \$items;\n    }";
            }
            $header .= $relations !== null
                ? "\n\n    private function {$hydrate}(iterable \$data): array\n    {"
                : "\n\n    private function {$hydrate}(array \$row{$txParam}): object\n    {";
        } elseif ($relations !== null || (!$plan->stream && $plan->collection)) {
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
        $stream = !$shareRows && $plan->stream;
        $refresh = '';
        $isCollection = !$shareRows && $plan->collection;
        $bindings = $plan->lookup;
        // A lookup runs before the SQL call, while all arguments are still live.
        $transaction = $bindings === [] ? '$__readTx' : GeneratedNames::localVariable($statement, '__readTx');
        $register = $readTx = '';
        $locked = $plan->locked;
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
                return StreamMethodRenderer::render($header, $source, $loop, $inputs);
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
            return StreamMethodRenderer::render($header, $source, $loop, $dependencies);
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
            $key = GeneratedNames::localVariable($statement, '__lookupKey');
            $existing = GeneratedNames::localVariable($statement, '__existing');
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
                $cached = GeneratedNames::localVariable($statement, '__cachedRow');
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
}
