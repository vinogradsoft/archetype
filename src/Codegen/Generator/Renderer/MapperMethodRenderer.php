<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Renderer;

use Archetype\Codegen\Generator\CodeWriter;
use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Generator\MethodScope;
use Archetype\Codegen\Generator\PhpLiteral;
use Archetype\Codegen\Generator\StatementParameters;
use Archetype\Codegen\Php\GeneratedNames;
use Archetype\Codegen\Planning\CompiledDml;
use Archetype\Codegen\Planning\CompiledSelect;
use Archetype\Codegen\Planning\DmlResult;

final readonly class MapperMethodRenderer
{
    private ScalarSelectRenderer $scalars;
    private MappedSelectRenderer $objects;

    public function __construct(
        private GeneratorContext $context,
        private MappedStateRenderer $access,
        private L2CacheSyncRenderer $l2CacheSyncRenderer,
        IdentityMapRenderer $identityMapRenderer,
    ) {
        $this->scalars = new ScalarSelectRenderer($context);
        $this->objects = new MappedSelectRenderer($context, $identityMapRenderer);
    }

    public function render(CompiledSelect|CompiledDml $statement, string $objectConstructorShort): string
    {
        $methodName = $statement->id;
        $parameters = $this->context->parameters($statement);
        $returnDecl = $this->context->renderReturnDecl($statement);
        if ($statement instanceof CompiledSelect) {
            return $statement->map === null
                ? $this->scalars->render($statement, $parameters, $returnDecl)
                : $this->objects->render($statement, $parameters, $returnDecl, $objectConstructorShort);
        }

        $signature = $parameters->declaration;
        $scope = $parameters->scope();
        $body = $this->renderDmlBody($statement, $parameters, $scope);
        $guards = '';
        foreach ($statement->requiredProperties as $argument => $properties) {
            $mask = WriteStateRenderer::renderFieldMask($properties);
            $require = "\$this->snapshotStore->requireLoaded(\${$argument}, {$mask});";
            $guards .= $statement->signature->parameters[$argument]->allowsNull
                ? "        if (\${$argument} !== null) {\n            {$require}\n        }\n"
                : "        {$require}\n";
        }
        if ($statement->invalidatesLookups) {
            $inner = '';
            $helper = $statement->helper;
            if ($helper !== null) {
                $inner = <<<PHP


    private function {$helper}({$signature}){$returnDecl}
    {
{$body}
    }
PHP;
                $return = $statement->returnType === 'void' ? '' : 'return ';
                $body = "        {$return}\$this->{$helper}({$parameters->arguments});";
                $scope = $parameters->scope();
            }
            $invalidate = $scope->fresh('__invalidate');
            $targets = PhpLiteral::renderStringList(array_keys($this->context->mapping->writes->graph->lookupWriteTargets));
            $client = var_export($statement->client, true);
            $body = '    ' . str_replace("\n", "\n    ", $body);
            return <<<PHP
    public function {$methodName}({$signature}){$returnDecl}
    {
{$guards}        {$invalidate} = \$this->context->prepareInvalidation({$targets}, \$this->dataAccess->transactionExecutor({$client}));
        try {
{$body}
        } finally {
            if ({$invalidate} !== null) {
                {$invalidate}();
            }
        }
    }{$inner}
PHP;
        }
        return <<<PHP
    public function {$methodName}({$signature}){$returnDecl}
    {
{$guards}{$body}
    }
PHP;
    }

    private function renderDmlBody(
        CompiledDml $statement,
        StatementParameters $parameters,
        MethodScope $scope,
    ): string {
        $result = $scope->fresh('result');
        $evictions = new CollectionMutationRenderer(
            $this->context, $this->access, $this->l2CacheSyncRenderer, $scope,
        );
        [$before, $after, $snapshots] = $evictions->renderDirect($statement);
        $args = $snapshots === [] ? $parameters->arguments : $parameters->forward($snapshots);
        $writer = new CodeWriter(baseIndent: 8);
        $parameter = $statement->insert?->selectKey?->keyFromParam;
        $provided = $parameter === null ? null : $this->renderScalarKey($writer, $scope, $statement, '$' . $parameter);
        $singleRow = [];
        if ($statement->singleRow !== null) {
            $state = new WriteStateRenderer(
                $this->context, $this->access, $this->context->mapping->writes, $this->l2CacheSyncRenderer, $scope,
            );
            [$prepare, $arguments, $singleRow] = $state->renderDirectUpdate($statement->singleRow, $statement->client, $result);
            $writer->addLines($prepare);
            $args .= ', ' . $arguments;
        }
        $writer->addLines($before);
        $assign = $statement->result === DmlResult::Void && !$statement->checkRowCount ? '' : "{$result} = ";
        $call = "{$assign}\$this->dataAccess->{$statement->id}({$args});";
        if ($statement->singleRow === null) {
            $writer->line($call);
        } else {
            $type = $this->context->identityTypeLiteral($statement->singleRow->map);
            $writer->line('try {');
            $writer->line("    {$call}");
            $writer->line('} finally {');
            $writer->line("    \$this->context->checkUpdateScope({$type}, {$scope->local('__key')}, {$scope->local('__writeScope')});");
            $writer->line('}');
        }
        if ($statement->checkRowCount && $after !== []) {
            $writer->line("if ({$result}['rowCount'] > 0) {");
            $writer->indent(static fn(CodeWriter $writer) => $writer->addLines($after));
            $writer->line('}');
        } else {
            $writer->addLines($after);
        }
        $writer->addLines($singleRow);

        match ($statement->result) {
            DmlResult::Row, DmlResult::Rows, DmlResult::Entity, DmlResult::Entities, DmlResult::Assign =>
                $this->renderReturningRows($writer, $scope, $statement, $result),
            DmlResult::ReturningKey, DmlResult::ParameterKey, DmlResult::SelectKey, DmlResult::LastInsertId =>
                $this->renderInsertKey($writer, $scope, $statement, $args, $result, $provided),
            DmlResult::Void => $writer->line('return;'),
            DmlResult::Raw => $writer->line("return {$result};"),
            DmlResult::Changed => $writer->line("return {$result}['rowCount'] > 0;"),
            DmlResult::RowCount => $writer->line("return {$result}['rowCount'];"),
        };
        return $writer->toString();
    }

    private function renderReturningRows(
        CodeWriter $writer,
        MethodScope $scope,
        CompiledDml $statement,
        string $result,
    ): void {
        $map = $statement->map;
        $rows = $scope->fresh('rows');
        $row = $scope->fresh('row');
        $writer->line("{$rows} = {$result}['rows'];");

        if ($statement->result === DmlResult::Rows || $statement->result === DmlResult::Entities) {
            if ($statement->result === DmlResult::Rows) {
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
        $writer->line($statement->allowsNull
            ? '    return null;'
            : "    throw new \\RuntimeException('No rows returned for {$statement->id}');");
        $writer->line('}');
        $target = $statement->insert->assignToParam;
        if ($statement->result === DmlResult::Row) {
            $writer->line("return {$row};");
        } elseif ($statement->result === DmlResult::Entity) {
            $builder = $this->context->methods($map)->build;
            $writer->line("return \$this->objectConstructor->{$builder}({$row});");
        } else {
            $hydrator = $this->context->methods($map)->hydrate;
            foreach ($statement->keys as $assignment) {
                $writer->addLines($this->access->renderKeyAssignment($scope, $statement, $assignment, '$' . $target, null));
            }
            $writer->line("\$this->objectConstructor->{$hydrator}(\${$target}, {$row});");
            $writer->line($statement->returnType === 'void' ? 'return;' : "return \${$target};");
        }
    }

    private function renderInsertKey(
        CodeWriter $writer,
        MethodScope $scope,
        CompiledDml $statement,
        string $args,
        string $result,
        ?string $provided,
    ): void {
        $key = $statement->insert?->selectKey;
        $value = $provided;
        if ($statement->result === DmlResult::ReturningKey) {
            $row = $scope->fresh('row');
            $writer->line("{$row} = {$result}['rows'][0] ?? null;");
            $value = $this->renderScalarKey($writer, $scope, $statement, "{$row} === null ? null : reset({$row})");
        } elseif ($statement->result === DmlResult::ParameterKey || $statement->result === DmlResult::SelectKey) {
            // An ignored insert must never pick up a key from an earlier row.
            $writer->line("if ({$result}['rowCount'] === 0) {");
            $writer->line('    ' . $this->missingKeyAction($statement));
            $writer->line('}');
            if ($statement->result === DmlResult::SelectKey) {
                $row = $scope->fresh('row');
                $query = GeneratedNames::selectKey($statement->id);
                $writer->line("{$row} = \$this->dataAccess->{$query}({$args})[0] ?? null;");
                $value = $this->renderScalarKey($writer, $scope, $statement, "{$row} === null ? null : reset({$row})");
            }
        } else {
            $value = $this->renderScalarKey($writer, $scope, $statement, "{$result}['lastInsertId']");
        }
        $target = $key?->keyParam;
        if ($target !== null) {
            foreach ($statement->keys as $assignment) {
                $writer->addLines($this->access->renderKeyAssignment($scope, $statement, $assignment, '$' . $target, $value));
            }
        }
        $writer->line("return {$value};");
    }

    private function missingKeyAction(CompiledDml $statement): string
    {
        return $statement->allowsNull
            ? 'return null;'
            : "throw new \\RuntimeException('No key returned for {$statement->id}');";
    }

    private function renderScalarKey(CodeWriter $writer, MethodScope $scope, CompiledDml $statement, string $source): string
    {
        $value = $scope->fresh('value');
        $writer->line("{$value} = {$source};");
        $writer->line("if ({$value} === null) {");
        $writer->line('    ' . $this->missingKeyAction($statement));
        $writer->line('}');
        $type = $statement->keyType;
        if ($type === null) {
            return $value;
        }
        // A scalar SQL result must round-trip, including the driver's zero sentinel.
        // IdentityKey treats integer zero as an unassigned entity ID later in the graph.
        $cast = $scope->fresh('cast');
        $writer->line("{$cast} = ({$type}){$value};");
        $writer->line("if ((string){$cast} !== (string){$value}) {");
        $writer->line("    throw new \\UnexpectedValueException('Conversion changes identity for {$statement->id}');");
        $writer->line('}');
        return $cast;
    }
}
