<?php
declare(strict_types=1);

namespace Archetype\Codegen\Parser;

/** @internal Keep the XML line for single inputs and the descendant index for merged inputs. */
final class MapMemberLocations
{
    /** @var array<string, int> Member index by selected property. */
    public private(set) array $indexes = [];
    /** @var array<int, int> Source line by member index. */
    public private(set) array $lines = [];

    public function record(string $property, int $index, \DOMElement $member): void
    {
        $this->indexes[$property] = $index;
        $this->lines[$index] = $member->getLineNo();
    }
}
