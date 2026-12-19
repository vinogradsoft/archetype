<?php
declare(strict_types=1);

namespace Archetype\Codegen\Parser;

use Archetype\Codegen\Analysis\SqlAlternatives;
use Archetype\Codegen\Dialect\SqlDialect;
use Archetype\Codegen\Ir\Sql\InputSource;
use Archetype\Codegen\Ir\Sql\SqlBindNode;
use Archetype\Codegen\Ir\Sql\SqlChooseNode;
use Archetype\Codegen\Ir\Sql\SqlExpression;
use Archetype\Codegen\Ir\Sql\SqlForeachNode;
use Archetype\Codegen\Ir\Sql\SqlIfNode;
use Archetype\Codegen\Ir\Sql\SqlNode;
use Archetype\Codegen\Ir\Sql\SqlSetNode;
use Archetype\Codegen\Ir\Sql\SqlTextNode;
use Archetype\Codegen\Ir\Sql\SqlTrimNode;
use Archetype\Codegen\Ir\Sql\SqlWhenNode;
use Archetype\Codegen\Ir\Sql\SqlWhereNode;
use Archetype\Codegen\Runtime\SqlHelper;
use Archetype\Codegen\Runtime\SqlLexer;
use DOMElement;

/**
 * @phpstan-type SqlInputs array{
 *     params: array<string, true>, textParams: array<string, true>,
 *     testParams: array<string, true>, foreachCollections: array<string, array<string, ?string>>,
 *     localInputs: array<int, array<string, InputSource>>,
 *     bindNames: array<string, true>, bindParams: array<string, true>, hasText: bool
 * }
 */
final class SqlNodeBuilder
{
    use MapperParserHelpers;

    private int $nextScope = 0;

    /**
     * @param array<string, DOMElement> $sqlFragments
     */
    public function __construct(
        private readonly array $sqlFragments,
        public readonly ?SqlDialect $dialect = null,
    ) {}

    public function forDialect(SqlDialect $dialect): self
    {
        return $this->dialect === $dialect ? $this : new self($this->sqlFragments, $dialect);
    }

    /**
     * @param string[] $ignoreTags
     * @param list<string> $stack
     * @return SqlNode[]
     */
    public function buildSqlNodes(
        DOMElement $node,
        array $stack = [],
        array $ignoreTags = [],
        bool $allowDynamic = true,
    ): array
    {
        $outer = in_array($node->tagName, ['select', 'insert', 'update', 'delete', 'selectKey'], true);
        // The common case needs neither include expansion nor a source map.
        $only = $node->firstChild;
        $trimEdges = $outer || in_array($node->tagName, ['where', 'set', 'trim', 'foreach'], true);
        if ($only instanceof \DOMText && $only->nextSibling === null) {
            $text = $only->data;
            if ($text === '' || ($trimEdges && trim($text) === '')) {
                return [];
            }
            return [SqlTextProcessor::parse($text, bounded: !$outer, dialect: $this->dialect)];
        }

        $nodes = [];
        $text = '';
        $sources = [];
        $origin = null;
        foreach ($this->expand($node, $stack, $ignoreTags) as [$child, $path]) {
            $fragment = $path === [] ? null : $path[array_key_last($path)];
            if ($child instanceof \DOMText) {
                // XML comments, CDATA and includes are transparent to the SQL lexer.
                if ($fragment !== $origin) {
                    $sources[strlen($text)] = $origin = $fragment;
                }
                $text .= $child->data;
                continue;
            }
            if ($text !== '' && !($trimEdges && $nodes === [] && trim($text) === '')) {
                $nodes[] = SqlTextProcessor::parse($text, $sources, beforeDynamicTag: true, dialect: $this->dialect);
            }
            $text = '';
            $sources = [];
            $origin = null;
            try {
                if (!$allowDynamic) {
                    throw new MapperParseException("Nested tag is not allowed inside <{$node->nodeName}>");
                }
                $nodes[] = match ($child->nodeName) {
                    'if' => $this->parseIfNode($child, $path),
                    'choose' => $this->parseChooseNode($child, $path),
                    'where' => $this->parseWhereNode($child, $path),
                    'set' => $this->parseSetNode($child, $path),
                    'trim' => $this->parseTrimNode($child, $path),
                    'foreach' => $this->parseForeachNode($child, $path),
                    'bind' => $this->parseBindNode($child),
                    default => throw new MapperParseException("Nested tag is not allowed inside <{$node->nodeName}>"),
                };
            } catch (MapperParseException $error) {
                throw $fragment === null ? $error : $error->inFragment($fragment);
            }
        }
        if ($text !== '' && !($trimEdges && trim($text) === '')) {
            $nodes[] = SqlTextProcessor::parse($text, $sources, bounded: !$outer || $nodes !== [], dialect: $this->dialect);
        }
        return $nodes;
    }

    /**
     * Expand just this level. Branches get their own buffer and inherit the include stack.
     * @param list<string> $stack
     * @param string[] $ignoreTags
     * @return \Generator<int, array{\DOMText|DOMElement, list<string>}>
     */
    private function expand(DOMElement $node, array $stack, array $ignoreTags = []): \Generator
    {
        foreach ($node->childNodes as $child) {
            if ($child instanceof \DOMText) {
                yield [$child, $stack];
                continue;
            }
            if (!$child instanceof DOMElement || in_array($child->nodeName, $ignoreTags, true)) {
                continue;
            }
            if ($child->nodeName !== 'include') {
                yield [$child, $stack];
                continue;
            }
            $this->assertAllowedAttributes($child, ['refid']);
            $this->assertEmptyTag($child);
            $refid = $this->requireAttribute($child, 'refid');
            if (!isset($this->sqlFragments[$refid])) {
                throw new MapperParseException("Unknown <sql> fragment id: {$refid}");
            }
            if (in_array($refid, $stack, true)) {
                $path = implode(' -> ', [...$stack, $refid]);
                throw new MapperParseException("Circular <include> reference: {$path}");
            }
            try {
                yield from $this->expand($this->sqlFragments[$refid], [...$stack, $refid]);
            } catch (MapperParseException $error) {
                throw $error->inFragment($refid);
            }
        }
    }

    private function isFormatting(\DOMNode $child): bool
    {
        return $child->nodeType === XML_COMMENT_NODE
            || (($child->nodeType === XML_TEXT_NODE || $child->nodeType === XML_CDATA_SECTION_NODE)
                && trim($child->nodeValue ?? '', " \t\r\n") === '');
    }

    private function assertEmptyTag(DOMElement $node): void
    {
        foreach ($node->childNodes as $child) {
            if (!$this->isFormatting($child)) {
                throw new MapperParseException("<{$node->nodeName}> must be empty except for whitespace and XML comments");
            }
        }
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
            if ($this->isFormatting($child)) {
                continue;
            }
            if ($child->nodeType !== XML_ELEMENT_NODE) {
                throw new MapperParseException('SQL text in <choose> must be inside <when> or <otherwise>');
            }
            /** @var DOMElement $child */
            if ($child->nodeName === 'when') {
                if ($otherwise !== null) {
                    throw new MapperParseException('Unexpected <when> after <otherwise> in <choose>');
                }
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

        // These are literal SQL fragments. A boundary space can separate two keywords.
        $open = $this->sqlAttribute($node, 'open');
        $close = $this->sqlAttribute($node, 'close');
        $separator = $this->sqlAttribute($node, 'separator');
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
                $emptySql = SqlTextProcessor::parse($empty, dialect: $this->dialect);
                if ($this->isForeachEmptyBindOnly() && $emptySql->getTextParams() !== []) {
                    throw new MapperParseException(
                        "Placeholder '\${...}' is not allowed in <foreach empty=\"...\"> when ARCHETYPE_MAPPER_FOREACH_EMPTY_BIND_ONLY=1; use '#{...}'"
                    );
                }
            }
        }

        $children = $this->buildSqlNodes($node, $stack);
        return new SqlForeachNode($collection, $item, $index, $open, $close, $separator, $emptyMode, $emptySql, $children, ++$this->nextScope);
    }

    private function sqlAttribute(DOMElement $node, string $name): ?string
    {
        $value = $node->getAttribute($name);
        return $value === '' ? null : $value;
    }

    private function parseBindNode(DOMElement $node): SqlBindNode
    {
        $this->assertAllowedAttributes($node, ['name', 'value']);
        $this->assertEmptyTag($node);
        $name = $this->requireAttribute($node, 'name');
        if (!$this->isValidIdentifier($name)) {
            throw new MapperParseException("Invalid bind name: {$name}");
        }
        $value = $this->requireAttribute($node, 'value');
        $parser = new BindExpressionParser();
        $expr = $parser->parse($value);

        return new SqlBindNode($name, $expr);
    }

    private function parseTestExpr(string $test): SqlExpression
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
     * @param SqlNode[] $nodes
     * @return array{
     *     params: list<string>, textParams: list<string>, testParams: list<string>,
     *     foreachCollections: array<string, array<string, ?string>>, bindNames: list<string>, bindParams: list<string>,
     *     localInputs: array<int, array<string, InputSource>>, hasText: bool
     * }
     */
    public function collectSqlNodeParams(array $nodes): array
    {
        $inputs = [
            'params' => [], 'textParams' => [], 'testParams' => [], 'foreachCollections' => [],
            'localInputs' => [], 'bindNames' => [], 'bindParams' => [], 'hasText' => false,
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
            'localInputs' => $inputs['localInputs'],
            'bindNames' => array_keys($inputs['bindNames']),
            'bindParams' => array_keys($inputs['bindParams']),
            'hasText' => $inputs['hasText'],
        ];
    }

    /**
     * @param SqlNode[] $nodes
     * @param SqlInputs $inputs
     * @param array<string, 'bind'|'loopBind'|'index'|array{collection:?string}> $locals
     */
    private function collectScope(array $nodes, array &$inputs, array $locals, int $scope = 0): void
    {
        foreach ($nodes as $node) {
            if ($node instanceof SqlTextNode) {
                $this->collectReferences($node->getParams(), $locals, $scope, $inputs, 'params');
                if ($node->getTextParams() !== []) {
                    $inputs['hasText'] = true;
                    $this->collectReferences($node->getTextParams(), $locals, $scope, $inputs, 'textParams');
                }
            } elseif ($node instanceof SqlBindNode) {
                $name = $node->getName();
                if (isset($inputs['bindNames'][$name])) {
                    throw new MapperParseException("Duplicate <bind> name: {$name}");
                }
                if (isset($locals[$name])) {
                    throw new MapperParseException("Bind '{$name}' collides with a foreach variable");
                }
                $this->collectReferences($node->getExpr()->getParams(), $locals, $scope, $inputs, 'bindParams');
                $inputs['bindNames'][$name] = true;
                $locals[$name] = $scope === 0 ? 'bind' : 'loopBind';
            } elseif ($node instanceof SqlChooseNode) {
                foreach ($node->getWhens() as $when) {
                    $this->collectReferences($when->getTest()->getParams(), $locals, $scope, $inputs, 'testParams');
                    $this->collectScope($when->getChildren(), $inputs, $locals, $scope);
                }
                if ($node->getOtherwise() !== null) {
                    $this->collectScope($node->getOtherwise(), $inputs, $locals, $scope);
                }
            } elseif ($node instanceof SqlForeachNode) {
                $collection = $node->getCollection();
                if (!isset($locals[$collection])) {
                    $inputs['foreachCollections'][$collection] ??= [];
                } elseif (!is_array($locals[$collection])) {
                    throw new MapperParseException("Only a foreach item can be a local collection: {$collection}");
                } else {
                    $inputs['localInputs'][$scope][$collection] = InputSource::Item;
                }
                if ($node->getEmptySql() !== null) {
                    $this->collectScope([$node->getEmptySql()], $inputs, $locals, $scope);
                }
                $inner = $locals;
                // Only items taken directly from a method argument describe that argument's element shape.
                $inner[$node->getItem()] = ['collection' => isset($locals[$collection]) ? null : $collection];
                if ($node->getIndex() !== null) {
                    $inner[$node->getIndex()] = 'index';
                }
                $this->collectScope($node->getChildren(), $inputs, $inner, $node->scope);
            } elseif ($node instanceof SqlIfNode || $node instanceof SqlWhereNode
                || $node instanceof SqlSetNode || $node instanceof SqlTrimNode) {
                if ($node instanceof SqlIfNode) {
                    $this->collectReferences($node->getTest()->getParams(), $locals, $scope, $inputs, 'testParams');
                }
                $this->collectScope($node->getChildren(), $inputs, $locals, $scope);
            } else {
                throw new MapperParseException('Unsupported SQL node ' . $node::class);
            }
        }
    }

    /**
     * @param string[] $names
     * @param array<string, 'bind'|'loopBind'|'index'|array{collection:?string}> $locals
     * @param SqlInputs $inputs
     * @param 'params'|'textParams'|'testParams'|'bindParams' $kind
     */
    private function collectReferences(
        array $names,
        array $locals,
        int $scope,
        array &$inputs,
        string $kind,
    ): void {
        foreach ($names as $name) {
            $parts = explode('.', $name, 2);
            $root = $parts[0];
            if (!isset($locals[$root])) {
                $inputs[$kind][$name] = true;
                continue;
            }
            if ($locals[$root] !== 'bind') {
                $inputs['localInputs'][$scope][$name] = match ($locals[$root]) {
                    'loopBind' => InputSource::Bind,
                    'index' => InputSource::Index,
                    default => InputSource::Item,
                };
            }
            if (is_array($locals[$root])) {
                $collection = $locals[$root]['collection'];
                if ($collection !== null && $kind === 'params') {
                    $inputs['foreachCollections'][$collection][$name] = $parts[1] ?? null;
                }
            } elseif ($name !== $root) {
                throw new MapperParseException("Property paths are only allowed for foreach item: {$name}");
            }
        }
    }

    /**
     * @param SqlNode[] $nodes
     */
    public function tryRenderStaticSql(array $nodes): ?string
    {
        return $this->renderText($nodes, forValidation: false);
    }

    /**
     * Inspect all branches for statement-level checks, preserving subquery boundaries.
     * Never execute this text or infer collection keys from it.
     * @param SqlNode[] $nodes
     */
    public function sqlForValidation(array $nodes): string
    {
        return $this->renderText($nodes, forValidation: true);
    }

    /**
     * Static SQL stops at the first dynamic node. Validation visits every alternative
     * and keeps its contents separate, without inventing WHERE or SET keywords.
     * @param SqlNode[] $nodes
     * @return ($forValidation is true ? string : string|null)
     */
    private function renderText(array $nodes, bool $forValidation): ?string
    {
        $sql = '';
        foreach ($nodes as $node) {
            if ($node instanceof SqlTextNode) {
                $sql .= $node->getSql();
            } elseif ($node instanceof SqlWhereNode || $node instanceof SqlSetNode || $node instanceof SqlTrimNode) {
                $inner = $this->renderText($node->getChildren(), $forValidation);
                if ($inner === null) {
                    return null;
                }
                if (!$forValidation || $node instanceof SqlTrimNode) {
                    $inner = SqlAlternatives::wrap($node, $inner);
                }
                $sql .= $forValidation ? ' ' . $inner . ' ' : $inner;
            } elseif (!$forValidation) {
                return null;
            } elseif ($node instanceof SqlChooseNode) {
                foreach ($node->getWhens() as $when) {
                    $sql .= ' ' . $this->sqlForValidation($when->getChildren());
                }
                $sql .= ' ' . $this->sqlForValidation($node->getOtherwise() ?? []) . ' ';
            } elseif ($node instanceof SqlForeachNode) {
                $sql .= ' ' . $node->getOpen() . $this->sqlForValidation($node->getChildren())
                    . $node->getClose() . ' ' . $node->getEmptySql()?->getSql() . ' ';
            } elseif ($node instanceof SqlIfNode) {
                $sql .= ' ' . $this->sqlForValidation($node->getChildren()) . ' ';
            } elseif (!$node instanceof SqlBindNode) {
                throw new MapperParseException('Unsupported SQL node ' . $node::class);
            }
        }
        if ($forValidation) {
            return $sql;
        }
        // Until specialization, whitespace within a literal in either variant is significant.
        return SqlLexer::hasBackslashQuotes($sql) ? trim($sql) : SqlHelper::normalizeSql($sql);
    }
}
