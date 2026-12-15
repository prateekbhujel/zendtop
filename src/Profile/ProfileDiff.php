<?php

declare(strict_types=1);

namespace ZendTop\Profile;

final readonly class ProfileDiff
{
    /**
     * @param list<FunctionDiff> $functions
     */
    public function __construct(
        public Profile $before,
        public Profile $after,
        public array $functions,
    ) {}

    public static function compare(Profile $before, Profile $after): self
    {
        /** @var array<string, FunctionStat> $bMap */
        $bMap = [];
        foreach ($before->funcs as $f) {
            $bMap[$f->name] = $f;
        }
        /** @var array<string, FunctionStat> $aMap */
        $aMap = [];
        foreach ($after->funcs as $f) {
            $aMap[$f->name] = $f;
        }

        $names = array_unique([...array_keys($bMap), ...array_keys($aMap)]);
        $diffs = [];

        foreach ($names as $name) {
            $bf = $bMap[$name] ?? null;
            $af = $aMap[$name] ?? null;

            $diffs[] = new FunctionDiff(
                name: $name,
                beforeCalls: $bf?->calls ?? 0,
                afterCalls: $af?->calls ?? 0,
                beforeSelfNs: $bf?->selfNs ?? 0,
                afterSelfNs: $af?->selfNs ?? 0,
                beforeInclNs: $bf?->inclNs ?? 0,
                afterInclNs: $af?->inclNs ?? 0,
                beforeAlloc: $bf?->inclAlloc ?? 0,
                afterAlloc: $af?->inclAlloc ?? 0,
            );
        }

        usort($diffs, static fn (FunctionDiff $x, FunctionDiff $y): int => abs($y->selfDeltaNs()) <=> abs($x->selfDeltaNs()));

        return new self($before, $after, $diffs);
    }

    public function wallSpeedup(): float
    {
        if ($this->after->wallNs <= 0) {
            return 1.0;
        }

        return $this->before->wallNs / $this->after->wallNs;
    }
}
