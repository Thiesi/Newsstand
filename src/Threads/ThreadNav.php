<?php

declare(strict_types=1);

namespace Newsstand\Threads;

use Newsstand\Nntp\OverviewEntry;

/**
 * First, previous, next and last article of the thread an article belongs to, in reading order: the
 * order of the thread list on the group page (depth first, replies by arrival).
 *
 * Built from the overview entries around the article. A thread that reaches past them is shown in part;
 * "complete" is false when its start is missing (the root is only known from References).
 */
final class ThreadNav
{
    /**
     * @param list<OverviewEntry> $entries
     * @return array{position: int, count: int, first: int, prev: ?int, next: ?int, last: int, complete: bool, order: list<int>, root: ThreadNode}|null
     *         null when the article is not among the entries; order is every article number in reading order
     */
    public static function find(array $entries, int $number): ?array
    {
        foreach (Threader::build($entries) as $root) {
            $order = [];
            self::walk($root, $order);
            $i = array_search($number, $order, true);
            if ($i === false) {
                continue;
            }
            return [
                'position' => $i + 1,
                'count' => count($order),
                'first' => $order[0],
                'prev' => $order[$i - 1] ?? null,
                'next' => $order[$i + 1] ?? null,
                'last' => $order[count($order) - 1],
                'complete' => $root->entry !== null && $root->entry->references === [],
                'order' => $order,
                'root' => $root,
            ];
        }
        return null;
    }

    /** @param list<int> $order */
    private static function walk(ThreadNode $node, array &$order): void
    {
        if ($node->entry !== null) {
            $order[] = $node->entry->number;
        }
        foreach ($node->children as $child) {
            self::walk($child, $order);
        }
    }
}
