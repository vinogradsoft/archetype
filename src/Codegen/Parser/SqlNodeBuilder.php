<?php
declare(strict_types=1);

namespace Archetype\Codegen\Parser;

use Archetype\Codegen\Ir\Sql\SqlBindNode;
use Archetype\Codegen\Ir\Sql\SqlChooseNode;
use Archetype\Codegen\Ir\Sql\SqlForeachNode;
use Archetype\Codegen\Ir\Sql\SqlIfNode;
use Archetype\Codegen\Ir\Sql\SqlSetNode;
use Archetype\Codegen\Ir\Sql\SqlTestExpr;
use Archetype\Codegen\Ir\Sql\SqlTextNode;
use Archetype\Codegen\Ir\Sql\SqlTrimNode;
use Archetype\Codegen\Ir\Sql\SqlWhenNode;
use Archetype\Codegen\Ir\Sql\SqlWhereNode;
use Archetype\Codegen\Runtime\SqlHelper;
use DOMElement;

/**
 * @phpstan-type SqlInputs array{
 *     params: array<string, true>, textParams: array<string, true>,
 *     testParams: array<string, true>, foreachCollections: array<string, array<string, ?string>>,
 *     bindNames: array<string, true>, bindParams: array<string, true>, hasText: bool
 * }
 */
final class SqlNodeBuilder
{
    use MapperParserHelpers;

    /**
     * @param array<string, DOMElement> $sqlFragments
     */
    public function __construct(
        private readonly array $sqlFragments,
    ) {}

    /**
     * @param string[] $ignoreTags
     * @param list<string> $stack
     * @return array<\Archetype\Codegen\Ir\Sql\SqlNode>
     */
    public function buildSqlNodes(
        DOMElement $node,
        array $stack = [],
        array $ignoreTags = [],
        bool $allowDynamic = true,
    ): array
    {
        $nodes = [];
        // Only independently normalized SQL blocks discard outer whitespace. Includes and
        // conditions can contribute a leading or trailing separator to their parent.
        $trimEdges = in_array($node->tagName, [
            'select', 'insert', 'update', 'delete', 'selectKey', 'where', 'set', 'trim', 'foreach',
        ], true);
        foreach ($node->childNodes as $child) {
            $type = $child->nodeType;
            if ($type === XML_ELEMENT_NODE) {
                /** @var DOMElement $child */
                if (in_array($child->nodeName, $ignoreTags, true)) {
                    continue;
                }
                if ($child->nodeName === 'include') {
                    $nodes = array_merge($nodes, $this->buildIncludeNodes($child, $stack, $allowDynamic));
                    continue;
                }
                if (!$allowDynamic) {
                    throw new MapperParseException("Nested tag is not allowed inside <{$node->nodeName}>");
                }
                $nodes[] = match ($child->nodeName) {
                    'if' => $this->parseIfNode($child, $stack),
                    'choose' => $this->parseChooseNode($child, $stack),
                    'where' => $this->parseWhereNode($child, $stack),
                    'set' => $this->parseSetNode($child, $stack),
                    'trim' => $this->parseTrimNode($child, $stack),
                    'foreach' => $this->parseForeachNode($child, $stack),
                    'bind' => $this->parseBindNode($child),
                    default => throw new MapperParseException("Nested tag is not allowed inside <{$node->nodeName}>"),
                };
                continue;
            }
            if ($type === XML_TEXT_NODE || $type === XML_CDATA_SECTION_NODE) {
                $text = $child->nodeValue ?? '';
                if ($text === '' || ($trimEdges && ($nodes === [] || $child->nextSibling === null) && trim($text) === '')) {
                    continue;
                }
                $nodes[] = SqlTextProcessor::parse($text);
            }
        }
        return $nodes;
    }

    /**
     * @param list<string> $stack
     * @return array<\Archetype\Codegen\Ir\Sql\SqlNode>
     */
    private function buildIncludeNodes(DOMElement $node, array $stack, bool $allowDynamic): array
    {
        $this->assertAllowedAttributes($node, ['refid']);
        $refid = $this->requireAttribute($node, 'refid');

        if (!isset($this->sqlFragments[$refid])) {
            throw new MapperParseException("Unknown <sql> fragment id: {$refid}");
        }

        if (in_array($refid, $stack, true)) {
            $path = implode(' -> ', [...$stack, $refid]);
            throw new MapperParseException("Circular <include> reference: {$path}");
        }

        return $this->buildSqlNodes($this->sqlFragments[$refid], [...$stack, $refid], [], $allowDynamic);
    }

    /** @param list<string> $stack */
    private function parseIfNode(DOMElement $node, array $stack): SqlIfNode
    {
        $this->assertAllowedAttributes($node, ['test']);
        $test = $this->requireAttribute($node, 'test');
        $expr = $this->parseTestExpr($test);
        $children = $this->buildSqlNodes($node, $stack);
        return new SqlIfNode($expr, $children);
    }

    /** @param list<string> $stack */
    private function parseChooseNode(DOMElement $node, array $stack): SqlChooseNode
    {
        $this->assertAllowedAttributes($node, []);
        $whens = [];
        $otherwise = null;

        foreach ($node->childNodes as $child) {
            if ($child->nodeType !== XML_ELEMENT_NODE) {
                continue;
            }
            /** @var DOMElement $child */
            if ($child->nodeName === 'when') {
                $this->assertAllowedAttributes($child, ['test']);
                $test = $this->requireAttribute($child, 'test');
                $expr = $this->parseTestExpr($test);
                $children = $this->buildSqlNodes($child, $stack);
                $whens[] = new SqlWhenNode($expr, $children);
                continue;
            }
            if ($child->nodeName === 'otherwise') {
                if ($otherwise !== null) {
                    throw new MapperParseException('Only one <otherwise> is allowed in <choose>');
                }
                $this->assertAllowedAttributes($child, []);
                $otherwise = $this->buildSqlNodes($child, $stack);
                continue;
            }
            throw new MapperParseException("Unsupported tag in <choose>: <{$child->nodeName}>");
        }

        if ($whens === []) {
            throw new MapperParseException('<choose> requires at least one <when>');
        }

        return new SqlChooseNode($whens, $otherwise);
    }

    /** @param list<string> $stack */
    private function parseWhereNode(DOMElement $node, array $stack): SqlWhereNode
    {
        $this->assertAllowedAttributes($node, []);
        $children = $this->buildSqlNodes($node, $stack);
        return new SqlWhereNode($children);
    }

    /** @param list<string> $stack */
    private function parseSetNode(DOMElement $node, array $stack): SqlSetNode
    {
        $this->assertAllowedAttributes($node, []);
        $children = $this->buildSqlNodes($node, $stack);
        return new SqlSetNode($children);
    }

    /** @param list<string> $stack */
    private function parseTrimNode(DOMElement $node, array $stack): SqlTrimNode
    {
        $this->assertAllowedAttributes($node, ['prefix', 'suffix', 'prefixOverrides', 'suffixOverrides']);
        $prefix = $this->readOptionalAttribute($node, 'prefix');
        $suffix = $this->readOptionalAttribute($node, 'suffix');
        $prefixOverrides = $this->parseOverrideList($node->getAttribute('prefixOverrides'));
        $suffixOverrides = $this->parseOverrideList($node->getAttribute('suffixOverrides'));
        $this->assertNoPlaceholderSyntaxInStaticSqlAttribute($prefix, '<trim>', 'prefix');
        $this->assertNoPlaceholderSyntaxInStaticSqlAttribute($suffix, '<trim>', 'suffix');
        foreach ($prefixOverrides as $token) {
            $this->assertNoPlaceholderSyntaxInStaticSqlAttribute($token, '<trim>', 'prefixOverrides');
        }
        foreach ($suffixOverrides as $token) {
            $this->assertNoPlaceholderSyntaxInStaticSqlAttribute($token, '<trim>', 'suffixOverrides');
        }
        $children = $this->buildSqlNodes($node, $stack);
        return new SqlTrimNode($children, $prefix, $suffix, $prefixOverrides, $suffixOverrides);
    }

    /** @param list<string> $stack */
    private function parseForeachNode(DOMElement $node, array $stack): SqlForeachNode
    {
        $this->assertAllowedAttributes($node, [
            'collection',
            'item',
            'index',
            'key',
            'value',
            'open',
            'close',
            'separator',
            'empty',
        ]);
        $collection = $this->requireAttribute($node, 'collection');
        if (!$this->isValidIdentifier($collection)) {
            throw new MapperParseException("Invalid foreach collection: {$collection}");
        }

        $index = $this->readOptionalAttribute($node, 'index');
        $key = $this->readOptionalAttribute($node, 'key');
        if ($index !== null && $key !== null) {
            throw new MapperParseException('foreach attributes index and key cannot be used together');
        }
        $index = $key ?? $index;
        if ($index !== null && !$this->isValidIdentifier($index)) {
            throw new MapperParseException("Invalid foreach index name: {$index}");
        }

        $item = $this->readOptionalAttribute($node, 'item');
        $value = $this->readOptionalAttribute($node, 'value');
        if ($item !== null && $value !== null) {
            throw new MapperParseException('foreach attributes item and value cannot be used together');
        }
        $item = $value ?? $item ?? 'item';
        if ($item === '' || !$this->isValidIdentifier($item)) {
            throw new MapperParseException("Invalid foreach item name: {$item}");
        }
        if ($item === $index) {
            throw new MapperParseException('foreach item and index must have distinct names');
        }

        $open = $this->readOptionalAttribute($node, 'open');
        $close = $this->readOptionalAttribute($node, 'close');
        $separator = null;
        if ($node->hasAttribute('separator')) {
            $rawSeparator = $node->getAttribute('separator');
            $separator = $rawSeparator !== '' ? $rawSeparator : null;
        }
        $this->assertNoPlaceholderSyntaxInStaticSqlAttribute($open, '<foreach>', 'open');
        $this->assertNoPlaceholderSyntaxInStaticSqlAttribute($close, '<foreach>', 'close');
        $this->assertNoPlaceholderSyntaxInStaticSqlAttribute($separator, '<foreach>', 'separator');
        $empty = $this->readOptionalAttribute($node, 'empty');
        $emptyMode = 'skip';
        $emptySql = null;
        if ($empty !== null) {
            $lower = strtolower($empty);
            if (in_array($lower, ['skip', 'error', 'null'], true)) {
                $emptyMode = $lower;
            } else {
                $emptyMode = 'sql';
                $emptySql = SqlTextProcessor::parse($empty);
                if ($this->isForeachEmptyBindOnly() && $emptySql->getTextParams() !== []) {
                    throw new MapperParseException(
                        "Placeholder '\${...}' is not allowed in <foreach empty=\"...\"> when ARCHETYPE_MAPPER_FOREACH_EMPTY_BIND_ONLY=1; use '#{...}'"
                    );
                }
            }
        }

        $children = $this->buildSqlNodes($node, $stack);
        return new SqlForeachNode($collection, $item, $index, $open, $close, $separator, $emptyMode, $emptySql, $children);
    }

    private function parseBindNode(DOMElement $node): SqlBindNode
    {
        $this->assertAllowedAttributes($node, ['name', 'value']);
        $name = $this->requireAttribute($node, 'name');
        if (!$this->isValidIdentifier($name)) {
            throw new MapperParseException("Invalid bind name: {$name}");
        }
        $value = $this->requireAttribute($node, 'value');
        $parser = new BindExpressionParser();
        $expr = $parser->parse($value);

        return new SqlBindNode($name, $expr);
    }

    private function parseTestExpr(string $test): SqlTestExpr
    {
        $parser = new TestExpressionParser();
        return $parser->parse($test);
    }

    /**
     * @return string[]
     */
    private function parseOverrideList(string $raw): array
    {
        $raw = trim($raw);
        if ($raw === '') {
            return [];
        }
        $parts = array_map('trim', explode('|', $raw));
        $parts = array_filter($parts, static fn(string $part): bool => $part !== '');
        return array_values($parts);
    }

    private function assertNoPlaceholderSyntaxInStaticSqlAttribute(
        ?string $value,
        string $nodeContext,
        string $attribute
    ): void {
        if ($value === null || $value === '') {
            return;
        }
        if (str_contains($value, '#{') || str_contains($value, '${')) {
            throw new MapperParseException(
                "Placeholder syntax is not supported in {$nodeContext} attribute '{$attribute}'; use literal SQL token"
            );
        }
    }

    private function isForeachEmptyBindOnly(): bool
    {
        $raw = getenv('ARCHETYPE_MAPPER_FOREACH_EMPTY_BIND_ONLY');
        if ($raw === false) {
            return false;
        }

        $value = strtolower(trim($raw));
        return in_array($value, ['1', 'true', 'yes', 'on'], true);
    }

    /**
     * @param array<\Archetype\Codegen\Ir\Sql\SqlNode> $nodes
     * @return array{
     *     params: list<string>, textParams: list<string>, testParams: list<string>,
     *     foreachCollections: array<string, array<string, ?string>>, bindNames: list<string>, bindParams: list<string>,
     *     hasText: bool
     * }
     */
    public function collectSqlNodeParams(array $nodes): array
    {
        $inputs = [
            'params' => [], 'textParams' => [], 'testParams' => [], 'foreachCollections' => [],
            'bindNames' => [], 'bindParams' => [], 'hasText' => false,
        ];
        $this->collectScope($nodes, $inputs, []);

        // A valid reference to a bind has already been consumed in its lexical
        // scope. A remaining input with that name cannot be a method argument.
        if ($inputs['bindNames'] !== []) {
            foreach (['params', 'textParams', 'testParams', 'foreachCollections', 'bindParams'] as $kind) {
                foreach ($inputs[$kind] as $param => $_) {
                    $root = explode('.', $param, 2)[0];
                    if (isset($inputs['bindNames'][$root])) {
                        throw new MapperParseException("Bind '{$root}' used before definition or outside its scope");
                    }
                }
            }
        }

        return [
            'params' => array_keys($inputs['params']),
            'textParams' => array_keys($inputs['textParams']),
            'testParams' => array_keys($inputs['testParams']),
            'foreachCollections' => $inputs['foreachCollections'],
            'bindNames' => array_keys($inputs['bindNames']),
            'bindParams' => array_keys($inputs['bindParams']),
            'hasText' => $inputs['hasText'],
        ];
    }

    /**
     * @param array<\Archetype\Codegen\Ir\Sql\SqlNode> $nodes
     * @param SqlInputs $inputs
     * @param array<string, 'bind'|'index'|array{collection:?string}> $locals
     */
    private function collectScope(array $nodes, array &$inputs, array $locals): void
    {
        foreach ($nodes as $node) {
            if ($node instanceof SqlTextNode) {
                $this->collectReferences($node->getParams(), $locals, $inputs['params'], $inputs['foreachCollections']);
                if ($node->getTextParams() !== []) {
                    $inputs['hasText'] = true;
                    $this->collectReferences($node->getTextParams(), $locals, $inputs['textParams']);
                }
            } elseif ($node instanceof SqlBindNode) {
                $name = $node->getName();
                if (isset($inputs['bindNames'][$name])) {
                    throw new MapperParseException("Duplicate <bind> name: {$name}");
                }
                if (isset($locals[$name])) {
                    throw new MapperParseException("Bind '{$name}' collides with a foreach variable");
                }
                $this->collectReferences($node->getExpr()->getParams(), $locals, $inputs['bindParams']);
                $inputs['bindNames'][$name] = true;
                $locals[$name] = 'bind';
            } elseif ($node instanceof SqlChooseNode) {
                foreach ($node->getWhens() as $when) {
                    $this->collectReferences($when->getTest()->getParams(), $locals, $inputs['testParams']);
                    $this->collectScope($when->getChildren(), $inputs, $locals);
                }
                if ($node->getOtherwise() !== null) {
                    $this->collectScope($node->getOtherwise(), $inputs, $locals);
                }
            } elseif ($node instanceof SqlForeachNode) {
                $collection = $node->getCollection();
                if (!isset($locals[$collection])) {
                    $inputs['foreachCollections'][$collection] ??= [];
                } elseif (!is_array($locals[$collection])) {
                    throw new MapperParseException("Only a foreach item can be a local collection: {$collection}");
                }
                if ($node->getEmptySql() !== null) {
                    $this->collectScope([$node->getEmptySql()], $inputs, $locals);
                }
                $inner = $locals;
                // Only items taken directly from a method argument describe that argument's element shape.
                $inner[$node->getItem()] = ['collection' => isset($locals[$collection]) ? null : $collection];
                if ($node->getIndex() !== null) {
                    $inner[$node->getIndex()] = 'index';
                }
                $this->collectScope($node->getChildren(), $inputs, $inner);
            } elseif ($node instanceof SqlIfNode || $node instanceof SqlWhereNode
                || $node instanceof SqlSetNode || $node instanceof SqlTrimNode) {
                if ($node instanceof SqlIfNode) {
                    $this->collectReferences($node->getTest()->getParams(), $locals, $inputs['testParams']);
                }
                $this->collectScope($node->getChildren(), $inputs, $locals);
            }
        }
    }

    /**
     * @param string[] $names
     * @param array<string, 'bind'|'index'|array{collection:?string}> $locals
     * @param array<string, true> $inputs
     * @param array<string, array<string, ?string>> $bindings
     */
    private function collectReferences(array $names, array $locals, array &$inputs, array &$bindings = []): void
    {
        foreach ($names as $name) {
            $parts = explode('.', $name, 2);
            $root = $parts[0];
            if (!isset($locals[$root])) {
                $inputs[$name] = true;
            } elseif (is_array($locals[$root])) {
                $collection = $locals[$root]['collection'];
                if ($collection !== null && isset($bindings[$collection])) {
                    $bindings[$collection][$name] = $parts[1] ?? null;
                }
            } elseif ($name !== $root) {
                throw new MapperParseException("Property paths are only allowed for foreach item: {$name}");
            }
        }
    }

    /**
     * @param array<\Archetype\Codegen\Ir\Sql\SqlNode> $nodes
     */
    public function tryRenderStaticSql(array $nodes): ?string
    {
        $parts = [];
        foreach ($nodes as $node) {
            if ($node instanceof SqlTextNode) {
                $parts[] = $node->getSql();
                continue;
            }
            if ($node instanceof SqlWhereNode) {
                $inner = $this->tryRenderStaticSql($node->getChildren());
                if ($inner === null) {
                    return null;
                }
                $parts[] = SqlHelper::applyWhere($inner);
                continue;
            }
            if ($node instanceof SqlSetNode) {
                $inner = $this->tryRenderStaticSql($node->getChildren());
                if ($inner === null) {
                    return null;
                }
                $parts[] = SqlHelper::applySet($inner);
                continue;
            }
            if ($node instanceof SqlTrimNode) {
                $inner = $this->tryRenderStaticSql($node->getChildren());
                if ($inner === null) {
                    return null;
                }
                $parts[] = SqlHelper::applyTrim(
                    $inner,
                    $node->getPrefix(),
                    $node->getSuffix(),
                    $node->getPrefixOverrides(),
                    $node->getSuffixOverrides()
                );
                continue;
            }
            return null;
        }
        return SqlHelper::normalizeSql(implode('', $parts));
    }

    /**
     * Inspect all branches of a dynamic statement, keeping subqueries inside their parentheses.
     * This text is only used for statement-level checks. Never execute it.
     *
     * @param array<\Archetype\Codegen\Ir\Sql\SqlNode> $nodes
     */
    public function sqlForValidation(array $nodes): string
    {
        $sql = '';
        foreach ($nodes as $node) {
            if ($node instanceof SqlTextNode) {
                $sql .= $node->getSql();
            } elseif ($node instanceof SqlChooseNode) {
                foreach ($node->getWhens() as $when) {
                    $sql .= ' ' . $this->sqlForValidation($when->getChildren());
                }
                $sql .= ' ' . $this->sqlForValidation($node->getOtherwise() ?? []) . ' ';
            } elseif ($node instanceof SqlForeachNode) {
                $sql .= ' ' . $node->getOpen() . $this->sqlForValidation($node->getChildren())
                    . $node->getClose() . ' ' . $node->getEmptySql()?->getSql() . ' ';
            } elseif ($node instanceof SqlTrimNode) {
                $sql .= ' ' . SqlHelper::applyTrim(
                    $this->sqlForValidation($node->getChildren()),
                    $node->getPrefix(),
                    $node->getSuffix(),
                    $node->getPrefixOverrides(),
                    $node->getSuffixOverrides(),
                ) . ' ';
            } elseif ($node instanceof SqlIfNode || $node instanceof SqlWhereNode || $node instanceof SqlSetNode) {
                $sql .= ' ' . $this->sqlForValidation($node->getChildren()) . ' ';
            }
        }
        return $sql;
    }
}
