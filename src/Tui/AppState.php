<?php

declare(strict_types=1);

namespace ZendTop\Tui;

use ZendTop\Profile\CallNode;
use ZendTop\Profile\Profile;
use ZendTop\Profile\ProfileDiff;

final class AppState
{
    public const TAB_OVERVIEW = 1;
    public const TAB_FLAME = 2;
    public const TAB_SQL = 3;
    public const TAB_DIFF = 4;

    public const SORT_KEYS = ['self_ns', 'incl_ns', 'self_alloc', 'incl_alloc', 'self_net', 'calls'];

    public int $tab;
    public string $metricMode = 'time'; // 'time' | 'memory'
    public string $sortBy = 'self_ns';

    public int $overviewCursor = 0;
    public int $overviewFuncScroll = 0;

    /** @var list<CallNode> */
    public array $zoomStack = [];
    public int $flameDepth = 0;
    public int $flameIndex = 0;

    public int $sqlCursor = 0;
    public int $sqlScroll = 0;

    public int $diffCursor = 0;
    public int $diffScroll = 0;

    public bool $hideVendor = false;
    public bool $searching = false;
    public string $searchQuery = '';
    public ?string $flashMessage = null;

    public function __construct(
        public readonly Profile $profile,
        public readonly ?ProfileDiff $diff = null,
        public readonly string $backendName = 'ext-terminal',
        ?int $initialTab = null,
    ) {
        $this->tab = $initialTab ?? (null !== $diff ? self::TAB_DIFF : self::TAB_OVERVIEW);
    }

    /** @return list<CallNode> */
    public function activeRoots(): array
    {
        if ([] !== $this->zoomStack) {
            return [$this->zoomStack[\count($this->zoomStack) - 1]];
        }

        return $this->profile->roots;
    }

    public function sortLabel(): string
    {
        return match ($this->sortBy) {
            'incl_ns' => 'Incl Time',
            'self_alloc' => 'Self Mem',
            'incl_alloc' => 'Incl Mem',
            'self_net' => 'Net Mem',
            'calls' => 'Calls',
            default => 'Self Time',
        };
    }

    public function sortMetric(): string
    {
        return \in_array($this->sortBy, ['self_alloc', 'incl_alloc', 'self_net'], true) ? 'memory' : 'time';
    }

    public function cycleSort(): void
    {
        $idx = array_search($this->sortBy, self::SORT_KEYS, true);
        $next = false === $idx ? 0 : ($idx + 1) % \count(self::SORT_KEYS);
        $this->sortBy = self::SORT_KEYS[$next];
        $this->overviewFuncScroll = 0;
    }

    public function toggleMetricMode(): void
    {
        $this->metricMode = 'time' === $this->metricMode ? 'memory' : 'time';
    }
}
