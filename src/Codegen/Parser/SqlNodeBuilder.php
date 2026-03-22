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

final class SqlNodeBuilder
{
    use MapperParserHelpers;

    /**
     * @param array<string, DOMElement> $sqlFragments
     * @param \Closure(string): SqlTextNode $textNodeFactory
     */
    public function __construct(
        private readonly array $sqlFragments,
        private readonly \Closure $textNodeFactory,
    ) {}

    /**
     * @return array<\Archetype\Codegen\Ir\Sql\SqlNode>
     */
    public function buildSqlNodesFromString(string $sql): array
    {
        $xml = '<root>' . $sql . '</root>';
        $doc = new \DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $ok = $doc->loadXML($xml);
        libxml_use_internal_errors($prev);
        if (!$ok) {
            throw new MapperParseException('Failed to parse SQL with dynamic tags');
        }
        /** @var DOMElement $root */
        $root = $doc->documentElement;
        $hasDynamic = false;
        return $this->buildSqlNodes($root, [], [], true, $hasDynamic);
    }

    /**
     * @param string[] $ignoreTags
     * @return array<\Archetype\Codegen\Ir\Sql\SqlNode>
     */
    public function buildSqlNodes(DOMElement $node, array $stack, array $ignoreTags, bool $allowDynamic, bool &$hasDynamic): array
    {
        $nodes = [];
        foreach ($node->childNodes as $child) {
            $type = $child->nodeType;
            if ($type === XML_ELEMENT_NODE) {
                /** @var DOMElement $child */
                if (in_array($child->nodeName, $ignoreTags, true)) {
                    continue;
                }
                if ($child->nodeName === 'include') {
                    $nodes = array_merge($nodes, $this->buildIncludeNodes($child, $stack, $allowDynamic, $hasDynamic));
                    continue;
                }
                if ($allowDynamic) {
                    if ($child->nodeName === 'if') {
                        $hasDynamic = true;
                        $nodes[] = $this->parseIfNode($child, $stack, $allowDynamic, $hasDynamic);
                        continue;
                    }
                    if ($child->nodeName === 'choose') {
                        $hasDynamic = true;
                        $nodes[] = $this->parseChooseNode($child, $stack, $allowDynamic, $hasDynamic);
                        continue;
                    }
                    if ($child->nodeName === 'where') {
                        $hasDynamic = true;
                        $nodes[] = $this->parseWhereNode($child, $stack, $allowDynamic, $hasDynamic);
                        continue;
                    }
                    if ($child->nodeName === 'set') {
                        $hasDynamic = true;
                        $nodes[] = $this->parseSetNode($child, $stack, $allowDynamic, $hasDynamic);
                        continue;
                    }
                    if ($child->nodeName === 'trim') {
                        $hasDynamic = true;
                        $nodes[] = $this->parseTrimNode($child, $stack, $allowDynamic, $hasDynamic);
                        continue;
                    }
                    if ($child->nodeName === 'foreach') {
                        $hasDynamic = true;
                        $nodes[] = $this->parseForeachNode($child, $stack, $allowDynamic, $hasDynamic);
                        continue;
                    }
                    if ($child->nodeName === 'bind') {
                        $hasDynamic = true;
                        $nodes[] = $this->parseBindNode($child);
                        continue;
                    }
                }
                throw new MapperParseException("Nested tag is not allowed inside <{$node->nodeName}>");
            }
            if ($type === XML_TEXT_NODE || $type === XML_CDATA_SECTION_NODE) {
                $text = $child->nodeValue ?? '';
                if ($text === '') {
                    continue;
                }
                $nodes[] = $this->makeTextNode($text);
            }
        }
        return $nodes;
    }

    /**
     * @return array<\Archetype\Codegen\Ir\Sql\SqlNode>
     */
    private function buildIncludeNodes(DOMElement $node, array $stack, bool $allowDynamic, bool &$hasDynamic): array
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

        return $this->buildSqlNodes($this->sqlFragments[$refid], [...$stack, $refid], [], $allowDynamic, $hasDynamic);
    }

    private function parseIfNode(DOMElement $node, array $stack, bool $allowDynamic, bool &$hasDynamic): SqlIfNode
    {
        $this->assertAllowedAttributes($node, ['test']);
        $test = $this->requireAttribute($node, 'test');
        $expr = $this->parseTestExpr($test);
        $children = $this->buildSqlNodes($node, $stack, [], $allowDynamic, $hasDynamic);
        return new SqlIfNode($expr, $children);
    }

    private function parseChooseNode(DOMElement $node, array $stack, bool $allowDynamic, bool &$hasDynamic): SqlChooseNode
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
                $children = $this->buildSqlNodes($child, $stack, [], $allowDynamic, $hasDynamic);
                $whens[] = new SqlWhenNode($expr, $children);
                continue;
            }
            if ($child->nodeName === 'otherwise') {
                if ($otherwise !== null) {
                    throw new MapperParseException('Only one <otherwise> is allowed in <choose>');
                }
                $this->assertAllowedAttributes($child, []);
                $otherwise = $this->buildSqlNodes($child, $stack, [], $allowDynamic, $hasDynamic);
                continue;
            }
            throw new MapperParseException("Unsupported tag in <choose>: <{$child->nodeName}>");
        }

        if ($whens === []) {
            throw new MapperParseException('<choose> requires at least one <when>');
        }

        return new SqlChooseNode($whens, $otherwise);
    }

    private function parseWhereNode(DOMElement $node, array $stack, bool $allowDynamic, bool &$hasDynamic): SqlWhereNode
    {
        $this->assertAllowedAttributes($node, []);
        $children = $this->buildSqlNodes($node, $stack, [], $allowDynamic, $hasDynamic);
        return new SqlWhereNode($children);
    }

    private function parseSetNode(DOMElement $node, array $stack, bool $allowDynamic, bool &$hasDynamic): SqlSetNode
    {
        $this->assertAllowedAttributes($node, []);
        $children = $this->buildSqlNodes($node, $stack, [], $allowDynamic, $hasDynamic);
        return new SqlSetNode($children);
    }

    private function parseTrimNode(DOMElement $node, array $stack, bool $allowDynamic, bool &$hasDynamic): SqlTrimNode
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
        $children = $this->buildSqlNodes($node, $stack, [], $allowDynamic, $hasDynamic);
        return new SqlTrimNode($children, $prefix, $suffix, $prefixOverrides, $suffixOverrides);
    }

    private function parseForeachNode(DOMElement $node, array $stack, bool $allowDynamic, bool &$hasDynamic): SqlForeachNode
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
                $emptySql = $this->makeTextNode($empty);
                if ($this->isForeachEmptyBindOnly() && $emptySql->getTextParams() !== []) {
                    throw new MapperParseException(
                        "Placeholder '\${...}' is not allowed in <foreach empty=\"...\"> when ARCHETYPE_MAPPER_FOREACH_EMPTY_BIND_ONLY=1; use '#{...}'"
                    );
                }
            }
        }

        $children = $this->buildSqlNodes($node, $stack, [], $allowDynamic, $hasDynamic);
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

    private function makeTextNode(string $text): SqlTextNode
    {
        return ($this->textNodeFactory)($text);
    }

    /**
     * @param array<\Archetype\Codegen\Ir\Sql\SqlNode> $nodes
     * @return array{0:string[],1:string[],2:string[],3:string[],4:string[],5:string[]}
     */
    public function collectSqlNodeParams(array $nodes): array
    {
        $params = [];
        $textParams = [];
        $tests = [];
        $collections = [];
        $bindNames = [];
        $bindParams = [];
        $this->collectSqlNodeParamsRecursive(
            $nodes,
            $params,
            $textParams,
            $tests,
            $collections,
            $bindNames,
            $bindParams,
            []
        );
        $params = array_values(array_unique($params));
        $textParams = array_values(array_unique($textParams));
        $tests = array_values(array_unique($tests));
        $collections = array_values(array_unique($collections));
        $bindNames = array_values(array_unique($bindNames));
        $bindParams = array_values(array_unique($bindParams));
        if ($bindNames !== []) {
            $params = array_values(array_diff($params, $bindNames));
            $bindParams = array_values(array_diff($bindParams, $bindNames));
            $textParams = array_values(array_diff($textParams, $bindNames));
        }
        return [$params, $textParams, $tests, $collections, $bindNames, $bindParams];
    }

    /**
     * @param array<\Archetype\Codegen\Ir\Sql\SqlNode> $nodes
     * @param string[] $params
     * @param string[] $textParams
     * @param string[] $tests
     * @param string[] $collections
     * @param string[] $bindNames
     * @param string[] $bindParams
     * @param array<string,string> $locals
     */
    private function collectSqlNodeParamsRecursive(
        array $nodes,
        array &$params,
        array &$textParams,
        array &$tests,
        array &$collections,
        array &$bindNames,
        array &$bindParams,
        array $locals
    ): void {
        foreach ($nodes as $node) {
            if ($node instanceof SqlTextNode) {
                foreach ($node->getParams() as $param) {
                    if ($this->isLocalParam($param, $locals)) {
                        continue;
                    }
                    $params[] = $param;
                }
                foreach ($node->getTextParams() as $param) {
                    if ($this->isLocalParam($param, $locals)) {
                        continue;
                    }
                    $textParams[] = $param;
                }
                continue;
            }
            if ($node instanceof SqlBindNode) {
                $bindNames[] = $node->getName();
                foreach ($node->getExpr()->getParams() as $param) {
                    if ($this->isLocalParam($param, $locals)) {
                        continue;
                    }
                    $bindParams[] = $param;
                }
                continue;
            }
            if ($node instanceof SqlIfNode) {
                foreach ($node->getTest()->getParams() as $param) {
                    if ($this->isLocalParam($param, $locals)) {
                        continue;
                    }
                    $tests[] = $param;
                }
                $this->collectSqlNodeParamsRecursive($node->getChildren(), $params, $textParams, $tests, $collections, $bindNames, $bindParams, $locals);
                continue;
            }
            if ($node instanceof SqlChooseNode) {
                foreach ($node->getWhens() as $when) {
                    foreach ($when->getTest()->getParams() as $param) {
                        if ($this->isLocalParam($param, $locals)) {
                            continue;
                        }
                        $tests[] = $param;
                    }
                    $this->collectSqlNodeParamsRecursive($when->getChildren(), $params, $textParams, $tests, $collections, $bindNames, $bindParams, $locals);
                }
                $otherwise = $node->getOtherwise();
                if ($otherwise !== null) {
                    $this->collectSqlNodeParamsRecursive($otherwise, $params, $textParams, $tests, $collections, $bindNames, $bindParams, $locals);
                }
                continue;
            }
            if ($node instanceof SqlWhereNode) {
                $this->collectSqlNodeParamsRecursive($node->getChildren(), $params, $textParams, $tests, $collections, $bindNames, $bindParams, $locals);
                continue;
            }
            if ($node instanceof SqlSetNode) {
                $this->collectSqlNodeParamsRecursive($node->getChildren(), $params, $textParams, $tests, $collections, $bindNames, $bindParams, $locals);
                continue;
            }
            if ($node instanceof SqlTrimNode) {
                $this->collectSqlNodeParamsRecursive($node->getChildren(), $params, $textParams, $tests, $collections, $bindNames, $bindParams, $locals);
                continue;
            }
            if ($node instanceof SqlForeachNode) {
                $collections[] = $node->getCollection();
                $emptySql = $node->getEmptySql();
                if ($emptySql !== null) {
                    foreach ($emptySql->getParams() as $param) {
                        if ($this->isLocalParam($param, $locals)) {
                            continue;
                        }
                        $params[] = $param;
                    }
                    foreach ($emptySql->getTextParams() as $param) {
                        if ($this->isLocalParam($param, $locals)) {
                            continue;
                        }
                        $textParams[] = $param;
                    }
                }
                $nextLocals = $locals;
                $nextLocals[$node->getItem()] = 'item';
                if ($node->getIndex() !== null) {
                    $nextLocals[$node->getIndex()] = 'index';
                }
                $this->collectSqlNodeParamsRecursive($node->getChildren(), $params, $textParams, $tests, $collections, $bindNames, $bindParams, $nextLocals);
                continue;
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
        return SqlTextProcessor::normalizeWhitespace(implode('', $parts));
    }

    /**
     * @param array<\Archetype\Codegen\Ir\Sql\SqlNode> $nodes
     */
    public function concatSqlNodes(array $nodes): string
    {
        $parts = [];
        foreach ($nodes as $node) {
            if ($node instanceof SqlTextNode) {
                $parts[] = $node->getSql();
            }
        }
        return implode('', $parts);
    }
}
