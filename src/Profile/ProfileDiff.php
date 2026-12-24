<?php

declare(strict_types=1);

namespace ZendTop\Profile;

final readonly class ProfileDiff
{
    public ?string $tracingNote;

    /** @var list<array{label: string, before: int, after: int}> */
    public array $workChanges;

    /**
     * @param list<FunctionDiff> $functions
     */
    public function __construct(
        public Profile $before,
        public Profile $after,
        public array $functions,
    ) {
        $changed = $before->internalsMode !== $after->internalsMode
            || ('custom' === $before->internalsMode && self::patterns($before) !== self::patterns($after));
        $this->tracingNote = $changed ? 'Tracing settings differ. Call counts and self time may shift.' : null;
        $this->workChanges = self::workChanges($before, $after);
    }

    /** @return list<array{label: string, before: int, after: int}> */
    private static function workChanges(Profile $before, Profile $after): array
    {
        foreach ([$before, $after] as $profile) {
            if ($profile->sqlDropped || $profile->httpDropped || $profile->nodesDropped
                || $profile->totalSql !== \count($profile->sqlEvents) || $profile->totalHttp !== \count($profile->httpEvents)) {
                return [];
            }
        }

        $old = self::writeCounts($before);
        $new = self::writeCounts($after);
        $changes = [];
        foreach ($old + $new as $label => $_) {
            $b = $old[$label] ?? [];
            $a = $new[$label] ?? [];
            // Legacy captures cannot distinguish drivers. Avoid inventing a move.
            if (isset($a['']) || isset($b['']) || 1 === \count($a + $b)) {
                $b = ['' => array_sum($b)];
                $a = ['' => array_sum($a)];
            }
            foreach ($a + $b as $driver => $_count) {
                if (($a[$driver] ?? 0) !== ($b[$driver] ?? 0)) {
                    $changes[] = [
                        'label' => '' === $driver ? $label : "[{$driver}] {$label}",
                        'before' => $b[$driver] ?? 0,
                        'after' => $a[$driver] ?? 0,
                    ];
                }
            }
        }
        // A write that appeared or vanished deserves a look even if it only ran once.
        usort($changes, static function (array $x, array $y): int {
            $xOnly = 0 === min($x['before'], $x['after']);
            $yOnly = 0 === min($y['before'], $y['after']);

            return ($yOnly <=> $xOnly)
                ?: (abs($y['after'] - $y['before']) <=> abs($x['after'] - $x['before']))
                ?: strcmp($x['label'], $y['label']);
        });

        if ($before->pdoTransactions && $after->pdoTransactions) {
            $b = \count($before->transactionHttpEvents());
            $a = \count($after->transactionHttpEvents());
            if ($a !== $b) {
                array_unshift($changes, ['label' => 'HTTP in PDO transaction', 'before' => $b, 'after' => $a]);
            }
        }

        if ($before->hasCompleteWorkerDtors() && $after->hasCompleteWorkerDtors()) {
            $b = $before->crossCaptureDtorSqlCount();
            $a = $after->crossCaptureDtorSqlCount();
            if ($a !== $b) {
                $changes[] = ['label' => 'SQL during __destruct (prior capture ctor)', 'before' => $b, 'after' => $a];
            }
        }

        return $changes;
    }

    /** @return array<string, array<string, int>> Observed calls by verb, table and driver, irrespective of values or batch size. */
    private static function writeCounts(Profile $profile): array
    {
        $name = '(?:[a-z_][a-z0-9_]*|"[a-z_][a-z0-9_]*"|`[a-z_][a-z0-9_]*`)';
        $pattern = '~^(INSERT(?: OR (?:IGNORE|REPLACE|ABORT|FAIL|ROLLBACK)| IGNORE)? INTO|REPLACE INTO|UPDATE|DELETE FROM) ('.$name.'(?:\.'.$name.')?)'
            .'(?=\(|;|\z| (?:SET|SELECT|WHERE|LIMIT|VALUES|RETURNING|DEFAULT)\b| \()~i';
        $counts = [];
        foreach ($profile->sqlGroups() as $group) {
            if (1 !== preg_match($pattern, $group->normalizedSql, $match)) {
                continue;
            }
            $verb = strtoupper(explode(' ', $match[1])[0]);
            $label = $verb.' '.str_replace(['"', '`'], '', $match[2]);
            $counts[$label][$group->driver] = ($counts[$label][$group->driver] ?? 0) + $group->count;
        }

        return $counts;
    }

    /** @return list<string> */
    private static function patterns(Profile $profile): array
    {
        $patterns = array_unique(array_map('strtolower', $profile->extraInternals));
        sort($patterns, \SORT_STRING);

        return $patterns;
    }

    public static function compare(Profile $before, Profile $after): self
    {
        $bMap = self::indexFuncs($before->funcs);
        $aMap = self::indexFuncs($after->funcs);

        $names = array_unique([...array_keys($bMap), ...array_keys($aMap)]);
        $diffs = [];

        foreach ($names as $name) {
            $bf = $bMap[$name] ?? null;
            $af = $aMap[$name] ?? null;

            $diffs[] = new FunctionDiff(
                name: $name,
                beforeCalls: $bf['calls'] ?? 0,
                afterCalls: $af['calls'] ?? 0,
                beforeSelfNs: $bf['selfNs'] ?? 0,
                afterSelfNs: $af['selfNs'] ?? 0,
                beforeInclNs: $bf['inclNs'] ?? 0,
                afterInclNs: $af['inclNs'] ?? 0,
                beforeAlloc: $bf['inclAlloc'] ?? 0,
                afterAlloc: $af['inclAlloc'] ?? 0,
            );
        }

        usort($diffs, static fn (FunctionDiff $x, FunctionDiff $y): int => abs($y->selfDeltaNs()) <=> abs($x->selfDeltaNs()));

        return new self($before, $after, $diffs);
    }

    /**
     * Coalesces `{main:script.php}` entrypoints into `{main}` so cross-file diffs do not show fake filename churn.
     *
     * @param array<int, FunctionStat> $funcs
     * @return array<string, array{calls: int, selfNs: int, inclNs: int, inclAlloc: int}>
     */
    private static function indexFuncs(array $funcs): array
    {
        $map = [];
        foreach ($funcs as $f) {
            $key = str_starts_with($f->name, '{main:') ? '{main}' : $f->name;
            if (!isset($map[$key])) {
                $map[$key] = ['calls' => 0, 'selfNs' => 0, 'inclNs' => 0, 'inclAlloc' => 0];
            }
            $map[$key]['calls'] += $f->calls;
            $map[$key]['selfNs'] += $f->selfNs;
            $map[$key]['inclNs'] += $f->inclNs;
            $map[$key]['inclAlloc'] += $f->inclAlloc;
        }

        return $map;
    }

    public function wallSpeedup(): float
    {
        if ($this->after->wallNs <= 0) {
            return 1.0;
        }

        return $this->before->wallNs / $this->after->wallNs;
    }
}
