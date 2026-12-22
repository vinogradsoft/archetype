<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Analysis\SqlVisitor;
use Archetype\Codegen\Dialect\SqlGrammar;
use Archetype\Codegen\Ir\Sql\InputSource;
use Archetype\Codegen\Ir\Sql\SqlBindNode;
use Archetype\Codegen\Ir\Sql\SqlChooseNode;
use Archetype\Codegen\Ir\Sql\SqlForeachNode;
use Archetype\Codegen\Ir\Sql\SqlIfNode;
use Archetype\Codegen\Ir\Sql\SqlNode;
use Archetype\Codegen\Ir\Sql\SqlSetNode;
use Archetype\Codegen\Ir\Sql\SqlTextNode;
use Archetype\Codegen\Ir\Sql\SqlTrimNode;
use Archetype\Codegen\Ir\Sql\SqlWhenNode;
use Archetype\Codegen\Ir\Sql\SqlWhereNode;
use Archetype\Sql\SqlDialect;
use Archetype\Sql\SqlFragments;
use Archetype\Sql\SqlLexer;
use Archetype\Sql\SqlLexicalRules;
use Archetype\Sql\SqlParameters;
use Archetype\Sql\SqlScan;

/**
 * @internal Specialize dynamic SQL without enumerating combinations of conditions.
 * @extends SqlVisitor<SqlNode|null>
 */
final class SqlFragmentPlanner extends SqlVisitor
{
    /** @var array<string, true> */
    private array $required = [];
    private int $scope = 0;
    /** @var list<SqlTextFragment> */
    public private(set) array $fragments = [];

    /** @param array<string, string> $keys */
    public function __construct(
        private readonly SqlDialect $dialect,
        private readonly ParameterBindingPlan $bindings,
        private readonly array $keys,
        private readonly bool $dialectSensitive,
    ) {}

    /**
     * Walk backwards so an unused bind never reads a property. Bind names are unique within
     * a statement. A foreach item or index can shadow one only in the body of that loop.
     * @param SqlNode[] $nodes
     * @return list<SqlNode>
     */
    public function specialize(array $nodes): array
    {
        $result = [];
        foreach (array_reverse($nodes) as $node) {
            $specialized = $this->visit($node);
            if ($specialized !== null) {
                $result[] = $specialized;
            }
        }
        return array_reverse($result);
    }

    protected function bind(SqlBindNode $node): ?SqlBindNode
    {
        if ($this->dialectSensitive && !isset($this->required[$node->getName()])) {
            return null;
        }
        $this->requireNames($node->getExpr()->getParams());
        return $node;
    }

    protected function condition(SqlIfNode $node): SqlIfNode
    {
        $this->requireNames($node->getTest()->getParams());
        return new SqlIfNode($node->getTest(), $this->specialize($node->getChildren()));
    }

    protected function choice(SqlChooseNode $node): SqlChooseNode
    {
        $whens = [];
        foreach ($node->getWhens() as $when) {
            $this->requireNames($when->getTest()->getParams());
            $whens[] = new SqlWhenNode($when->getTest(), $this->specialize($when->getChildren()));
        }
        $otherwise = $node->getOtherwise();
        return new SqlChooseNode($whens, $otherwise === null ? null : $this->specialize($otherwise));
    }

    protected function loop(SqlForeachNode $node): SqlForeachNode
    {
        $empty = $node->getEmptySql();
        $empty = $empty === null ? null : $this->text($empty);
        $outer = $this->scope;
        $this->scope = $node->scope;
        $body = $node->getChildren();
        $children = count($body) === 1 && $body[0] instanceof SqlTextNode
            ? [$this->text($body[0], wholeItem: true)]
            : $this->specialize($body);
        $this->scope = $outer;
        return new SqlForeachNode(
            $node->getCollection(), $node->getItem(), $node->getIndex(),
            $node->getOpen(), $node->getClose(), $node->getSeparator(), $node->getEmptyMode(),
            $empty, $children, $node->scope,
        );
    }

    protected function clause(SqlWhereNode|SqlSetNode|SqlTrimNode $node): SqlNode
    {
        $children = $this->specialize($node->getChildren());
        return match (true) {
            $node instanceof SqlWhereNode => new SqlWhereNode($children),
            $node instanceof SqlSetNode => new SqlSetNode($children),
            default => new SqlTrimNode(
                $children, $node->getPrefix(), $node->getSuffix(), $node->getPrefixOverrides(), $node->getSuffixOverrides(),
            ),
        };
    }

    protected function text(SqlTextNode $node, bool $wholeItem = false): SqlTextNode
    {
        $sql = $this->dialectSensitive ? SqlGrammar::specializeSql($node->getSql(), $this->dialect) : $node->getSql();
        $filter = $sql !== $node->getSql() || SqlLexicalRules::hasVariableSpans($sql);
        $inLoop = $this->scope !== 0 && $node->getParams() !== [];
        $wholeItem = $wholeItem && $node->getTextParams() === [];
        $template = $wholeItem ? SqlFragments::normalizeSql($sql, $this->dialect->lexerMode()) : $sql;
        $positions = $filter || $inLoop
            ? iterator_to_array(SqlLexer::scan($template, SqlScan::Paths, $this->dialect->lexerMode()))
            : [];
        if ($filter) {
            $active = array_fill_keys($positions, true);
            $params = array_values(array_filter($node->getParams(), static fn(string $name): bool => isset($active[$name])));
            $node = new SqlTextNode($sql, $params, SqlParameterNames::textInputs($sql, $node->getTextParams(), $this->dialect));
        }
        $this->requireNames($node->getParams());
        $this->requireNames($node->getTextParams());
        if ($inLoop || $node->getTextParams() !== []) {
            $this->planText($node, $template, $positions, $wholeItem);
        }
        return $node;
    }

    /** @param array<int, string> $positions Byte offset => original path, before flattening. */
    private function planText(SqlTextNode $node, string $sql, array $positions, bool $wholeItem): void
    {
        $locals = [];
        $params = [];
        foreach ($node->getParams() as $name) {
            $binding = $this->bindings->locals[$this->scope][$name] ?? null;
            if ($binding === null) {
                $params[] = $name;
            } else {
                $locals[$name] = $binding;
            }
        }
        if ($locals === []) {
            if ($node->getTextParams() !== []) {
                $sql = SqlParameters::replaceParamKeys(
                    $sql, SqlParameterNames::replacements($params, $this->keys), $this->dialect->lexerMode(),
                );
                $this->fragments[] = new SqlTextFragment([$sql], $this->dialect, $node, $params);
            }
            return;
        }

        // A flattened argument such as scope__id may itself name an item in the same SQL.
        $keys = SqlParameterNames::replacements($params, $this->keys);
        $parts = [];
        $literal = '';
        $start = 0;
        $missing = $locals;
        foreach ($positions as $offset => $name) {
            if (!isset($locals[$name]) && !isset($keys[$name])) {
                continue;
            }
            $literal .= substr($sql, $start, $offset + 1 - $start);
            $start = $offset + 1 + strlen($name);
            if (isset($locals[$name])) {
                $parts[] = $literal;
                $parts[] = $locals[$name];
                unset($missing[$name]);
                $literal = '';
            } else {
                $literal .= $keys[$name];
            }
        }
        if ($missing !== []) {
            throw new \RuntimeException('Cannot locate foreach placeholder for ' . array_key_first($missing));
        }
        $literal .= substr($sql, $start);
        if ($literal !== '') {
            $parts[] = $literal;
        }
        $this->fragments[] = new SqlTextFragment($parts, $this->dialect, $node, $params, $wholeItem);
    }

    /**
     * @param string[] $params
     */
    private function requireNames(array $params): void
    {
        foreach ($params as $param) {
            $binding = $this->bindings->locals[$this->scope][$param] ?? $this->bindings->inputs[$param] ?? null;
            if ($binding?->source === InputSource::Bind) {
                $this->required[$binding->root] = true;
            }
        }
    }
}
