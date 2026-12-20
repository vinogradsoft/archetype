<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Renderer;

use Archetype\Codegen\Generator\CodeWriter;
use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Generator\MethodScope;
use Archetype\Codegen\Generator\StatementParameters;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Php\GeneratedNames;
use Archetype\Codegen\Planning\MapperReadPlan;
use Archetype\Codegen\Planning\MapperWritePlan;
use Archetype\Codegen\Planning\StatementReadPlan;
use Archetype\Codegen\Planning\WriteGraphPlan;

final readonly class MapperMethodRenderer
{
    private ScalarSelectRenderer $scalars;
    private MappedSelectRenderer $objects;

    public function __construct(
        private GeneratorContext $context,
        private MappedStateRenderer $access,
        MapperReadPlan $reads,
        private MapperWritePlan $writes,
        private L2CacheSyncRenderer $l2CacheSyncRenderer,
        IdentityMapRenderer $identityMapRenderer,
    ) {
        $this->scalars = new ScalarSelectRenderer($context);
        $this->objects = new MappedSelectRenderer($context, $reads, $identityMapRenderer);
    }

    public function render(
        StatementIr $statement,
        MapperIr $mapper,
        ?StatementReadPlan $read,
        string $objectConstructorShort,
        WriteGraphPlan $graph,
    ): string {
        $methodName = $statement->getId();
        $parameters = $this->context->parameters[$methodName];

        $returnDecl = $this->context->renderReturnDecl($statement);
        if ($statement->getKind() === StatementIr::KIND_SELECT) {
            if ($read === null) {
                throw new \LogicException("Missing read plan for '{$methodName}'");
            }
            return $read->map === null
                ? $this->scalars->render($statement, $parameters, $returnDecl, $read->stream)
                : $this->objects->render($statement, $read, $parameters, $returnDecl, $objectConstructorShort);
        }

        $signature = $parameters->declaration;
        $scope = $parameters->scope();
        $body = $this->renderDmlBody($mapper, $statement, $parameters, $scope);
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
                $body = "        {$return}\$this->{$helper}({$parameters->arguments});";
                $scope = $parameters->scope();
            }
            $tx = $scope->fresh('__tx');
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

    private function renderDmlBody(
        MapperIr $mapper,
        StatementIr $statement,
        StatementParameters $parameters,
        MethodScope $scope,
    ): string {
        $type = $statement->getReturnType() ?? 'mixed';
        $result = $scope->fresh('result');
        $returning = $statement->getReturning();
        $evictions = new CollectionMutationRenderer(
            $this->context, $this->access, $this->writes->direct, $this->l2CacheSyncRenderer, $scope,
        );
        [$before, $after, $snapshots] = $evictions->render($statement, $mapper);
        $args = $snapshots === [] ? $parameters->arguments : $parameters->forward($snapshots);
        $writer = new CodeWriter(baseIndent: 8);
        $parameter = $statement->getSelectKey()?->getKeyFromParam();
        $provided = $parameter === null ? null : $this->renderScalarKey($writer, $scope, $statement, '$' . $parameter);
        $writer->addLines($before);
        $checkCount = $after !== [] && $statement->getKind() !== StatementIr::KIND_INSERT;
        $assign = $type === 'void' && $returning === null && !$checkCount ? '' : "{$result} = ";
        $writer->line("{$assign}\$this->dataAccess->{$statement->getId()}({$args});");
        if ($checkCount) {
            $writer->line("if ({$result}['rowCount'] > 0) {");
            $writer->indent(static fn(CodeWriter $writer) => $writer->addLines($after));
            $writer->line('}');
        } else {
            $writer->addLines($after);
        }

        if ($returning === '*') {
            $this->renderReturningRows($writer, $scope, $mapper, $statement, $result);
        } elseif ($returning !== null || $statement->getSelectKey() !== null || $statement->requiresLastInsertId()) {
            $this->renderInsertKey($writer, $scope, $statement, $args, $result, $provided);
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
        MethodScope $scope,
        MapperIr $mapper,
        StatementIr $statement,
        string $result,
    ): void {
        $type = $statement->getReturnType();
        $mapId = $statement->getResultMapId();
        $map = $mapId === null ? null : $mapper->getResultMap($mapId);
        $rows = $scope->fresh('rows');
        $row = $scope->fresh('row');
        $writer->line("{$rows} = {$result}['rows'];");

        if ($type === 'iterable' || ($map !== null && $type === 'array')) {
            if ($map === null) {
                $writer->line("return {$rows};");
                return;
            }
            $items = $scope->fresh('items');
            $builder = $this->context->methods($map)->build;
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
            $builder = $this->context->methods($map)->build;
            $writer->line("return \$this->objectConstructor->{$builder}({$row});");
        } else {
            $hydrator = $this->context->methods($map)->hydrate;
            foreach ($this->writes->keys[$statement->getId()] ?? [] as $assignment) {
                $writer->addLines($this->access->renderKeyAssignment($statement, $assignment, '$' . $target, null));
            }
            $writer->line("\$this->objectConstructor->{$hydrator}(\${$target}, {$row});");
            $writer->line($type === 'void' ? 'return;' : "return \${$target};");
        }
    }

    private function renderInsertKey(
        CodeWriter $writer,
        MethodScope $scope,
        StatementIr $statement,
        string $args,
        string $result,
        ?string $provided,
    ): void {
        $key = $statement->getSelectKey();
        $value = $provided;
        if ($statement->getReturning() !== null) {
            $row = $scope->fresh('row');
            $writer->line("{$row} = {$result}['rows'][0] ?? null;");
            $value = $this->renderScalarKey($writer, $scope, $statement, "{$row} === null ? null : reset({$row})");
        } elseif ($provided !== null || ($key !== null && $key->getSql() !== '')) {
            // An ignored insert must never pick up a key from an earlier row.
            $writer->line("if ({$result}['rowCount'] === 0) {");
            $writer->line('    ' . $this->missingKeyAction($statement));
            $writer->line('}');
            if ($provided === null) {
                $row = $scope->fresh('row');
                $query = GeneratedNames::selectKey($statement->getId());
                $writer->line("{$row} = \$this->dataAccess->{$query}({$args})[0] ?? null;");
                $value = $this->renderScalarKey($writer, $scope, $statement, "{$row} === null ? null : reset({$row})");
            }
        } else {
            $value = $this->renderScalarKey($writer, $scope, $statement, "{$result}['lastInsertId']");
        }
        $target = $key?->getKeyParam();
        if ($target !== null) {
            foreach ($this->writes->keys[$statement->getId()] ?? [] as $assignment) {
                $writer->addLines($this->access->renderKeyAssignment($statement, $assignment, '$' . $target, $value));
            }
        }
        $writer->line("return {$value};");
    }

    private function missingKeyAction(StatementIr $statement): string
    {
        return $statement->returnAllowsNull()
            ? 'return null;'
            : "throw new \\RuntimeException('No key returned for {$statement->getId()}');";
    }

    private function renderScalarKey(CodeWriter $writer, MethodScope $scope, StatementIr $statement, string $source): string
    {
        $value = $scope->fresh('value');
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
        $cast = $scope->fresh('cast');
        $writer->line("{$cast} = ({$type}){$value};");
        $writer->line("if ((string){$cast} !== (string){$value}) {");
        $writer->line("    throw new \\UnexpectedValueException('Conversion changes identity for {$statement->getId()}');");
        $writer->line('}');
        return $cast;
    }
}
