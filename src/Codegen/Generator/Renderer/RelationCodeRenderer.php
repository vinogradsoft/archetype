<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Renderer;

use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Generator\MethodScope;
use Archetype\Codegen\Generator\PhpLiteral;
use Archetype\Codegen\Ir\RelationMapIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Php\GeneratedNames;
use Archetype\Codegen\Planning\MapperReadPlan;
use Archetype\Codegen\Planning\RelationNode;
use Archetype\Codegen\Planning\RelationPlan;
use Archetype\Codegen\Planning\RelationQuery;
use Archetype\Codegen\Planning\RelationSelect;

final class RelationCodeRenderer
{
    public function __construct(
        private readonly GeneratorContext $context,
        private readonly MapperReadPlan $reads,
        private readonly IdentityMapRenderer $identityMapRenderer,
        private readonly MethodScope $scope,
    ) {}

    private function index(int $id): string
    {
        return $this->scope->local($id === 0 ? 'index' : 'relIndex' . $id);
    }

    private function bucket(RelationNode $node): string
    {
        return match ($node->kind) {
            RelationMapIr::KIND_ASSOCIATION => $this->scope->local('assocBuckets' . $node->id),
            RelationMapIr::KIND_COLLECTION => $this->scope->local('collectionBuckets' . $node->id),
            default => throw new \LogicException('Root node has no relation bucket'),
        };
    }

    public function renderSelectWithRelations(
        StatementIr $statement,
        RelationPlan $plan,
        string $header,
        bool $indexed,
    ): string {
        $data = $this->scope->local('data');
        $row = $this->scope->local('row');
        $rootIndex = $this->index(0);
        $root = $this->scope->local('root');
        $rootKey = $this->scope->local('rootKey');
        $tx = $this->scope->local('__readTx');
        $key = $this->scope->local('key');
        $entity = $this->scope->local('entity');
        $item = $this->scope->local('item');
        $methodName = $statement->getId();
        $returnType = $statement->getReturnType();
        $returnAllowsNull = $statement->returnAllowsNull();
        $isCollection = $returnType === 'array' || $returnType === 'iterable';

        $relationRoot = $plan->root;
        $rootKeyExpr = $this->context->renderInlineKeyExpr($row, $relationRoot->idColumns, '');
        $relationNodes = $plan->joined;
        $selectRelations = $plan->selects;
        $lines = $this->identityMapRenderer->renderReadTransaction($statement, $tx);
        $lines[] = $this->scope->local('__scope') . ' = ' . $this->identityMapRenderer->readScope($tx) . ';';
        $lines[] = "{$this->scope->local('__newOwners')} = [];";
        $lines[] = "{$rootIndex} = [];";
        foreach ($relationNodes as $node) {
            $lines[] = $this->index($node->id) . ' = [];';
            $lines[] = $this->bucket($node) . ' = [];';
        }
        $lines = array_merge($lines, $this->renderSelectRelationStateInit($selectRelations, 0));
        foreach ($plan->deferred as $node) {
            $lines[] = "{$this->scope->local('newKeys' . $node->id)} = [];";
        }
        $lines[] = "foreach ({$data} as {$row}) {";
        $lines[] = "    {$rootKey} = {$rootKeyExpr};";
        $lines[] = "    if ({$rootKey} === null) {";
        $lines[] = "        continue;";
        $lines[] = "    }";
        $lines[] = "    if (!isset({$rootIndex}[{$rootKey}])) {";
        array_push($lines, ...$this->renderJoinedObject($relationRoot, $root, $rootKey, $row, 8, $plan));
        $lines[] = "        {$rootIndex}[{$rootKey}] = {$root};";
        $lines = array_merge($lines, $this->renderSelectRelations($relationRoot, $root, $row, 8, $plan));
        $lines[] = "    }";
        $lines = array_merge($lines, $this->renderRelationRowProcessing($relationRoot, $row, $rootKey, 4, $plan));
        $lines[] = "}";
        // The indexes already hold the objects. Publish only newly constructed ones after the last fetch.
        foreach ($plan->deferred as $node) {
            $keys = $this->scope->local('newKeys' . $node->id);
            $lines[] = "foreach ({$keys} as {$key}) {";
            $index = $this->index($node->id);
            $lines[] = "    {$entity} = {$index}[{$key}];";
            array_push($lines, ...$this->identityMapRenderer->renderRegistration($node->resultMap, '$this', $entity, $key, 4, $this->scope));
            $lines[] = "}";
            $lines[] = "unset({$keys});";
        }
        $lines = array_merge($lines, $this->renderRelationAssignmentLoops($relationRoot, true, 0));
        $lines = array_merge($lines, $this->renderSelectBatchRelations($plan, 0));
        $lines[] = $this->identityMapRenderer->scopeCheck($this->scope, $plan->refreshManaged);

        if ($indexed) {
            $lines[] = "return {$rootIndex};";
        } elseif ($isCollection) {
            $lines[] = "return array_values({$rootIndex});";
        } else {
            $nullBlock = $returnAllowsNull
                ? "if ({$item} === null) {\n            return null;\n        }"
                : "if ({$item} === null) {\n            throw new \\RuntimeException('No rows returned for {$methodName}');\n        }";
            $lines[] = "{$item} = {$rootIndex}[array_key_first({$rootIndex})] ?? null;";
            $lines[] = $nullBlock;
            $lines[] = "return {$item};";
        }

        $bodyWriter = new \Archetype\Codegen\Generator\CodeWriter(4, 8);
        $bodyWriter->addLines($lines);
        $body = $bodyWriter->toString();
        return <<<PHP
{$header}
{$body}
    }
PHP;
    }

    /**
     * @return string[]
     */
    private function renderRelationRowProcessing(
        RelationNode $node,
        string $rowVar,
        string $parentKeyVar,
        int $indent,
        RelationPlan $plan,
    ): array {
        $lines = [];
        foreach ($node->children as $child) {
            $lines = array_merge(
                $lines,
                $this->renderRelationRowNode($child, $rowVar, $parentKeyVar, $indent, $plan)
            );
        }
        return $lines;
    }

    /**
     * A joined entity has the same identity whether reached as a root or through a relation.
     * @return string[]
     */
    private function renderJoinedObject(
        RelationNode $node,
        string $object,
        string $key,
        string $row,
        int $indent,
        RelationPlan $plan,
    ): array {
        $pad = str_repeat(' ', $indent);
        $prefix = var_export($node->prefix, true);
        $builder = $this->context->methods($node->resultMap)->build;
        $build = "{$object} = \$this->objectConstructor->{$builder}({$row}, {$prefix});";
        // A rollback detaches newly built objects. Preserve their graph just like their scalar fields.
        $created = [$build];
        if ($node->children !== [] || $node->selectRelations !== [] || $node->backref !== null) {
            $created[] = "if ({$this->scope->local('__readTx')} !== null) {";
            $created[] = "    {$this->scope->local('__newOwners')}[spl_object_id({$object})] = true;";
            $created[] = '}';
        }
        if ($node->idColumns === []) {
            return array_map(static fn(string $line) => $pad . $line, $created);
        }
        $type = $this->context->identityTypeLiteral($node->resultMap);
        $lookup = '';
        foreach ($plan->peerIds[$node->id] ?? [] as $peer) {
            $index = $this->index($peer);
            $lookup .= "{$index}[{$key}] ?? ";
        }
        $lines = [
            "{$pad}{$object} = {$lookup}\$this->identityStore->get({$type}, {$key});",
            "{$pad}if ({$object} === null) {",
        ];
        foreach ($created as $line) {
            $lines[] = "{$pad}    {$line}";
        }
        if ($plan->usesCursor()) {
            $lines[] = "{$pad}    {$this->scope->local('newKeys' . $node->id)}[] = {$key};";
        } else {
            array_push($lines, ...$this->identityMapRenderer->renderRegistration(
                $node->resultMap, '$this', $object, $key, $indent + 4, $this->scope, locked: $plan->refreshManaged,
            ));
        }
        if ($plan->refreshManaged) {
            $lines[] = "{$pad}} else {";
            foreach ($this->identityMapRenderer->renderLockedRefresh($node->resultMap, '$this', $object, $key, $this->scope, $prefix) as $line) {
                $lines[] = "{$pad}    {$line}";
            }
        }
        $lines[] = "{$pad}}";
        return $lines;
    }

    /**
     * @return string[]
     */
    private function renderRelationRowNode(
        RelationNode $node,
        string $rowVar,
        string $parentKeyVar,
        int $indent,
        RelationPlan $plan,
    ): array {
        $index = $this->index($node->id);
        $bucket = $this->bucket($node);

        $pad = str_repeat(' ', $indent);
        $child = $this->scope->local('child' . $node->id);
        $inner = $indent + 4;
        if ($node->idColumns !== []) {
            $key = $this->scope->local('childKey' . $node->id);
            $expr = $this->context->renderInlineKeyExpr($rowVar, $node->idColumns, $node->prefix);
            $lines = ["{$pad}{$key} = {$expr};", "{$pad}if ({$key} !== null) {"];
        } else {
            $key = $parentKeyVar;
            $columns = PhpLiteral::renderStringList($node->columns);
            $prefix = var_export($node->prefix, true);
            $lines = ["{$pad}if (\\Archetype\\Codegen\\Runtime\\MapperHelper::rowHasAnyValue({$rowVar}, {$columns}, {$prefix})) {"];
        }

        // Load each target once per path. Membership belongs to the parent, even on an index hit.
        $inside = str_repeat(' ', $inner);
        $lines[] = "{$inside}if (!isset({$index}[{$key}])) {";
        array_push($lines, ...$this->renderJoinedObject($node, $child, $key, $rowVar, $inner + 4, $plan));
        $lines[] = "{$inside}    {$index}[{$key}] = {$child};";
        array_push($lines, ...$this->renderSelectRelations($node, $child, $rowVar, $inner + 4, $plan));
        $lines[] = "{$inside}}";
        $slot = $node->kind === RelationMapIr::KIND_COLLECTION ? "[{$key}]" : '';
        $lines[] = "{$inside}{$bucket}[{$parentKeyVar}]{$slot} = {$index}[{$key}];";
        array_push($lines, ...$this->renderRelationRowProcessing($node, $rowVar, $key, $inner, $plan));

        $lines[] = "{$pad}}";
        return $lines;
    }

    /** @return string[] */
    private function renderSelectRelations(
        RelationNode $node,
        string $objVar,
        string $rowVar,
        int $indent,
        RelationPlan $plan,
    ): array {
        $pad = str_repeat(' ', $indent);
        $lines = [];
        foreach ($node->selectRelations as $path) {
            $relation = $path->query;
            $id = $path->id;
            $values = $arguments = $nulls = [];
            foreach ($relation->columns as $name => $column) {
                $source = var_export($path->prefix . $column, true);
                $value = $this->scope->fresh('__relVal' . $id . '_' . count($values));
                $lines[] = "{$pad}if (!array_key_exists({$source}, {$rowVar})) {";
                $lines[] = "{$pad}    throw new \\RuntimeException('Missing column: ' . {$source});";
                $lines[] = "{$pad}}";
                $lines[] = "{$pad}{$value} = {$rowVar}[{$source}];";
                $values[$name] = $value;
                $arguments[] = var_export($name, true) . " => {$value}";
                $nulls[] = "{$value} === null";
            }
            $params = '[' . implode(', ', $arguments) . ']';
            $empty = $relation->kind === RelationMapIr::KIND_COLLECTION ? '[]' : 'null';
            $lines[] = "{$pad}if (" . implode(' || ', $nulls) . ") {";
            array_push($lines, ...$this->renderSelectionAssignment($path, $objVar, $empty, $indent + 4, false));
            $lines[] = "{$pad}} else {";
            foreach ($values as $name => $value) {
                $type = $relation->argumentTypes[$name] ?? null;
                if ($type === 'int') {
                    $error = var_export("Expected integer key for {$relation->select->getId()}({$name})", true);
                    $lines[] = "{$pad}    if (!is_int({$value})) {";
                    $lines[] = "{$pad}        if (!is_string({$value}) || (string)(int){$value} !== {$value}) {";
                    $lines[] = "{$pad}            throw new \\UnexpectedValueException({$error});";
                    $lines[] = "{$pad}        }";
                    $lines[] = "{$pad}        {$value} = (int){$value};";
                    $lines[] = "{$pad}    }";
                } elseif ($type === 'string') {
                    $lines[] = "{$pad}    {$value} = (string){$value};";
                }
            }

            $key = $this->scope->local('__relKey' . $id);
            $value = $this->scope->local('__relValue' . $id);
            if ($path->lazy !== null) {
                $class = '\\' . $path->lazy->proxyClass;
                $lines[] = "{$pad}    {$value} = {$class}::__lazyCreate();";
                $lines[] = "{$pad}    {$value}->__lazyInit(\$this, {$params}, {$objVar});";
                array_push($lines, ...$this->renderAssignment(
                    $objVar, $relation->property, $value, $relation->parentAssignAccess, $indent + 4,
                ));
            } elseif ($relation->batchSelect !== null) {
                $keyData = $relation->composite ? $params : reset($values);
                $lines[] = "{$pad}    {$key} = " . $this->ownerKey($values) . ';';
                $lines[] = "{$pad}    {$this->scope->local('__relKeys' . $id)}[{$key}] = {$keyData};";
                $lines[] = "{$pad}    {$this->scope->local('__relObjects' . $id)}[{$key}][] = {$objVar};";
            } else {
                $cache = $this->scope->local('__relCache' . $id);
                $args = implode(', ', $values);
                $method = $relation->select->getId();
                $lines[] = "{$pad}    {$key} = " . $this->ownerKey($values) . ';';
                $lines[] = "{$pad}    if (!array_key_exists({$key}, {$cache})) {";
                if ($relation->cacheId !== null) {
                    array_push($lines, ...$this->renderCachedCollectionSelectLoad(
                        $relation->cacheId, $relation->select, $args, $params, "{$cache}[{$key}]", $indent + 8,
                    ));
                } else {
                    $lines[] = "{$pad}        {$cache}[{$key}] = \$this->{$method}({$args});";
                    if ($this->reads->select($relation->select)->stream) {
                        $lines[] = "{$pad}        {$cache}[{$key}] = iterator_to_array({$cache}[{$key}], false);";
                    }
                }
                $lines[] = "{$pad}    }";
                $lines[] = "{$pad}    {$value} = {$cache}[{$key}];";
                array_push($lines, ...$this->renderSelectionAssignment(
                    $path, $objVar, $value, $indent + 4, secondaryClient: $plan->secondaryClient($relation),
                ));
            }
            $lines[] = "{$pad}}";
        }
        return $lines;
    }

    /** @param array<string, string> $values SQL expressions in single-select parameter order. */
    private function ownerKey(array $values): string
    {
        $parts = array_map(static fn(string $v): string => "(string)({$v})", $values);
        return count($parts) === 1 ? reset($parts) : 'serialize([' . implode(', ', $parts) . '])';
    }

    /** @return string[] */
    private function renderSelectionAssignment(
        RelationSelect $path,
        string $owner,
        string $value,
        int $indent,
        bool $withBackref = true,
        ?string $secondaryClient = null,
    ): array {
        $relation = $path->query;
        $pad = str_repeat(' ', $indent);
        $lines = [];
        $source = null;
        if ($secondaryClient !== null) {
            $source = $this->scope->local('__sourceTx' . $path->id);
            $client = var_export($secondaryClient, true);
            $lines[] = "{$pad}{$source} ??= \$this->dataAccess->transactionExecutor({$client});";
        }
        $collection = $relation->kind === RelationMapIr::KIND_COLLECTION;
        if ($withBackref && $relation->backref !== null) {
            $item = $collection ? $this->scope->local('__relItem' . $path->id) : $value;
            $lines[] = $collection
                ? "{$pad}foreach ({$value} as {$item}) {"
                : "{$pad}if ({$value} !== null) {";
            array_push($lines, ...$this->renderAssignment(
                $item, $relation->backref, $owner, $relation->backrefAssignAccess, $indent + 4, $source,
            ));
            $lines[] = "{$pad}}";
        }
        if ($collection && $relation->collectionClass !== null) {
            $class = var_export($relation->collectionClass, true);
            $collectionVar = $this->scope->local('__collection');
            $lines[] = "{$pad}{$collectionVar} = \\Archetype\\Codegen\\Runtime\\CollectionHelper::build({$class}, {$value});";
            $value = $collectionVar;
        }
        array_push($lines, ...$this->renderAssignment(
            $owner, $relation->property, $value, $relation->parentAssignAccess, $indent, $source,
        ));
        return $lines;
    }

    /** @return string[] */
    public function renderCachedCollectionSelectLoad(
        string $cacheId,
        StatementIr $statement,
        string $args,
        string $params,
        string $result,
        int $indent,
    ): array {
        $cacheKey = $this->scope->local('__relCacheKey');
        $data = $this->scope->local('__relData');
        $pad = str_repeat(' ', $indent);
        $relation = var_export($cacheId, true);
        $method = $statement->getId();
        return [
            "{$pad}{$cacheKey} = \$this->l2CollectionCacheKey({$relation}, {$params});",
            "{$pad}{$data} = \$this->l2CollectionCacheLoadRows({$relation}, {$cacheKey});",
            "{$pad}if ({$data} === null) {",
            "{$pad}    {$data} = \$this->dataAccess->{$method}({$args});",
            "{$pad}    \$this->l2CollectionCacheStoreRows({$relation}, {$cacheKey}, {$data});",
            "{$pad}}",
            ...$this->renderHydrateRows($statement, $data, $result, $indent),
        ];
    }

    /** @return list<string> */
    public function renderHydrateRows(StatementIr $statement, string $source, string $result, int $indent): array
    {
        $itemRow = $this->scope->local('__itemRow');
        $relTx = $this->scope->local('__relTx');
        $hydrate = GeneratedNames::relationHydrator($statement->getId());
        $pad = str_repeat(' ', $indent);
        if ($this->reads->select($statement)->relations !== null) {
            return ["{$pad}{$result} = array_values(\$this->{$hydrate}({$source}));"];
        }
        $managed = $this->reads->select($statement)->rowTransaction;
        $args = $managed ? "{$itemRow}, {$relTx}" : $itemRow;
        $lines = $managed ? $this->identityMapRenderer->renderReadTransaction($statement, $relTx, $indent) : [];
        $lines[] = "{$pad}{$result} = [];";
        $lines[] = "{$pad}foreach ({$source} as {$itemRow}) {";
        $lines[] = "{$pad}    {$result}[] = \$this->{$hydrate}({$args});";
        $lines[] = "{$pad}}";
        return $lines;
    }

    /** @return string[] */
    private function renderSelectBatchRelations(RelationPlan $parentPlan, int $indent): array
    {
        if (!array_any($parentPlan->selects, static fn(RelationSelect $path): bool => $path->query->batchSelect !== null)) {
            return [];
        }
        $groups = $this->scope->local('__groups');
        $batchRows = $this->scope->local('__batchRows');
        $batchTx = $this->scope->local('__batchTx');
        $chunk = $this->scope->local('__chunk');
        $batchRow = $this->scope->local('__row');
        $items = $this->scope->local('__items');
        $batchKey = $this->scope->local('__entityKey');
        $cacheKeys = $this->scope->local('__cacheKeys');
        $owner = $this->scope->local('__owner');
        $key = $this->scope->local('__key');
        $storeRows = $this->scope->local('__storeRows');
        $parents = $this->scope->local('__parents');
        $parent = $this->scope->local('__parent');
        $value = $this->scope->local('__value');
        $lines = [];
        $pad = str_repeat(' ', $indent);
        foreach ($parentPlan->selects as $path) {
            $relation = $path->query;
            $statement = $relation->batchSelect;
            if ($statement === null) {
                continue;
            }
            $method = $statement->getId();
            $plan = $this->reads->select($statement)->relations;
            $keys = $this->scope->local('__relKeys' . $path->id);
            $objects = $this->scope->local('__relObjects' . $path->id);
            $lines[] = "{$pad}if ({$keys} !== []) {";
            $lines[] = "{$pad}    {$groups} = [];";
            $row = null;
            if ($plan !== null) {
                $lines[] = "{$pad}    {$batchRows} = [];";
            } else {
                $args = $batchRow;
                if ($this->reads->select($statement)->rowTransaction) {
                    array_push($lines, ...$this->identityMapRenderer->renderReadTransaction($statement, $batchTx, $indent + 4));
                    $args .= ", {$batchTx}";
                }
                $row = '$this->' . GeneratedNames::relationHydrator($method) . "({$args})";
            }
            $cache = $relation->cacheId;
            if ($cache !== null) {
                $literal = var_export($cache, true);
                array_push($lines, ...$this->renderBatchCacheHits($relation, $row, $literal, $keys, $pad . '    '));
            }
            $chunks = $relation->batchChunk !== null
                ? "array_chunk({$keys}, {$relation->batchChunk})"
                : "({$keys} === [] ? [] : [array_values({$keys})])";
            $lines[] = "{$pad}    foreach ({$chunks} as {$chunk}) {";
            $lines[] = "{$pad}        foreach (\$this->dataAccess->{$method}({$chunk}) as {$batchRow}) {";
            if ($plan === null) {
                array_push($lines, ...$this->renderBatchGrouping($relation, $method, $row, $pad . '            '));
                $lines[] = "{$pad}        }";
                $lines[] = "{$pad}    }";
            } else {
                // Nested relations use one index across all chunks and hits to coalesce joined rows.
                $hydrate = GeneratedNames::relationHydrator($method);
                $lines[] = "{$pad}            {$batchRows}[] = {$batchRow};";
                $lines[] = "{$pad}        }";
                $lines[] = "{$pad}    }";
                $entityKey = $this->context->renderInlineKeyExpr($batchRow, $plan->root->idColumns, '');
                $lines[] = "{$pad}    {$items} = \$this->{$hydrate}({$batchRows});";
                $lines[] = "{$pad}    foreach ({$batchRows} as {$batchRow}) {";
                $lines[] = "{$pad}        {$batchKey} = {$entityKey};";
                $lines[] = "{$pad}        if ({$batchKey} === null) {";
                $lines[] = "{$pad}            continue;";
                $lines[] = "{$pad}        }";
                array_push($lines, ...$this->renderBatchGrouping($relation, $method, null, $pad . '        '));
                $lines[] = "{$pad}    }";
                $lines[] = "{$pad}    unset({$batchRows}, {$items});";
            }
            if ($cache !== null) {
                $lines[] = "{$pad}    foreach ({$cacheKeys} as {$owner} => {$key}) {";
                $lines[] = "{$pad}        \$this->l2CollectionCacheStoreRows({$literal}, {$key}, {$storeRows}[{$owner}] ?? []);";
                $lines[] = "{$pad}    }";
                $lines[] = "{$pad}    unset({$storeRows}, {$cacheKeys});";
            }
            $lines[] = "{$pad}    foreach ({$objects} as {$owner} => {$parents}) {";
            $group = "{$groups}[{$owner}] ?? []";
            if ($plan !== null) {
                $group = "array_values({$group})";
            }
            $lines[] = "{$pad}        {$value} = {$group};";
            if ($relation->kind === RelationMapIr::KIND_ASSOCIATION) {
                $lines[] = "{$pad}        {$value} = {$value}[0] ?? null;";
            }
            $lines[] = "{$pad}        foreach ({$parents} as {$parent}) {";
            array_push($lines, ...$this->renderSelectionAssignment(
                $path, $parent, $value, $indent + 12, secondaryClient: $parentPlan->secondaryClient($relation),
            ));
            $lines[] = "{$pad}        }";
            $lines[] = "{$pad}    }";
            $lines[] = "{$pad}}";
        }
        return $lines;
    }

    /** @return string[] */
    private function renderBatchCacheHits(
        RelationQuery $relation,
        ?string $row,
        string $literal,
        string $keys,
        string $pad,
    ): array {
        $parameters = $this->scope->local('__params');
        $cacheKeys = $this->scope->local('__cacheKeys');
        $storeRows = $this->scope->local('__storeRows');
        $owner = $this->scope->local('__owner');
        $key = $this->scope->local('__key');
        $hit = $this->scope->local('__hit');
        $batchRow = $this->scope->local('__row');
        $batchRows = $this->scope->local('__batchRows');
        $groups = $this->scope->local('__groups');
        $params = $relation->composite
            ? $parameters
            : '[' . var_export(array_key_first($relation->columns), true) . " => {$parameters}]";
        $lines = [
            "{$pad}{$cacheKeys} = {$storeRows} = [];",
            "{$pad}if (\$this->l2CollectionCacheReadPersister({$literal}) !== null) {",
            "{$pad}    foreach ({$keys} as {$owner} => {$parameters}) {",
            "{$pad}        {$key} = \$this->l2CollectionCacheKey({$literal}, {$params});",
            "{$pad}        {$hit} = \$this->l2CollectionCacheLoadRows({$literal}, {$key});",
            "{$pad}        if ({$hit} === null) {",
            "{$pad}            {$cacheKeys}[{$owner}] = {$key};",
            "{$pad}            continue;",
            "{$pad}        }",
            "{$pad}        unset({$keys}[{$owner}]);",
        ];
        $lines[] = "{$pad}        foreach ({$hit} as {$batchRow}) {";
        $lines[] = $row === null
            ? "{$pad}            {$batchRows}[] = {$batchRow};"
            : "{$pad}            {$groups}[{$owner}][] = {$row};";
        $lines[] = "{$pad}        }";
        $lines[] = "{$pad}    }";
        $lines[] = "{$pad}    unset({$hit});";
        $lines[] = "{$pad}}";
        return $lines;
    }

    /** @return string[] */
    private function renderBatchGrouping(RelationQuery $relation, string $method, ?string $hydrate, string $pad): array
    {
        $batchRow = $this->scope->local('__row');
        $owner = $this->scope->local('__owner');
        $groups = $this->scope->local('__groups');
        $entityKey = $this->scope->local('__entityKey');
        $items = $this->scope->local('__items');
        $cacheKeys = $this->scope->local('__cacheKeys');
        $storeRows = $this->scope->local('__storeRows');
        // A managed entity may already have a pending foreign-key edit. SQL owns membership.
        $parts = [];
        foreach ($relation->columns as $param => $column) {
            $source = var_export($column, true);
            $error = var_export("Missing batch key column '{$column}' in '{$method}'", true);
            $parts[$param] = "{$batchRow}[{$source}] ?? throw new \\RuntimeException({$error})";
        }
        $lines = ["{$pad}{$owner} = " . $this->ownerKey($parts) . ';'];
        $lines[] = $hydrate !== null
            ? "{$pad}{$groups}[{$owner}][] = {$hydrate};"
            : "{$pad}{$groups}[{$owner}][{$entityKey}] = {$items}[{$entityKey}];";
        if ($relation->cacheId !== null) {
            $lines[] = "{$pad}if (isset({$cacheKeys}[{$owner}])) {";
            $lines[] = "{$pad}    {$storeRows}[{$owner}][] = {$batchRow};";
            $lines[] = "{$pad}}";
        }
        return $lines;
    }

    /** @return string[] */
    private function renderRelationAssignmentLoops(RelationNode $node, bool $isRoot, int $indent): array
    {
        $lines = [];
        if ($node->children !== []) {
            $indexVar = $this->index($node->id);
            $keyVar = $isRoot ? $this->scope->local('rootKey') : $this->scope->local('relKey' . $node->id);
            $objVar = $isRoot ? $this->scope->local('root') : $this->scope->local('rel' . $node->id);

            $pad = str_repeat(' ', $indent);
            $lines[] = "{$pad}foreach ({$indexVar} as {$keyVar} => {$objVar}) {";
            $innerIndent = $indent + 4;
            $padInner = str_repeat(' ', $innerIndent);

            foreach ($node->children as $child) {
                $propName = $child->property;
                $parentAssignAccess = $node->assignAccess;
                $childAssignAccess = $child->assignAccess;
                $bucketVar = $this->bucket($child);
                $collectionClass = $child->collectionClass;
                $collectionClassExpr = $collectionClass !== null ? var_export($collectionClass, true) : null;
                $backrefName = $child->backref;
                if ($child->kind === RelationMapIr::KIND_ASSOCIATION) {
                    $childVar = $this->scope->local('relChild' . $child->id);
                    $lines[] = "{$padInner}{$childVar} = {$bucketVar}[{$keyVar}] ?? null;";
                    if ($backrefName !== null) {
                        $lines[] = "{$padInner}if ({$childVar} !== null) {";
                        array_push($lines, ...$this->renderAssignment($childVar, $backrefName, $objVar, $childAssignAccess, $innerIndent + 4));
                        $lines[] = "{$padInner}}";
                    }
                    array_push($lines, ...$this->renderAssignment($objVar, $propName, $childVar, $parentAssignAccess, $innerIndent));
                } else {
                    $listVar = $this->scope->local('list' . $child->id);
                    $lines[] = "{$padInner}{$listVar} = array_values({$bucketVar}[{$keyVar}] ?? []);";
                    $lines[] = "{$padInner}unset({$bucketVar}[{$keyVar}]);";
                    if ($backrefName !== null) {
                        $itemVar = $this->scope->local('relItem' . $child->id);
                        $lines[] = "{$padInner}foreach ({$listVar} as {$itemVar}) {";
                        array_push($lines, ...$this->renderAssignment($itemVar, $backrefName, $objVar, $childAssignAccess, $innerIndent + 4));
                        $lines[] = "{$padInner}}";
                    }
                    if ($collectionClassExpr !== null) {
                        $valueVar = $this->scope->local('relValue' . $child->id);
                        $lines[] = "{$padInner}{$valueVar} = \\Archetype\\Codegen\\Runtime\\CollectionHelper::build({$collectionClassExpr}, {$listVar});";
                    } else {
                        $valueVar = $listVar;
                    }
                    array_push($lines, ...$this->renderAssignment($objVar, $propName, $valueVar, $parentAssignAccess, $innerIndent));
                }
            }

            $lines[] = "{$pad}}";
        }

        foreach ($node->children as $child) {
            if ($child->children !== []) {
                $lines = array_merge($lines, $this->renderRelationAssignmentLoops($child, false, $indent));
            }
        }

        return $lines;
    }

    /**
     * @param RelationSelect[] $selectRelations
     * @return string[]
     */
    private function renderSelectRelationStateInit(array $selectRelations, int $indent): array
    {
        $pad = str_repeat(' ', $indent);
        $lines = [];
        foreach ($selectRelations as $path) {
            $relation = $path->query;
            if ($path->lazy !== null) {
                continue;
            }
            if ($relation->batchSelect !== null) {
                $objectsVar = $this->scope->local('__relObjects' . $path->id);
                $keysVar = $this->scope->local('__relKeys' . $path->id);
                $lines[] = "{$pad}{$objectsVar} = [];";
                $lines[] = "{$pad}{$keysVar} = [];";
                continue;
            }

            $cacheVar = $this->scope->local('__relCache' . $path->id);
            $lines[] = "{$pad}{$cacheVar} = [];";
        }

        return $lines;
    }

    /** @return list<string> */
    public function renderAssignment(
        string $objVar,
        string $property,
        string $valueExpr,
        ?string $assignAccess,
        int $indent,
        ?string $source = null,
        bool $lazyLoad = false,
    ): array {
        $pad = str_repeat(' ', $indent);
        $propExpr = var_export($property, true);
        $assignment = $assignAccess === 'setter'
            ? $objVar . '->' . GeneratedNames::setter($property) . "({$valueExpr});"
            : "\\Archetype\\Codegen\\Runtime\\MapperHelper::assignKey({$objVar}, {$propExpr}, {$valueExpr});";
        $readTx = $this->scope->local('__readTx');
        $transactions = [$readTx => "{$readTx} !== null"];
        if (!$lazyLoad) {
            $transactions[$readTx] .= " && !isset({$this->scope->local('__newOwners')}[spl_object_id({$objVar})])";
        }
        if ($source !== null) {
            $transactions[$source] = "{$source} !== {$readTx}";
        }
        $lines = [];
        foreach ($transactions as $tx => $condition) {
            $lines[] = "{$pad}if ({$condition}) {";
            $lines[] = "{$pad}    \$this->identityStore->trackRelation({$tx}, {$objVar}, {$propExpr}, {$valueExpr});";
            $lines[] = "{$pad}}";
        }
        $lines[] = $pad . $assignment;
        return $lines;
    }
}
