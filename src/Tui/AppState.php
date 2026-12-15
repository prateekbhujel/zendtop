<?php

declare(strict_types=1);

namespace ZendTop\Tui;

use ZendTop\Profile\CallNode;
use ZendTop\Profile\Profile;
use ZendTop\Profile\ProfileDiff;

final class AppState
{
    public const TAB_FLAME = 1;
    public const TAB_HOTSPOTS = 2;
    public const TAB_SQL = 3;
    public const TAB_DIFF = 4;

    public const SORT_KEYS = ['self_ns', 'incl_ns', 'self_alloc', 'incl_alloc', 'calls'];

    public int $tab;
    public string $metricMode = 'time'; // 'time' | 'memory'
    public string $sortBy = 'self_ns';

    /** @var list<CallNode> */
    public array $zoomStack = [];
    public int $flameDepth = 0;
    public int $flameIndex = 0;

    public int $hotspotCursor = 0;
    public int $hotspotScroll = 0;

    public int $sqlCursor = 0;
    public int $sqlScroll = 0;

    public int $diffCursor = 0;
    public int $diffScroll = 0;

    public bool $searching = false;
    public string $searchQuery = '';
    public ?string $flashMessage = null;

    public function __construct(
        public readonly Profile $profile,
        public readonly ?ProfileDiff $diff = null,
        public readonly string $backendName = 'ext-terminal (Io\\Terminal)',
        ?int $initialTab = null,
    ) {
        $this->tab = $initialTab ?? (null !== $diff ? self::TAB_DIFF : self::TAB_FLAME);
    }

    /** @return list<CallNode> */
    public function activeRoots(): array
    {
        if ([] !== $this->zoomStack) {
            return [$this->zoomStack[\count($this->zoomStack) - 1]];
        }

        return $this->profile->roots;
    }

    public function cycleSort(): void
    {
        $idx = array_search($this->sortBy, self::SORT_KEYS, true);
        $next = false === $idx ? 0 : ($idx + 1) % \count(self::SORT_KEYS);
        $this->sortBy = self::SORT_KEYS[$next];
        $this->hotspotCursor = 0;
        $this->hotspotScroll = 0;
    }

    public function toggleMetricMode(): void
    {
        $this->metricMode = 'time' === $this->metricMode ? 'memory' : 'time';
    }
}
