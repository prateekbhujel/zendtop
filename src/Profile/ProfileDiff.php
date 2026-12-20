<?php

declare(strict_types=1);

namespace ZendTop\Profile;

final readonly class ProfileDiff
{
    public ?string $tracingNote;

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
