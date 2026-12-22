<?php
declare(strict_types=1);

namespace Archetype\Tool;

/**
 * @internal Check that every file belongs to one linear chain of validated plans.
 */
final class SchemaPlanChain
{
    /**
     * @return array{mode:string,verified:bool,filesTotal:int,baseline:string,head:string,length:int}
     */
    public static function verify(string $source): array
    {
        $files = SchemaFiles::plans($source);
        $nodes = [];

        foreach ($files as $file) {
            $plan = SchemaPlan::load($file);
            $id = $plan->id;
            if (isset($nodes[$id])) {
                throw new ToolException(sprintf(
                    'Duplicate migration id in chain: %s (%s, %s)',
                    $id,
                    $nodes[$id]['file'],
                    $file
                ));
            }

            $nodes[$id] = [
                'prev' => $plan->prev,
                'file' => $file,
            ];
            unset($plan);
        }

        $baselineIds = [];
        foreach ($nodes as $id => $node) {
            if ($node['prev'] === null) {
                $baselineIds[] = $id;
            }
        }
        if (count($baselineIds) !== 1) {
            throw new ToolException(sprintf(
                'Plan chain must contain exactly one baseline (prev=null), got %d',
                count($baselineIds)
            ));
        }
        $baseline = $baselineIds[0];

        $children = [];
        foreach ($nodes as $id => $node) {
            $prev = $node['prev'];
            if ($prev === null) {
                continue;
            }
            if (!isset($nodes[$prev])) {
                throw new ToolException(sprintf(
                    'Plan chain has missing prev reference: %s -> %s',
                    $id,
                    $prev
                ));
            }
            $children[$prev] ??= [];
            $children[$prev][] = $id;
        }

        foreach ($children as $parent => $ids) {
            if (count($ids) > 1) {
                sort($ids, SORT_STRING);
                throw new ToolException(sprintf(
                    'Plan chain branching detected at %s: %s',
                    $parent,
                    implode(', ', $ids)
                ));
            }
        }

        // One baseline and at most one child make the last reachable node the sole head.
        $visited = [];
        $current = $baseline;
        while (true) {
            if (isset($visited[$current])) {
                throw new ToolException('Plan chain cycle detected at ' . $current);
            }
            $visited[$current] = true;
            if (!isset($children[$current])) {
                break;
            }
            $current = $children[$current][0];
        }
        if (count($visited) !== count($nodes)) {
            $unvisited = array_keys(array_diff_key($nodes, $visited));
            sort($unvisited, SORT_STRING);
            throw new ToolException('Plan chain has gaps/disconnected nodes: ' . implode(', ', $unvisited));
        }

        return [
            'mode' => 'verify-chain',
            'verified' => true,
            'filesTotal' => count($files),
            'baseline' => $baseline,
            'head' => $current,
            'length' => count($visited),
        ];
    }
}
