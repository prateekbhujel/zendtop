<?php

declare(strict_types=1);

namespace ZendTop\Profile;

use ZendTop\Format;

final readonly class RedisGroup
{
    public const SEVERITY_OK = 'ok';
    public const SEVERITY_SLOW = 'slow';
    public const SEVERITY_LOOP = 'loop';
    public const SEVERITY_FAIL = 'fail';
    public const SEVERITY_TIMEOUT = 'timeout';

    public function __construct(
        public string $cmd,
        public string $mode,
        public string $ops,
        public bool $discarded,
        public bool $failed,
        public string $caller,
        public string $file,
        public int $line,
        public int $count,
        public int $totalCmds,
        public int $totalKeys,
        public int $totalNs,
        public int $maxNs,
        public int $totalAlloc,
        public string $severity,
        public int $nodeId = -1,
        public int $inTxCount = 0,
        public bool $timedOut = false,
    ) {}

    public static function bucketKey(
        string $mode,
        string $cmd,
        string $ops,
        bool $discarded,
        bool $failed,
        bool $timedOut,
        string $caller,
        string $file,
        int $line,
    ): string {
        return $mode."\0".$cmd."\0".$ops."\0".($discarded ? '1' : '0')."\0".($failed ? '1' : '0')."\0".($timedOut ? '1' : '0')."\0".$caller."\0".$file."\0".$line;
    }

    public function avgNs(): int
    {
        return $this->count > 0 ? intdiv($this->totalNs, $this->count) : 0;
    }

    public function displayCaller(): string
    {
        return Format::cleanFuncName($this->caller);
    }

    public function tableLocation(): string
    {
        if ('' !== $this->file) {
            return basename($this->file).($this->line > 0 ? ':'.$this->line : '');
        }

        return Format::cleanFuncName($this->caller);
    }

    public function shortCallsite(): string
    {
        $loc = '' !== $this->file ? basename($this->file).($this->line > 0 ? ':'.$this->line : '') : '';

        return '' !== $loc ? "{$this->caller} ({$loc})" : $this->caller;
    }

    public function summaryLabel(): string
    {
        if ('pipeline' === $this->mode || 'multi' === $this->mode) {
            $head = 'pipeline' === $this->mode ? 'PIPELINE' : ($this->discarded ? 'MULTI' : 'MULTI/EXEC');
            if ($this->discarded) {
                $head .= ' [DISCARDED]';
            } elseif ($this->failed) {
                $head .= ' [FAILED]';
            }
            $cmdPart = '' !== $this->ops
                ? sprintf('%s %s', Format::count($this->totalCmds), $this->ops)
                : sprintf('%s %s', Format::count($this->totalCmds), 1 === $this->totalCmds ? 'cmd' : 'cmds');
            $details = [$cmdPart];
            if ($this->totalKeys > 0) {
                $details[] = sprintf('%s %s', Format::count($this->totalKeys), 1 === $this->totalKeys ? 'key' : 'keys');
            }

            return $head.' ('.implode(' · ', $details).')';
        }

        $head = $this->cmd;
        if ($this->failed) {
            $head .= ' [FAILED]';
        } elseif ($this->timedOut) {
            $head .= ' [TIMEOUT]';
        }
        if ($this->totalKeys > 0) {
            return sprintf('%s (%s %s)', $head, Format::count($this->totalKeys), 1 === $this->totalKeys ? 'key' : 'keys');
        }

        return $head;
    }

    /**
     * @param list<RedisEvent> $events
     * @return list<self>
     */
    public static function analyze(array $events, int $loopThreshold = 5, int $slowNs = 10_000_000): array
    {
        /** @var array<string, array{cmd: string, mode: string, ops: string, discarded: bool, failed: bool, timedOut: bool, caller: string, file: string, line: int, count: int, totalCmds: int, totalKeys: int, totalNs: int, maxNs: int, totalAlloc: int, perProc: array<int, int>, nodeNs: array<int, int>, inTxCount: int}> $buckets */
        $buckets = [];

        foreach ($events as $ev) {
            $key = self::bucketKey($ev->mode, $ev->cmd, $ev->ops, $ev->discarded, $ev->failed, $ev->timedOut, $ev->caller, $ev->file, $ev->line);
            if (!isset($buckets[$key])) {
                $buckets[$key] = [
                    'cmd' => $ev->cmd,
                    'mode' => $ev->mode,
                    'ops' => $ev->ops,
                    'discarded' => $ev->discarded,
                    'failed' => $ev->failed,
                    'timedOut' => $ev->timedOut,
                    'caller' => $ev->caller,
                    'file' => $ev->file,
                    'line' => $ev->line,
                    'count' => 0,
                    'totalCmds' => 0,
                    'totalKeys' => 0,
                    'totalNs' => 0,
                    'maxNs' => 0,
                    'totalAlloc' => 0,
                    'perProc' => [],
                    'nodeNs' => [],
                    'inTxCount' => 0,
                ];
            }
            $buckets[$key]['count']++;
            $buckets[$key]['totalCmds'] += max(0, $ev->cmds);
            $buckets[$key]['totalKeys'] += max(0, $ev->keys);
            $buckets[$key]['totalNs'] += max(0, $ev->ns);
            if ($ev->ns > $buckets[$key]['maxNs']) {
                $buckets[$key]['maxNs'] = $ev->ns;
            }
            $buckets[$key]['totalAlloc'] += max(0, $ev->alloc);
            if (null !== $ev->process) {
                $buckets[$key]['perProc'][$ev->process] = ($buckets[$key]['perProc'][$ev->process] ?? 0) + 1;
            }
            if ($ev->nodeId >= 0) {
                $buckets[$key]['nodeNs'][$ev->nodeId] = ($buckets[$key]['nodeNs'][$ev->nodeId] ?? 0) + max(1, $ev->ns);
            }
            if ('' !== $ev->txDriver) {
                $buckets[$key]['inTxCount']++;
            }
        }

        $groups = [];
        foreach ($buckets as $b) {
            $maxPerProc = [] !== $b['perProc'] ? max($b['perProc']) : 0;
            if ($b['failed'] || $b['discarded']) {
                $severity = self::SEVERITY_FAIL;
            } elseif ($b['timedOut']) {
                $severity = self::SEVERITY_TIMEOUT;
            } elseif ('direct' === $b['mode'] && $maxPerProc >= $loopThreshold) {
                $severity = self::SEVERITY_LOOP;
            } elseif ($b['maxNs'] >= $slowNs) {
                $severity = self::SEVERITY_SLOW;
            } else {
                $severity = self::SEVERITY_OK;
            }

            $nodeId = -1;
            if ([] !== $b['nodeNs']) {
                arsort($b['nodeNs'], \SORT_NUMERIC);
                $nodeId = (int) array_key_first($b['nodeNs']);
            }

            $groups[] = new self(
                cmd: $b['cmd'],
                mode: $b['mode'],
                ops: $b['ops'],
                discarded: $b['discarded'],
                failed: $b['failed'],
                caller: $b['caller'],
                file: $b['file'],
                line: $b['line'],
                count: $b['count'],
                totalCmds: $b['totalCmds'],
                totalKeys: $b['totalKeys'],
                totalNs: $b['totalNs'],
                maxNs: $b['maxNs'],
                totalAlloc: $b['totalAlloc'],
                severity: $severity,
                nodeId: $nodeId,
                inTxCount: $b['inTxCount'],
                timedOut: $b['timedOut'],
            );
        }

        usort($groups, static function (self $a, self $b): int {
            $rank = static fn (string $s): int => match ($s) {
                self::SEVERITY_LOOP => 0,
                self::SEVERITY_FAIL => 1,
                self::SEVERITY_SLOW => 2,
                self::SEVERITY_TIMEOUT => 3,
                default => 4,
            };

            return ($rank($a->severity) <=> $rank($b->severity))
                ?: ($b->totalNs <=> $a->totalNs)
                ?: ($b->totalCmds <=> $a->totalCmds);
        });

        return $groups;
    }
}
