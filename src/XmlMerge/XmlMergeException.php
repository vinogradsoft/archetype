<?php
declare(strict_types=1);

namespace Archetype\XmlMerge;

final class XmlMergeException extends \RuntimeException
{
    /** @var list<XmlMergeConflict> */
    public readonly array $conflicts;

    /**
     * @param list<XmlMergeConflict> $conflicts
     */
    public function __construct(array $conflicts)
    {
        $this->conflicts = $conflicts;
        parent::__construct($this->buildMessage($conflicts));
    }

    /**
     * @param list<XmlMergeConflict> $conflicts
     */
    private function buildMessage(array $conflicts): string
    {
        if ($conflicts === []) {
            return 'XML merge failed with unknown conflict';
        }

        $first = $conflicts[0];
        $firstSummary = sprintf(
            '%s (%s): current=%s [%s], incoming=%s [%s]; %s',
            $first->mergeKey(),
            $first->type,
            $first->currentType,
            $first->currentFile,
            $first->incomingType,
            $first->incomingFile,
            $first->message
        );
        $extra = count($conflicts) - 1;
        if ($extra <= 0) {
            return 'XML merge conflict: ' . $firstSummary;
        }
        return 'XML merge conflict: ' . $firstSummary . " (+{$extra} more)";
    }
}
