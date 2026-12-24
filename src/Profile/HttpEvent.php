<?php

declare(strict_types=1);

namespace ZendTop\Profile;

final readonly class HttpEvent
{
    public function __construct(
        public string $url,
        public int $ns,
        public int $alloc,
        public string $caller,
        public string $file,
        public int $line,
        public ?int $startNs = null,
        public ?int $process = 0,
        public int $nodeId = -1,
        public bool $inPdoTx = false,
        public int $dtorCall = 0,
        public string $txDriver = '',
    ) {}

    /** @param list<self> $events */
    public static function overlapNs(array $events): int
    {
        usort($events, static fn (self $a, self $b): int => $a->startNs <=> $b->startNs);
        $overlap = 0;
        $ends = [];
        foreach ($events as $event) {
            // Legacy captures can lack offsets or the origin of a merged event.
            if (null === $event->startNs || null === $event->process || $event->ns <= 0) {
                continue;
            }
            $end = $ends[$event->process] ?? 0;
            $start = max(0, $event->startNs);
            $overlap += min($event->ns, max(0, $end - $start));
            $ends[$event->process] = max($end, $start + $event->ns);
        }

        return $overlap;
    }
}
