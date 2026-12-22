<?php
declare(strict_types=1);

namespace Archetype\Codegen\Parser;

use Archetype\Codegen\MappingException;
use Archetype\Util\LocalPath;

/** @internal XML input rules shared by the merger and the mapping parser. */
final class MapperXmlDocument
{
    /** @return positive-int */
    public static function maxBytes(): int
    {
        $limit = (int)getenv('ARCHETYPE_MAPPER_MAX_XML_BYTES');
        return $limit > 0 ? $limit : 10_485_760;
    }

    public static function readFile(string $path): string
    {
        $file = LocalPath::resolve($path);
        if ($file === false || !is_file($file)) {
            throw new MappingException("Failed to read XML file: {$path}");
        }
        $limit = self::maxBytes();
        $size = @filesize($file);
        if ($size !== false && $size > $limit) {
            throw new MappingException("Mapper XML exceeds max size ({$size} bytes > {$limit} bytes): {$path}");
        }
        $xml = LocalPath::read($file, min($limit, PHP_INT_MAX - 1) + 1);
        if ($xml === false) {
            throw new MappingException("Failed to read XML file: {$path}");
        }
        if (strlen($xml) > $limit) {
            throw new MappingException("Mapper XML exceeds max size ({$limit} bytes): {$path}");
        }
        return $xml;
    }

    public static function root(string $xml, bool $preserveCdata = false): \DOMElement
    {
        $size = strlen($xml);
        $limit = self::maxBytes();
        if ($size > $limit) {
            throw new MappingException("Mapper XML exceeds max size ({$size} bytes > {$limit} bytes)");
        }
        // Whitespace-only nodes can separate SQL fragments, including inside a literal.
        $doc = XmlLoader::parse($xml, $preserveCdata);
        if (strlen($xml) >= 65_535 && LargeXmlElement::needsIndex($doc)) {
            $doc->registerNodeClass(\DOMElement::class, LargeXmlElement::class);
        }
        $root = $doc->documentElement;
        if ($root === null || $root->nodeName !== 'mapper') {
            throw new MappingException('Root element must be <mapper>');
        }
        if ($root instanceof LargeXmlElement) {
            $root->indexLines($xml);
        }
        return $root;
    }

    /** @return list<\DOMElement> Elements in a container that cannot contain SQL text. */
    public static function elements(\DOMElement $parent): array
    {
        $elements = [];
        foreach ($parent->childNodes as $child) {
            if ($child instanceof \DOMElement) {
                $elements[] = $child;
            } elseif (!self::isFormatting($child)) {
                throw new MappingException("Unexpected content in <{$parent->tagName}>", xmlLine: $child->getLineNo());
            }
        }
        return $elements;
    }

    /** @return \Generator<int, \DOMElement> Direct children keyed by their position in the merged source map. */
    public static function members(\DOMElement $parent): \Generator
    {
        $index = 0;
        foreach (self::elements($parent) as $child) {
            yield $index++ => $child;
            if ($child->childElementCount > 0) {
                $index += $child->getElementsByTagName('*')->length;
            }
        }
    }

    /** Zero-based position among all descendants of the top-level definition, including nested elements. */
    public static function memberIndex(\DOMElement $node): ?int
    {
        $definition = $node;
        while ($definition->parentNode instanceof \DOMElement && $definition->parentNode->parentNode instanceof \DOMElement) {
            $definition = $definition->parentNode;
        }
        if ($definition === $node) {
            return null;
        }
        foreach ($definition->getElementsByTagName('*') as $index => $member) {
            if ($member === $node) {
                return $index;
            }
        }
        return null;
    }

    public static function isFormatting(\DOMNode $node): bool
    {
        return $node instanceof \DOMComment
            || ($node instanceof \DOMText && trim($node->data, " \t\r\n") === '');
    }
}
