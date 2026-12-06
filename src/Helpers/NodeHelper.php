<?php

declare(strict_types=1);

namespace JustinHoltWeb\FreeNav\Helpers;

use JustinHoltWeb\FreeNav\Elements\Node;

class NodeHelper
{
    /**
     * Build a nested tree structure from a flat array of nodes.
     *
     * Nesting comes from the structure's `level`, which is the only source of truth for
     * node hierarchy, so the nodes must be in structure order (`lft` ascending) — which
     * is how NodeQuery returns them by default.
     *
     * Nodes whose parent is missing from $nodes (filtered out by status or a visibility
     * rule) are dropped along with their descendants, rather than being promoted up.
     */
    /**
     * @param  Node[]  $nodes
     * @return list<array{node: Node, children: array<mixed>}>
     */
    public static function buildTree(array $nodes): array
    {
        $byId = [];
        $rootIds = [];
        $childIds = [];
        $stack = []; // [key, node]

        foreach ($nodes as $node) {
            $level = (int) ($node->level ?? 1);

            while ($stack !== [] && ! self::isInside($node, $stack[count($stack) - 1][1])) {
                array_pop($stack);
            }

            $parentLevel = $stack !== [] ? (int) ($stack[count($stack) - 1][1]->level ?? 1) : 0;

            // The node's parent isn't in $nodes (filtered out by status or a visibility rule),
            // so it's dropped, and its descendants with it, rather than promoted.
            if ($level !== $parentLevel + 1) {
                continue;
            }

            // Keyed by object, not ID: generated children have no ID.
            $key = spl_object_id($node);
            $byId[$key] = $node;

            if ($stack !== []) {
                $childIds[$stack[count($stack) - 1][0]][] = $key;
            } else {
                $rootIds[] = $key;
            }

            $stack[] = [$key, $node];
        }

        return self::_assemble($rootIds, $byId, $childIds);
    }

    /**
     * Whether `$node` sits inside `$ancestor`'s subtree. Stored nodes answer by their structure
     * position: going by level alone, the children of a filtered-out node would look like the
     * children of the sibling before it. Generated nodes have no position, and follow their
     * parent directly, so level is enough for them.
     */
    private static function isInside(object $node, object $ancestor): bool
    {
        if (isset($node->lft, $node->rgt, $ancestor->lft, $ancestor->rgt)) {
            return $node->lft > $ancestor->lft && $node->rgt < $ancestor->rgt;
        }

        return (int) ($ancestor->level ?? 1) < (int) ($node->level ?? 1);
    }

    private static function _assemble(array $ids, array $byId, array $childIds): array
    {
        $items = [];

        foreach ($ids as $id) {
            $items[] = [
                'node' => $byId[$id],
                'children' => self::_assemble($childIds[$id] ?? [], $byId, $childIds),
            ];
        }

        return $items;
    }

    /**
     * Build a nodeId => parentId map from a flat array of nodes in structure order.
     */
    public static function buildParentMap(array $nodes): array
    {
        $map = [];
        $stack = []; // [id, level]

        foreach ($nodes as $node) {
            $level = $node->level ?? 1;

            while (! empty($stack) && $stack[count($stack) - 1][1] >= $level) {
                array_pop($stack);
            }

            if (! empty($stack)) {
                $map[$node->id] = $stack[count($stack) - 1][0];
            }

            $stack[] = [$node->id, $level];
        }

        return $map;
    }

    /**
     * Flatten a tree back to a linear array.
     */
    public static function flattenTree(array $tree): array
    {
        $flat = [];

        foreach ($tree as $item) {
            $flat[] = $item['node'];
            if (! empty($item['children'])) {
                $flat = array_merge($flat, self::flattenTree($item['children']));
            }
        }

        return $flat;
    }

    /**
     * Filter nodes by visibility rules.
     */
    public static function filterVisible(array $nodes): array
    {
        return array_values(array_filter($nodes, fn (Node $node) => $node->isVisible()));
    }
}
