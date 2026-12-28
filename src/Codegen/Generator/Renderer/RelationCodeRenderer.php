<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Renderer;

use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Generator\MethodScope;
use Archetype\Codegen\Generator\PhpLiteral;
use Archetype\Codegen\Ir\RelationMapIr;
use Archetype\Codegen\Planning\CompiledSelect;
use Archetype\Codegen\Planning\RelationNode;
use Archetype\Codegen\Planning\RelationPlan;

/** @internal Assemble the root and joined paths in row order before publishing links. */
final readonly class RelationCodeRenderer
{
    private RelationAssignmentRenderer $assignments;
    private RelationSelectRenderer $selects;

    public function __construct(
        private GeneratorContext $context,
        private IdentityMapRenderer $identityMapRenderer,
        private MethodScope $scope,
    ) {
        $this->assignments = new RelationAssignmentRenderer($scope);
        $this->selects = new RelationSelectRenderer($context, $identityMapRenderer, $scope);
    }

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
        CompiledSelect $statement,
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
        $methodName = $statement->id;
        $returnAllowsNull = $statement->allowsNull;
        $isCollection = $statement->result->isCollection();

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
        array_push($lines, ...$this->selects->renderState($selectRelations, 0));
        foreach ($plan->deferred as $node) {
            $lines[] = "{$this->scope->local('newKeys' . $node->id)} = [];";
        }
        $lines[] = "foreach ({$data} as {$row}) {";
        $lines[] = "    {$rootKey} = {$rootKeyExpr};";
        $lines[] = "    if ({$rootKey} === null) {";
        $lines[] = "        throw new \\UnexpectedValueException('Incomplete root identity for {$methodName}');";
        $lines[] = "    }";
        array_push($lines, ...$this->renderIndexedObject($relationRoot, $root, $rootKey, $row, 4, $plan));
        array_push($lines, ...$this->renderRelationRowProcessing($relationRoot, $row, $rootKey, 4, $plan));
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
        foreach ([$relationRoot, ...$relationNodes] as $parent) {
            if ($parent->children !== []) {
                array_push($lines, ...$this->renderJoinedLinks($parent));
            }
        }
        if ($selectRelations !== []) {
            $batches = new BatchSelectRenderer($this->context, $this->identityMapRenderer, $this->scope);
            array_push($lines, ...$batches->render($plan, 0));
        }
        $lines[] = $this->identityMapRenderer->scopeCheck($this->scope, $plan->refreshManaged);

        if ($indexed) {
            $lines[] = "return {$rootIndex};";
        } elseif ($isCollection) {
            $lines[] = "return array_values({$rootIndex});";
        } else {
            $nullBlock = $returnAllowsNull
                ? "if ({$item} === null) {\n            return null;\n        }"
                : "if ({$item} === null) {\n            throw new \\RuntimeException('No rows returned for {$methodName}');\n        }";
            $lines[] = "{$item} = {$rootIndex} === [] ? null : {$rootIndex}[array_key_first({$rootIndex})];";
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
            $owner = $this->index($node->id) . "[{$parentKeyVar}]";
            $block = $this->renderRelationRowNode($child, $rowVar, $parentKeyVar, $indent, $plan);
            array_push($lines, ...RelationAssignmentRenderer::forOwner($block, $child->ownerType, $owner, $indent));
        }
        return $lines;
    }

    /** @return string[] */
    private function renderIndexedObject(
        RelationNode $node,
        string $object,
        string $key,
        string $row,
        int $indent,
        RelationPlan $plan,
    ): array {
        $pad = str_repeat(' ', $indent);
        $entry = $this->index($node->id) . "[{$key}]";
        $lines = ["{$pad}if (!isset({$entry})) {"];
        array_push($lines, ...$this->renderJoinedObject($node, $object, $key, $row, $indent + 4, $plan));
        $lines[] = "{$pad}    {$entry} = {$object};";
        array_push($lines, ...$this->selects->renderForOwner($node, $object, $row, $indent + 4, $plan, $key));
        $checks = $this->selects->renderRepeatedOwner($node, $entry, $key, $row, $indent + 4);
        if ($node->resultMap->hasDiscriminator() || $checks !== []) {
            $lines[] = "{$pad}} else {";
            array_push($lines, ...$checks);
        }
        if ($node->resultMap->hasDiscriminator()) {
            $prefix = var_export($node->prefix, true);
            foreach ($this->identityMapRenderer->renderTypeCheck($node->resultMap, '$this', $entry, $row, $prefix) as $check) {
                $lines[] = "{$pad}    {$check}";
            }
        }
        $lines[] = "{$pad}}";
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
        $lines[] = "{$pad}} else {";
        foreach ($this->identityMapRenderer->renderExisting($node->resultMap, '$this', $object, $key, $this->scope, $plan->refreshManaged, $prefix) as $line) {
            $lines[] = "{$pad}    {$line}";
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
        array_push($lines, ...$this->renderIndexedObject($node, $child, $key, $rowVar, $inner, $plan));
        $slot = $node->kind === RelationMapIr::KIND_COLLECTION ? "[{$key}]" : '';
        $lines[] = "{$inside}{$bucket}[{$parentKeyVar}]{$slot} = {$index}[{$key}];";
        array_push($lines, ...$this->renderRelationRowProcessing($node, $rowVar, $key, $inner, $plan));

        $lines[] = "{$pad}}";
        return $lines;
    }

    /** @return string[] */
    private function renderJoinedLinks(RelationNode $node): array
    {
        $index = $this->index($node->id);
        $key = $this->scope->local($node->id === 0 ? 'rootKey' : 'relKey' . $node->id);
        $owner = $this->scope->local($node->id === 0 ? 'root' : 'rel' . $node->id);
        $lines = ["foreach ({$index} as {$key} => {$owner}) {"];
        foreach ($node->children as $child) {
            $bucket = $this->bucket($child);
            if ($child->kind === RelationMapIr::KIND_ASSOCIATION) {
                $value = $this->scope->local('relChild' . $child->id);
                $block = ["    {$value} = {$bucket}[{$key}] ?? null;"];
            } else {
                $value = $this->scope->local('list' . $child->id);
                $block = [
                    "    {$value} = array_values({$bucket}[{$key}] ?? []);",
                    "    unset({$bucket}[{$key}]);",
                ];
            }
            array_push($block, ...$this->assignments->renderLink($child, $owner, $value, 4));
            array_push($lines, ...RelationAssignmentRenderer::forOwner($block, $child->ownerType, $owner, 4));
        }
        $lines[] = '}';
        return $lines;
    }
}
