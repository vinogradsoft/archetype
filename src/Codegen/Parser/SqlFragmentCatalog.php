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
    private array $active = [];
    /** @var array<array-key, list<\DOMText|DOMElement|string>> Direct children only. A string links to another definition. */
    private array $parts = [];
    /** @var array<array-key, int|float> An unused definition may have a logical size beyond PHP_INT_MAX. */
    private array $bytes = [];
    private readonly int $limit;
    private int $remaining;

    /** @param list<DOMElement> $children */
    public function __construct(array $children = [])
    {
        $this->remaining = $this->limit = MapperXmlDocument::maxBytes();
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

    public function lineOf(string $id): int
    {
        return $this->fragments[$id]->getLineNo();
    }

    /** @return \Generator<string, DOMElement> Only instructions still needing structural validation. */
    public function unused(): \Generator
    {
        foreach ($this->fragments as $id => $definition) {
            if (isset($this->parts[$id])) {
                continue;
            }
            // A library of unused text snippets has no instructions or edges to check.
            $only = $definition->firstChild;
            if ($only === null || ($only instanceof \DOMText && $only->nextSibling === null)) {
                continue;
            }
            foreach ($this->fragment((string)$id, checkOnly: true) as $origin => $child) {
                if ($child instanceof DOMElement) {
                    // Each unused instruction is checked in isolation. Its SQL is never
                    // attached to a statement, even if another unused branch includes it.
                    $remaining = $this->remaining;
                    $this->remaining = $this->limit;
                    try {
                        yield $origin => $child;
                    } finally {
                        $this->remaining = $remaining;
                    }
                }
            }
        }
    }

    /**
     * Branches start a new SQL buffer. Keep the declaring fragment for diagnostics.
     * @param string[] $ignoreTags
     * @return \Generator<?string, \DOMText|DOMElement>
     */
    public function expand(DOMElement $node, ?string $origin, array $ignoreTags = []): \Generator
    {
        foreach ($this->children($node, $ignoreTags) as $child) {
            if (is_string($child)) {
                yield from $this->fragment($child);
            } else {
                yield $origin => $child;
            }
        }
    }

    /** @return \Generator<string, \DOMText|DOMElement> */
    private function fragment(string $id, bool $checkOnly = false): \Generator
    {
        if (!isset($this->parts[$id])) {
            yield from $this->definition($id, $checkOnly);
        } elseif (!$checkOnly) {
            $this->consume($id, $this->bytes[$id]);
            yield from $this->replay($id);
        }
        // The parent may include this definition directly or inside an instruction.
        if ($this->active !== []) {
            $this->bytes[array_key_last($this->active)] += $this->bytes[$id];
        }
    }

    /** @return \Generator<string, \DOMText|DOMElement> */
    private function definition(string $id, bool $checkOnly): \Generator
    {
        // Finish nested instructions before publishing a definition. An include inside
        // a branch can still lead back to any fragment suspended on this path.
        $this->active[$id] = true;
        $this->bytes[$id] = 0;
        $parts = [];
        try {
            foreach ($this->children($this->fragments[$id]) as $child) {
                if (is_string($child)) {
                    yield from $this->fragment($child, $checkOnly);
                    $nested = $this->parts[$child];
                    if ($nested === []) {
                        continue;
                    }
                    // Collapse aliases without copying the output of a nested include.
                    if (count($nested) === 1 && is_string($nested[0])) {
                        $child = $nested[0];
                    }
                } else {
                    $bytes = self::payloadBytes($child);
                    if ($bytes === 0) {
                        continue;
                    }
                    $this->bytes[$id] += $bytes;
                    if (!$checkOnly) {
                        $this->consume($id, $bytes);
                    }
                    yield $id => $child;
                }
                $parts[] = $child;
            }
            $this->parts[$id] = $parts;
        } catch (MappingException $error) {
            throw $error->inFragment($id, $this->lineOf($id));
        } finally {
            unset($this->active[$id]);
        }
    }

    /** Decoded text and instruction data. References contribute their targets separately. */
    private static function payloadBytes(\DOMNode $node): int
    {
        if ($node instanceof \DOMText) {
            return strlen($node->data);
        }
        if (!$node instanceof DOMElement || $node->tagName === 'include') {
            return 0;
        }
        $bytes = strlen($node->tagName);
        foreach ($node->attributes as $attribute) {
            $bytes += strlen($attribute->name) + strlen($attribute->value);
        }
        foreach ($node->childNodes as $child) {
            $bytes += self::payloadBytes($child);
        }
        return $bytes;
    }

    private function consume(string $id, int|float $bytes): void
    {
        if (!is_int($bytes) || $bytes > $this->remaining) {
            throw (new MappingException("Expanded SQL includes exceed {$this->limit} bytes"))
                ->inFragment($id, $this->lineOf($id));
        }
        $this->remaining -= $bytes;
    }

    /** @return \Generator<string, \DOMText|DOMElement> */
    private function replay(string $id): \Generator
    {
        foreach ($this->parts[$id] as $child) {
            if (is_string($child)) {
                yield from $this->replay($child);
            } else {
                yield $id => $child;
            }
        }
    }

    /**
     * @param string[] $ignoreTags
     * @return \Generator<int, \DOMText|DOMElement|string>
     */
    private function children(DOMElement $node, array $ignoreTags = []): \Generator
    {
        foreach ($node->childNodes as $child) {
            if ($child instanceof \DOMText) {
                yield $child;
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
                yield $child;
                continue;
            }
            $this->assertLeaf($child, ['refid']);
            $refid = $this->requireAttribute($child, 'refid');
            if (!isset($this->fragments[$refid])) {
                throw new MappingException("Unknown <sql> fragment id: {$refid}", xmlLine: $child->getLineNo());
            }
            if (isset($this->active[$refid])) {
                $path = implode(' -> ', [...array_keys($this->active), $refid]);
                throw new MappingException("Circular <include> reference: {$path}", xmlLine: $child->getLineNo());
            }
            yield $refid;
        }
    }
}
