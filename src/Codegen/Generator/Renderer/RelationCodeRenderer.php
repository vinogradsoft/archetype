<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Renderer;

use Archetype\Codegen\Generator\GeneratorContext;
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
    ) {}

    private static function index(int $id): string
    {
        return $id === 0 ? '$index' : '$relIndex' . $id;
    }

    private static function bucket(RelationNode $node): string
    {
        return match ($node->kind) {
            RelationMapIr::KIND_ASSOCIATION => '$assocBuckets' . $node->id,
            RelationMapIr::KIND_COLLECTION => '$collectionBuckets' . $node->id,
            default => throw new \LogicException('Root node has no relation bucket'),
        };
    }

    public function renderSelectWithRelations(
        StatementIr $statement,
        RelationPlan $plan,
        string $header,
        bool $indexed,
    ): string {
        $methodName = $statement->getId();
        $returnType = $statement->getReturnType();
        $returnAllowsNull = $statement->returnAllowsNull();
        $isCollection = $returnType === 'array' || $returnType === 'iterable';

        $relationRoot = $plan->root;
        $rootKeyExpr = $this->context->renderInlineKeyExpr('$row', $relationRoot->idColumns, '');
        $relationNodes = $plan->joined;
        $selectRelations = $plan->selects;
        $lines = $this->identityMapRenderer->renderReadTransaction($statement);
        $lines[] = '$__scope = ' . $this->identityMapRenderer->readScope('$__readTx') . ';';
        $lines[] = '$__newOwners = [];';
        $lines[] = "\$index = [];";
        foreach ($relationNodes as $node) {
            $lines[] = self::index($node->id) . ' = [];';
            $lines[] = self::bucket($node) . ' = [];';
        }
        $lines = array_merge($lines, $this->renderSelectRelationStateInit($selectRelations, 0));
        foreach ($plan->deferred as $node) {
            $lines[] = "\$newKeys{$node->id} = [];";
        }
        $lines[] = "foreach (\$data as \$row) {";
        $lines[] = "    \$rootKey = {$rootKeyExpr};";
        $lines[] = "    if (\$rootKey === null) {";
        $lines[] = "        continue;";
        $lines[] = "    }";
        $lines[] = "    if (!isset(\$index[\$rootKey])) {";
        array_push($lines, ...$this->renderJoinedObject($relationRoot, '$root', '$rootKey', '$row', 8, $plan));
        $lines[] = "        \$index[\$rootKey] = \$root;";
        $lines = array_merge($lines, $this->renderSelectRelations($relationRoot, '$root', '$row', 8, $plan));
        $lines[] = "    }";
        $lines = array_merge($lines, $this->renderRelationRowProcessing($relationRoot, '$row', '$rootKey', 4, $plan));
        $lines[] = "}";
        // The indexes already hold the objects. Publish only newly constructed ones after the last fetch.
        foreach ($plan->deferred as $node) {
            $keys = '$newKeys' . $node->id;
            $lines[] = "foreach ({$keys} as \$key) {";
            $index = self::index($node->id);
            $lines[] = "    \$entity = {$index}[\$key];";
            array_push($lines, ...$this->identityMapRenderer->renderRegistration($node->resultMap, '$this', '$entity', '$key', 4));
            $lines[] = "}";
            $lines[] = "unset({$keys});";
        }
        $lines = array_merge($lines, $this->renderRelationAssignmentLoops($relationRoot, true, 0));
        $lines = array_merge($lines, $this->renderSelectBatchRelations($plan, 0));
        $lines[] = $this->identityMapRenderer->scopeCheck($plan->refreshManaged);

        if ($indexed) {
            $lines[] = 'return $index;';
        } elseif ($isCollection) {
            $lines[] = "return array_values(\$index);";
        } else {
            $nullBlock = $returnAllowsNull
                ? "if (\$item === null) {\n            return null;\n        }"
                : "if (\$item === null) {\n            throw new \\RuntimeException('No rows returned for {$methodName}');\n        }";
            $lines[] = "\$item = \$index[array_key_first(\$index)] ?? null;";
            $lines[] = $nullBlock;
            $lines[] = "return \$item;";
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
            $created[] = 'if ($__readTx !== null) {';
            $created[] = "    \$__newOwners[spl_object_id({$object})] = true;";
            $created[] = '}';
        }
        if ($node->idColumns === []) {
            return array_map(static fn(string $line) => $pad . $line, $created);
        }
        $type = $this->context->identityTypeLiteral($node->resultMap);
        $lookup = '';
        foreach ($plan->peerIds[$node->id] ?? [] as $peer) {
            $index = self::index($peer);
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
            $lines[] = "{$pad}    \$newKeys{$node->id}[] = {$key};";
        } else {
            array_push($lines, ...$this->identityMapRenderer->renderRegistration(
                $node->resultMap, '$this', $object, $key, $indent + 4, locked: $plan->refreshManaged,
            ));
        }
        if ($plan->refreshManaged) {
            $lines[] = "{$pad}} else {";
            foreach ($this->identityMapRenderer->renderLockedRefresh($node->resultMap, '$this', $object, $key, $prefix) as $line) {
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
        $index = self::index($node->id);
        $bucket = self::bucket($node);

        $pad = str_repeat(' ', $indent);
        $child = '$child' . $node->id;
        $inner = $indent + 4;
        if ($node->idColumns !== []) {
            $key = '$childKey' . $node->id;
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
                $value = '$__relVal' . $id . '_' . count($values);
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

            $key = '$__relKey' . $id;
            $value = '$__relValue' . $id;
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
                $lines[] = "{$pad}    \$__relKeys{$id}[{$key}] = {$keyData};";
                $lines[] = "{$pad}    \$__relObjects{$id}[{$key}][] = {$objVar};";
            } else {
                $cache = '$__relCache' . $id;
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
            $source = '$__sourceTx' . $path->id;
            $client = var_export($secondaryClient, true);
            $lines[] = "{$pad}{$source} ??= \$this->dataAccess->transactionExecutor({$client});";
        }
        $collection = $relation->kind === RelationMapIr::KIND_COLLECTION;
        if ($withBackref && $relation->backref !== null) {
            $item = $collection ? '$__relItem' . $path->id : $value;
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
            $lines[] = "{$pad}\$__collection = \\Archetype\\Codegen\\Runtime\\CollectionHelper::build({$class}, {$value});";
            $value = '$__collection';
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
        $pad = str_repeat(' ', $indent);
        $relation = var_export($cacheId, true);
        $method = $statement->getId();
        return [
            "{$pad}\$__relCacheKey = \$this->l2CollectionCacheKey({$relation}, {$params});",
            "{$pad}\$__relData = \$this->l2CollectionCacheLoadRows({$relation}, \$__relCacheKey);",
            "{$pad}if (\$__relData === null) {",
            "{$pad}    \$__relData = \$this->dataAccess->{$method}({$args});",
            "{$pad}    \$this->l2CollectionCacheStoreRows({$relation}, \$__relCacheKey, \$__relData);",
            "{$pad}}",
            ...$this->renderHydrateRows($statement, '$__relData', $result, $indent),
        ];
    }

    /** @return list<string> */
    public function renderHydrateRows(StatementIr $statement, string $source, string $result, int $indent): array
    {
        $hydrate = GeneratedNames::relationHydrator($statement->getId());
        $pad = str_repeat(' ', $indent);
        if ($this->reads->select($statement)->relations !== null) {
            return ["{$pad}{$result} = array_values(\$this->{$hydrate}({$source}));"];
        }
        $managed = $this->reads->select($statement)->rowTransaction;
        $args = $managed ? '$__itemRow, $__relTx' : '$__itemRow';
        $lines = $managed ? $this->identityMapRenderer->renderReadTransaction($statement, '$__relTx', $indent) : [];
        $lines[] = "{$pad}{$result} = [];";
        $lines[] = "{$pad}foreach ({$source} as \$__itemRow) {";
        $lines[] = "{$pad}    {$result}[] = \$this->{$hydrate}({$args});";
        $lines[] = "{$pad}}";
        return $lines;
    }

    /** @return string[] */
    private function renderSelectBatchRelations(RelationPlan $parentPlan, int $indent): array
    {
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
            $keys = '$__relKeys' . $path->id;
            $objects = '$__relObjects' . $path->id;
            $lines[] = "{$pad}if ({$keys} !== []) {";
            $lines[] = "{$pad}    \$__groups = [];";
            $row = null;
            if ($plan !== null) {
                $lines[] = "{$pad}    \$__batchRows = [];";
            } else {
                $args = '$__row';
                if ($this->reads->select($statement)->rowTransaction) {
                    array_push($lines, ...$this->identityMapRenderer->renderReadTransaction($statement, '$__batchTx', $indent + 4));
                    $args .= ', $__batchTx';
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
            $lines[] = "{$pad}    foreach ({$chunks} as \$__chunk) {";
            $lines[] = "{$pad}        foreach (\$this->dataAccess->{$method}(\$__chunk) as \$__row) {";
            if ($plan === null) {
                array_push($lines, ...$this->renderBatchGrouping($relation, $method, $row, $pad . '            '));
                $lines[] = "{$pad}        }";
                $lines[] = "{$pad}    }";
            } else {
                // Nested relations use one index across all chunks and hits to coalesce joined rows.
                $hydrate = GeneratedNames::relationHydrator($method);
                $lines[] = "{$pad}            \$__batchRows[] = \$__row;";
                $lines[] = "{$pad}        }";
                $lines[] = "{$pad}    }";
                $entityKey = $this->context->renderInlineKeyExpr('$__row', $plan->root->idColumns, '');
                $lines[] = "{$pad}    \$__items = \$this->{$hydrate}(\$__batchRows);";
                $lines[] = "{$pad}    foreach (\$__batchRows as \$__row) {";
                $lines[] = "{$pad}        \$__entityKey = {$entityKey};";
                $lines[] = "{$pad}        if (\$__entityKey === null) {";
                $lines[] = "{$pad}            continue;";
                $lines[] = "{$pad}        }";
                array_push($lines, ...$this->renderBatchGrouping($relation, $method, null, $pad . '        '));
                $lines[] = "{$pad}    }";
                $lines[] = "{$pad}    unset(\$__batchRows, \$__items);";
            }
            if ($cache !== null) {
                $lines[] = "{$pad}    foreach (\$__cacheKeys as \$__owner => \$__key) {";
                $lines[] = "{$pad}        \$this->l2CollectionCacheStoreRows({$literal}, \$__key, \$__storeRows[\$__owner] ?? []);";
                $lines[] = "{$pad}    }";
                $lines[] = "{$pad}    unset(\$__storeRows, \$__cacheKeys);";
            }
            $lines[] = "{$pad}    foreach ({$objects} as \$__owner => \$__parents) {";
            $group = '$__groups[$__owner] ?? []';
            if ($plan !== null) {
                $group = "array_values({$group})";
            }
            $lines[] = "{$pad}        \$__value = {$group};";
            if ($relation->kind === RelationMapIr::KIND_ASSOCIATION) {
                $lines[] = "{$pad}        \$__value = \$__value[0] ?? null;";
            }
            $lines[] = "{$pad}        foreach (\$__parents as \$__parent) {";
            array_push($lines, ...$this->renderSelectionAssignment(
                $path, '$__parent', '$__value', $indent + 12, secondaryClient: $parentPlan->secondaryClient($relation),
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
        $params = $relation->composite
            ? '$__params'
            : '[' . var_export(array_key_first($relation->columns), true) . ' => $__params]';
        $lines = [
            "{$pad}\$__cacheKeys = \$__storeRows = [];",
            "{$pad}if (\$this->l2CollectionCacheReadPersister({$literal}) !== null) {",
            "{$pad}    foreach ({$keys} as \$__owner => \$__params) {",
            "{$pad}        \$__key = \$this->l2CollectionCacheKey({$literal}, {$params});",
            "{$pad}        \$__hit = \$this->l2CollectionCacheLoadRows({$literal}, \$__key);",
            "{$pad}        if (\$__hit === null) {",
            "{$pad}            \$__cacheKeys[\$__owner] = \$__key;",
            "{$pad}            continue;",
            "{$pad}        }",
            "{$pad}        unset({$keys}[\$__owner]);",
        ];
        $lines[] = "{$pad}        foreach (\$__hit as \$__row) {";
        $lines[] = $row === null
            ? "{$pad}            \$__batchRows[] = \$__row;"
            : "{$pad}            \$__groups[\$__owner][] = {$row};";
        $lines[] = "{$pad}        }";
        $lines[] = "{$pad}    }";
        $lines[] = "{$pad}    unset(\$__hit);";
        $lines[] = "{$pad}}";
        return $lines;
    }

    /** @return string[] */
    private function renderBatchGrouping(RelationQuery $relation, string $method, ?string $hydrate, string $pad): array
    {
        // A managed entity may already have a pending foreign-key edit. SQL owns membership.
        $parts = [];
        foreach ($relation->columns as $param => $column) {
            $source = var_export($column, true);
            $error = var_export("Missing batch key column '{$column}' in '{$method}'", true);
            $parts[$param] = "\$__row[{$source}] ?? throw new \\RuntimeException({$error})";
        }
        $lines = ["{$pad}\$__owner = " . $this->ownerKey($parts) . ';'];
        $lines[] = $hydrate !== null
            ? "{$pad}\$__groups[\$__owner][] = {$hydrate};"
            : "{$pad}\$__groups[\$__owner][\$__entityKey] = \$__items[\$__entityKey];";
        if ($relation->cacheId !== null) {
            $lines[] = "{$pad}if (isset(\$__cacheKeys[\$__owner])) {";
            $lines[] = "{$pad}    \$__storeRows[\$__owner][] = \$__row;";
            $lines[] = "{$pad}}";
        }
        return $lines;
    }

    /** @return string[] */
    private function renderRelationAssignmentLoops(RelationNode $node, bool $isRoot, int $indent): array
    {
        $lines = [];
        if ($node->children !== []) {
            $indexVar = self::index($node->id);
            $keyVar = $isRoot ? '$rootKey' : '$relKey' . $node->id;
            $objVar = $isRoot ? '$root' : '$rel' . $node->id;

            $pad = str_repeat(' ', $indent);
            $lines[] = "{$pad}foreach ({$indexVar} as {$keyVar} => {$objVar}) {";
            $innerIndent = $indent + 4;
            $padInner = str_repeat(' ', $innerIndent);

            foreach ($node->children as $child) {
                $propName = $child->property;
                $parentAssignAccess = $node->assignAccess;
                $childAssignAccess = $child->assignAccess;
                $bucketVar = self::bucket($child);
                $collectionClass = $child->collectionClass;
                $collectionClassExpr = $collectionClass !== null ? var_export($collectionClass, true) : null;
                $backrefName = $child->backref;
                if ($child->kind === RelationMapIr::KIND_ASSOCIATION) {
                    $childVar = '$relChild' . $child->id;
                    $lines[] = "{$padInner}{$childVar} = {$bucketVar}[{$keyVar}] ?? null;";
                    if ($backrefName !== null) {
                        $lines[] = "{$padInner}if ({$childVar} !== null) {";
                        array_push($lines, ...$this->renderAssignment($childVar, $backrefName, $objVar, $childAssignAccess, $innerIndent + 4));
                        $lines[] = "{$padInner}}";
                    }
                    array_push($lines, ...$this->renderAssignment($objVar, $propName, $childVar, $parentAssignAccess, $innerIndent));
                } else {
                    $listVar = '$list' . $child->id;
                    $lines[] = "{$padInner}{$listVar} = array_values({$bucketVar}[{$keyVar}] ?? []);";
                    $lines[] = "{$padInner}unset({$bucketVar}[{$keyVar}]);";
                    if ($backrefName !== null) {
                        $itemVar = '$relItem' . $child->id;
                        $lines[] = "{$padInner}foreach ({$listVar} as {$itemVar}) {";
                        array_push($lines, ...$this->renderAssignment($itemVar, $backrefName, $objVar, $childAssignAccess, $innerIndent + 4));
                        $lines[] = "{$padInner}}";
                    }
                    if ($collectionClassExpr !== null) {
                        $valueVar = '$relValue' . $child->id;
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
                $objectsVar = '$__relObjects' . $path->id;
                $keysVar = '$__relKeys' . $path->id;
                $lines[] = "{$pad}{$objectsVar} = [];";
                $lines[] = "{$pad}{$keysVar} = [];";
                continue;
            }

            $cacheVar = '$__relCache' . $path->id;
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
        $transactions = ['$__readTx' => '$__readTx !== null'];
        if (!$lazyLoad) {
            $transactions['$__readTx'] .= " && !isset(\$__newOwners[spl_object_id({$objVar})])";
        }
        if ($source !== null) {
            $transactions[$source] = "{$source} !== \$__readTx";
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
