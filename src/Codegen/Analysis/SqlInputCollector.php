<?php
declare(strict_types=1);

namespace Archetype\Codegen\Analysis;

use Archetype\Codegen\Ir\Sql\InputSource;
use Archetype\Codegen\Ir\Sql\SqlBindNode;
use Archetype\Codegen\Ir\Sql\SqlChooseNode;
use Archetype\Codegen\Ir\Sql\SqlForeachNode;
use Archetype\Codegen\Ir\Sql\SqlIfNode;
use Archetype\Codegen\Ir\Sql\SqlNode;
use Archetype\Codegen\Ir\Sql\SqlSetNode;
use Archetype\Codegen\Ir\Sql\SqlTextNode;
use Archetype\Codegen\Ir\Sql\SqlTrimNode;
use Archetype\Codegen\Ir\Sql\SqlWhereNode;
use Archetype\Codegen\Ir\SqlInputsIr;
use Archetype\Codegen\MappingException;

/**
 * @internal One collector per statement. Only a bind in the current block reaches later siblings.
 * @extends SqlVisitor<null>
 * @phpstan-type SqlInputs array{
 *     params: array<string, true>, textParams: array<string, true>,
 *     testParams: array<string, true>, foreachCollections: array<string, array<string, ?string>>,
 *     localInputs: array<int, array<string, InputSource>>,
 *     bindNames: array<string, true>, bindParams: array<string, true>, hasText: bool
 * }
 */
final class SqlInputCollector extends SqlVisitor
{
    /** @var SqlInputs */
    private array $inputs = [
        'params' => [], 'textParams' => [], 'testParams' => [], 'foreachCollections' => [],
        'localInputs' => [], 'bindNames' => [], 'bindParams' => [], 'hasText' => false,
    ];
    /** @var array<string, 'bind'|'loopBind'|'index'|array{collection:?string, scope:int}> */
    private array $locals = [];
    /** @var array<int, array<string, true>> */
    private array $seen = [];
    /** @var array<int, array<string, true>> */
    private array $repeated = [];
    private int $scope = 0;

    /**
     * @param SqlNode[] $nodes
     * @param list<string> $filterParams
     */
    public static function collect(array $nodes, array $filterParams = []): SqlInputsIr
    {
        $collector = new self();
        $collector->block($nodes);
        $inputs = $collector->inputs;

        // A valid reference to a bind has already been consumed in its lexical
        // scope. A remaining input with that name cannot be a method argument.
        if ($inputs['bindNames'] !== []) {
            foreach (['params', 'textParams', 'testParams', 'foreachCollections', 'bindParams'] as $kind) {
                foreach ($inputs[$kind] as $param => $_) {
                    $root = explode('.', $param, 2)[0];
                    if (isset($inputs['bindNames'][$root])) {
                        throw new MappingException("Bind '{$root}' used before definition or outside its scope");
                    }
                }
            }
        }

        foreach ($filterParams as $name) {
            $collector->recordUse(0, $name);
            $inputs['params'][$name] = true;
        }
        return new SqlInputsIr(
            params: array_keys($inputs['params']),
            textParams: array_keys($inputs['textParams']),
            testParams: array_keys($inputs['testParams']),
            foreachCollections: $inputs['foreachCollections'],
            localInputs: $inputs['localInputs'],
            bindNames: array_keys($inputs['bindNames']),
            bindParams: array_keys($inputs['bindParams']),
            hasText: $inputs['hasText'],
            repeated: $collector->repeated,
        );
    }

    /** @param SqlNode[] $nodes */
    private function block(array $nodes): void
    {
        $outer = $this->locals;
        foreach ($nodes as $node) {
            $this->visit($node);
        }
        $this->locals = $outer;
    }

    protected function text(SqlTextNode $node): null
    {
        $this->collectReferences($node->getParams(), 'params');
        if ($node->getTextParams() !== []) {
            $this->inputs['hasText'] = true;
            $this->collectReferences($node->getTextParams(), 'textParams');
        }
        return null;
    }

    protected function bind(SqlBindNode $node): null
    {
        $name = $node->getName();
        if (isset($this->inputs['bindNames'][$name])) {
            throw new MappingException("Duplicate <bind> name: {$name}");
        }
        if (isset($this->locals[$name])) {
            throw new MappingException("Bind '{$name}' collides with a foreach variable");
        }
        $this->collectReferences($node->getExpr()->paths(), 'bindParams');
        $this->inputs['bindNames'][$name] = true;
        $this->locals[$name] = $this->scope === 0 ? 'bind' : 'loopBind';
        return null;
    }

    protected function condition(SqlIfNode $node): null
    {
        $this->collectReferences($node->getTest()->paths(), 'testParams');
        $this->block($node->getChildren());
        return null;
    }

    protected function choice(SqlChooseNode $node): null
    {
        foreach ($node->getWhens() as $when) {
            $this->collectReferences($when->getTest()->paths(), 'testParams');
            $this->block($when->getChildren());
        }
        $this->block($node->getOtherwise() ?? []);
        return null;
    }

    protected function loop(SqlForeachNode $node): null
    {
        $collection = $node->getCollection();
        if (!isset($this->locals[$collection])) {
            $this->inputs['foreachCollections'][$collection] ??= [];
        } elseif (!is_array($this->locals[$collection])) {
            throw new MappingException("Only a foreach item can be a local collection: {$collection}");
        } else {
            $this->inputs['localInputs'][$this->scope][$collection] = InputSource::Item;
        }
        // emptySql belongs to the enclosing scope, before introducing the item and index.
        if ($node->getEmptySql() !== null) {
            $this->text($node->getEmptySql());
        }
        $outer = $this->locals;
        $scope = $this->scope;
        $this->scope = $node->scope;
        $this->locals[$node->getItem()] = [
            'collection' => isset($outer[$collection]) ? null : $collection, 'scope' => $node->scope,
        ];
        if ($node->getIndex() !== null) {
            $this->locals[$node->getIndex()] = 'index';
        }
        $this->block($node->getChildren());
        $this->locals = $outer;
        $this->scope = $scope;
        return null;
    }

    protected function clause(SqlSetNode|SqlWhereNode|SqlTrimNode $node): null
    {
        $this->block($node->getChildren());
        return null;
    }

    /**
     * @param string[] $names
     * @param 'params'|'textParams'|'testParams'|'bindParams' $kind
     */
    private function collectReferences(
        array $names,
        string $kind,
    ): void {
        foreach ($names as $name) {
            $parts = explode('.', $name, 2);
            $root = $parts[0];
            $local = $this->locals[$root] ?? null;
            if ($local === null) {
                $this->recordUse(0, $name);
                $this->inputs[$kind][$name] = true;
                continue;
            }
            if ($local !== 'bind') {
                $this->inputs['localInputs'][$this->scope][$name] = match ($local) {
                    'loopBind' => InputSource::Bind,
                    'index' => InputSource::Index,
                    default => InputSource::Item,
                };
            }
            if (is_array($local)) {
                $this->recordUse($local['scope'], $name);
                $collection = $local['collection'];
                if ($collection !== null && $kind === 'params') {
                    $this->inputs['foreachCollections'][$collection][$name] = $parts[1] ?? null;
                }
            } elseif ($name !== $root) {
                throw new MappingException("Property paths are only allowed for foreach item: {$name}");
            }
        }
    }

    /** An outer value in a loop can be read many times even at a single lexical site. */
    private function recordUse(int $owner, string $path): void
    {
        if ($owner !== $this->scope || isset($this->seen[$owner][$path])) {
            $this->repeated[$owner][$path] = true;
        } else {
            $this->seen[$owner][$path] = true;
        }
    }
}
