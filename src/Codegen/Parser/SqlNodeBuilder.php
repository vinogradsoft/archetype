<?php
declare(strict_types=1);

namespace Archetype\Codegen\Parser;

use Archetype\Codegen\Ir\Sql\SqlBindNode;
use Archetype\Codegen\Ir\Sql\SqlChooseNode;
use Archetype\Codegen\Ir\Sql\SqlExpression;
use Archetype\Codegen\Ir\Sql\SqlForeachNode;
use Archetype\Codegen\Ir\Sql\SqlIfNode;
use Archetype\Codegen\Ir\Sql\SqlNode;
use Archetype\Codegen\Ir\Sql\SqlSetNode;
use Archetype\Codegen\Ir\Sql\SqlTrimNode;
use Archetype\Codegen\Ir\Sql\SqlWhenNode;
use Archetype\Codegen\Ir\Sql\SqlWhereNode;
use Archetype\Codegen\MappingException;
use Archetype\Sql\SqlDialect;
use Archetype\Util\Identifier;
use DOMElement;

final class SqlNodeBuilder
{
    use MapperParserHelpers;

    private int $nextScope = 0;

    public function __construct(
        private readonly SqlFragmentCatalog $fragments = new SqlFragmentCatalog(),
        public readonly ?SqlDialect $dialect = null,
    ) {}

    /**
     * @param string[] $ignoreTags
     * @param list<string> $stack
     * @param non-empty-list<'standard'|'mysql'|'sqlite'>|null $modes Lexers allowed by a static statement directive.
     * @return list<SqlNode>
     */
    public function buildSqlNodes(
        DOMElement $node,
        array $stack = [],
        array $ignoreTags = [],
        bool $allowDynamic = true,
        ?array $modes = null,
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
            return [SqlTextProcessor::parse($text, bounded: !$outer, dialect: $this->dialect, modes: $modes)];
        }

        $nodes = [];
        $text = '';
        $sources = [];
        $origin = null;
        foreach ($this->fragments->expand($node, $stack, $ignoreTags) as [$child, $path]) {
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
                $nodes[] = SqlTextProcessor::parse($text, $sources, beforeDynamicTag: true, dialect: $this->dialect, modes: $modes);
            }
            $text = '';
            $sources = [];
            $origin = null;
            if (!$allowDynamic) {
                $error = new MappingException("Nested tag is not allowed inside <{$node->nodeName}>", xmlLine: $child->getLineNo());
                throw $fragment === null ? $error : $error->inFragment($fragment, $this->fragments->lineOf($fragment));
            }
            $nodes[] = $this->instruction($child, $node, $path);
        }
        if ($text !== '' && !($trimEdges && trim($text) === '')) {
            $nodes[] = SqlTextProcessor::parse($text, $sources, bounded: !$outer || $nodes !== [], dialect: $this->dialect, modes: $modes);
        }
        return $nodes;
    }

    /** An include may start or end mid-token. Only lex its text in the surrounding SQL. */
    public function validateUnusedFragments(): void
    {
        foreach ($this->fragments->unused() as $id => $fragment) {
            try {
                foreach ($this->fragments->expand($fragment, [$id]) as [$child, $path]) {
                    if ($child instanceof DOMElement) {
                        $this->instruction($child, $fragment, $path);
                    }
                }
            } catch (MappingException $error) {
                throw $error->inFragment($id, $fragment->getLineNo());
            }
        }
    }

    /** @param list<string> $path */
    private function instruction(DOMElement $child, DOMElement $parent, array $path): SqlNode
    {
        try {
            return match (SqlInstruction::tryFrom($child->nodeName)) {
                SqlInstruction::If => $this->parseIfNode($child, $path),
                SqlInstruction::Choose => $this->parseChooseNode($child, $path),
                SqlInstruction::Where => $this->parseWhereNode($child, $path),
                SqlInstruction::Set => $this->parseSetNode($child, $path),
                SqlInstruction::Trim => $this->parseTrimNode($child, $path),
                SqlInstruction::Foreach => $this->parseForeachNode($child, $path),
                SqlInstruction::Bind => $this->parseBindNode($child),
                null => throw new MappingException(
                    "Nested tag is not allowed inside <{$parent->tagName}>: <{$child->tagName}>",
                    xmlLine: $child->getLineNo(),
                ),
            };
        } catch (MappingException $error) {
            $fragment = $path === [] ? null : $path[array_key_last($path)];
            throw $fragment === null ? $error : $error->inFragment($fragment, $this->fragments->lineOf($fragment));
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
            if (MapperXmlDocument::isFormatting($child)) {
                continue;
            }
            if ($child->nodeType !== XML_ELEMENT_NODE) {
                throw new MappingException('SQL text in <choose> must be inside <when> or <otherwise>');
            }
            /** @var DOMElement $child */
            if ($child->nodeName === 'when') {
                if ($otherwise !== null) {
                    throw new MappingException('Unexpected <when> after <otherwise> in <choose>');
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
                    throw new MappingException('Only one <otherwise> is allowed in <choose>');
                }
                $this->assertAllowedAttributes($child, []);
                $otherwise = $this->buildSqlNodes($child, $stack);
                continue;
            }
            throw new MappingException("Unsupported tag in <choose>: <{$child->nodeName}>");
        }

        if ($whens === []) {
            throw new MappingException('<choose> requires at least one <when>');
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
        if (!Identifier::isValid($collection)) {
            throw new MappingException("Invalid foreach collection: {$collection}");
        }

        $index = $this->readOptionalAttribute($node, 'index');
        $key = $this->readOptionalAttribute($node, 'key');
        if ($index !== null && $key !== null) {
            throw new MappingException('foreach attributes index and key cannot be used together');
        }
        $index = $key ?? $index;
        if ($index !== null && !Identifier::isValid($index)) {
            throw new MappingException("Invalid foreach index name: {$index}");
        }

        $item = $this->readOptionalAttribute($node, 'item');
        $value = $this->readOptionalAttribute($node, 'value');
        if ($item !== null && $value !== null) {
            throw new MappingException('foreach attributes item and value cannot be used together');
        }
        $item = $value ?? $item ?? 'item';
        if ($item === '' || !Identifier::isValid($item)) {
            throw new MappingException("Invalid foreach item name: {$item}");
        }
        if ($item === $index) {
            throw new MappingException('foreach item and index must have distinct names');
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
                    throw new MappingException(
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
        $this->assertLeaf($node, ['name', 'value']);
        $name = $this->requireAttribute($node, 'name');
        if (!Identifier::isValid($name)) {
            throw new MappingException("Invalid bind name: {$name}");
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
            throw new MappingException(
                "Placeholder syntax is not supported in {$nodeContext} attribute '{$attribute}'; use literal SQL token"
            );
        }
        SqlTextProcessor::assertNoDriverParameters($value, $this->dialect, context: "{$nodeContext} attribute '{$attribute}'");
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
}
