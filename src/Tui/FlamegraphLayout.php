<?php

declare(strict_types=1);

namespace ZendTop\Tui;

use ZendTop\Profile\CallNode;

final class FlamegraphLayout
{
    /**
     * Builds rows of horizontal flame spans rooted at $roots, scaled to $totalWidth columns.
     *
     * @param list<CallNode> $roots
     * @return array<int, list<FlameSpan>>
     */
    public static function build(array $roots, string $mode, int $totalWidth, int $maxDepth): array
    {
        $total = 0;
        foreach ($roots as $r) {
            $total += max(0, $r->metric($mode));
        }
        if ($total <= 0 || $totalWidth <= 0) {
            return [];
        }

        $rows = [];
        $cursor = 0;
        $sorted = self::sortByMetric($roots, $mode);

        foreach ($sorted as $root) {
            $m = max(0, $root->metric($mode));
            if ($m <= 0) {
                continue;
            }
            $w = (int) round(($m / $total) * $totalWidth);
            if ($w < 1 && $cursor < $totalWidth) {
                $w = 1;
            }
            if ($cursor + $w > $totalWidth) {
                $w = $totalWidth - $cursor;
            }
            if ($w <= 0) {
                continue;
            }

            self::layoutSubtree($root, 0, $cursor, $w, $total, $mode, $maxDepth, $rows);
            $cursor += $w;
        }

        return $rows;
    }

    /**
     * @param array<int, list<FlameSpan>> $rows
     */
    private static function layoutSubtree(
        CallNode $node,
        int $depth,
        int $x,
        int $width,
        int $rootTotal,
        string $mode,
        int $maxDepth,
        array &$rows,
    ): void {
        if ($depth >= $maxDepth || $width <= 0) {
            return;
        }

        $m = max(0, $node->metric($mode));
        $rows[$depth][] = new FlameSpan($node, $depth, $x, $width, $rootTotal > 0 ? $m / $rootTotal : 0.0);

        if ([] === $node->children || $m <= 0) {
            return;
        }

        $children = self::sortByMetric($node->children, $mode);
        $childTotal = 0;
        foreach ($children as $c) {
            $childTotal += max(0, $c->metric($mode));
        }
        $denom = max($m, $childTotal);
        if ($denom <= 0) {
            return;
        }

        $cursor = $x;
        $end = $x + $width;

        foreach ($children as $child) {
            $cm = max(0, $child->metric($mode));
            if ($cm <= 0 || $cursor >= $end) {
                continue;
            }
            $cw = (int) floor(($cm / $denom) * $width);
            if ($cw < 1) {
                if (($cm / $denom) >= 0.015 && $cursor < $end) {
                    $cw = 1;
                } else {
                    continue;
                }
            }
            if ($cursor + $cw > $end) {
                $cw = $end - $cursor;
            }
            if ($cw <= 0) {
                continue;
            }

            self::layoutSubtree($child, $depth + 1, $cursor, $cw, $rootTotal, $mode, $maxDepth, $rows);
            $cursor += $cw;
        }
    }

    /**
     * @param list<CallNode> $nodes
     * @return list<CallNode>
     */
    private static function sortByMetric(array $nodes, string $mode): array
    {
        usort($nodes, static fn (CallNode $a, CallNode $b): int => $b->metric($mode) <=> $a->metric($mode));

        return $nodes;
    }
}
