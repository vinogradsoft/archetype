<?php
declare(strict_types=1);

namespace Archetype\Codegen\Parser;

use Archetype\Codegen\MappingException;
use DOMElement;

/** @internal One include graph per input, shared by all statement dialects. */
final class SqlFragmentCatalog
{
    use MapperParserHelpers;

    /** @var array<array-key, DOMElement> Numeric fragment IDs become integer keys in PHP arrays. */
    private array $fragments = [];
    /** @var array<array-key, true> */
    private array $expanded = [];

    /** @param list<DOMElement> $children */
    public function __construct(array $children = [])
    {
        foreach ($children as $node) {
            if ($node->tagName !== 'sql') {
                continue;
            }
            $id = $node->getAttribute('id');
            try {
                $this->assertAllowedAttributes($node, ['id']);
                $id = $this->requireAttribute($node, 'id');
                if (isset($this->fragments[$id])) {
                    throw new MappingException("Duplicate <sql> id: {$id}");
                }
            } catch (MappingException $error) {
                $occurrence = isset($this->fragments[$id]) ? 2 : 1;
                throw $error->inDefinition('sql', $id, $node->getLineNo(), occurrence: $occurrence);
            }
            $this->fragments[$id] = $node;
        }
    }

    /** @return \Generator<string, DOMElement> */
    public function unused(): \Generator
    {
        foreach ($this->fragments as $id => $fragment) {
            if (!isset($this->expanded[$id])) {
                yield (string)$id => $fragment;
            }
        }
    }

    public function lineOf(string $id): int
    {
        return $this->fragments[$id]->getLineNo();
    }

    /**
     * Expand just this level. Branches get their own buffer and inherit the include stack.
     * @param list<string> $stack
     * @param string[] $ignoreTags
     * @return \Generator<int, array{\DOMText|DOMElement, list<string>}>
     */
    public function expand(DOMElement $node, array $stack, array $ignoreTags = []): \Generator
    {
        foreach ($node->childNodes as $child) {
            if ($child instanceof \DOMText) {
                yield [$child, $stack];
                continue;
            }
            if ($child instanceof \DOMComment) {
                continue;
            }
            if (!$child instanceof DOMElement) {
                throw new MappingException("Unexpected content in <{$node->tagName}>", xmlLine: $child->getLineNo());
            }
            if (in_array($child->nodeName, $ignoreTags, true)) {
                continue;
            }
            if ($child->nodeName !== 'include') {
                yield [$child, $stack];
                continue;
            }
            $this->assertLeaf($child, ['refid']);
            $refid = $this->requireAttribute($child, 'refid');
            if (!isset($this->fragments[$refid])) {
                throw new MappingException("Unknown <sql> fragment id: {$refid}", xmlLine: $child->getLineNo());
            }
            if (in_array($refid, $stack, true)) {
                $path = implode(' -> ', [...$stack, $refid]);
                throw new MappingException("Circular <include> reference: {$path}", xmlLine: $child->getLineNo());
            }
            $this->expanded[$refid] = true;
            try {
                yield from $this->expand($this->fragments[$refid], [...$stack, $refid]);
            } catch (MappingException $error) {
                throw $error->inFragment($refid, $this->lineOf($refid));
            }
        }
    }
}
