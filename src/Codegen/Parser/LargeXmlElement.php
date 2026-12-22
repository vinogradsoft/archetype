<?php
declare(strict_types=1);

namespace Archetype\Codegen\Parser;

use Archetype\Codegen\MappingException;

/** @internal libxml stores only 16 bits for an element line, even with LIBXML_BIGLINES. */
final class LargeXmlElement extends \DOMElement
{
    private ?int $sourceLine = null;

    /** @var array<int, self> Keep the adjusted PHP wrappers alive while the root is in use. */
    private array $indexed = [];

    public static function needsIndex(\DOMDocument $document): bool
    {
        $last = $document->documentElement;
        while ($last?->lastElementChild !== null) {
            $last = $last->lastElementChild;
        }
        return $last?->getLineNo() === 65_535;
    }

    public function getLineNo(): int
    {
        return $this->sourceLine ?? parent::getLineNo();
    }

    /** Index a validated, DTD-free document. The compiler always reads the original tree. */
    public function indexLines(string $xml): void
    {
        // BIGLINES keeps the full line at the end of text nodes. Give every opening
        // tag an adjacent text node, even in compact XML. Keep character references
        // from adding decoded newlines to that text.
        try {
            $copy = XmlLoader::parse(self::markText($xml), preserveCdata: true, bigLines: true);
        } catch (MappingException) {
            // A failure in the optional line index must never reject a valid document.
            return;
        }

        if (parent::getLineNo() === 65_535) {
            $this->readLine($copy->documentElement);
        }
        foreach ($this->getElementsByTagName('*') as $index => $element) {
            if ($element instanceof self && $element->getLineNo() === 65_535) {
                $this->indexed[$index] = $element;
            }
        }
        foreach ($copy->documentElement->getElementsByTagName('*') as $index => $marker) {
            if (isset($this->indexed[$index])) {
                $this->indexed[$index]->readLine($marker);
            }
        }
    }

    private function readLine(\DOMElement $marker): void
    {
        $text = $marker->firstChild ?? $marker->nextSibling;
        if ($marker->tagName === $this->tagName && $text instanceof \DOMText) {
            $this->sourceLine = $text->getLineNo() - substr_count($text->data, "\n");
        }
    }

    private static function markText(string $xml): string
    {
        // Match the byte order of the BOM or the opening "<" in wide encodings.
        $unit = match (true) {
            str_starts_with($xml, "\x00\x00\xFE\xFF"), str_starts_with($xml, "\0\0\0<") => 'N*',
            str_starts_with($xml, "\xFF\xFE\0\0"), str_starts_with($xml, "<\0\0\0") => 'V*',
            str_starts_with($xml, "\xFE\xFF"), str_starts_with($xml, "\0<") => 'n*',
            str_starts_with($xml, "\xFF\xFE"), str_starts_with($xml, "<\0") => 'v*',
            default => 'C*',
        };
        $bytes = static fn(string $text): string => pack($unit, ...array_map(ord(...), str_split($text)));
        return str_replace([$bytes('&#'), $bytes('>')], [$bytes('__'), $bytes('> ')], $xml);
    }
}
