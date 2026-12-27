<?php

declare(strict_types=1);

namespace ZendTop\Tui;

use ZendTop\Format;
use ZendTop\Profile\Diagnostic;
use ZendTop\Profile\Profile;

/**
 * Lightweight summary kept in memory for each captured request in WatchApp.
 * Full call trees and SQL arrays stay on disk in the .ztp file until inspected.
 */
final readonly class WatchEntry
{
    public function __construct(
        public string $sourcePath,
        public string $script,
        public int $startedAt,
        public int $wallNs,
        public int $peakMemBytes,
        public int $totalCalls,
        public int $totalSql,
        public int $totalSqlNs,
        public string $httpMethod,
        public string $httpUri,
        public int $httpStatus,
        public int $nPlusOneCount,
        public ?string $topFinding,
        public int $gcNs = 0,
        public int $gcRuns = 0,
        public int $compileCount = 0,
        public int $totalHttp = 0,
        public int $httpLoops = 0,
        public string $app = '',
        public int $nodesDropped = 0,
        public int $sessionNs = 0,
        public string $label = '',
        public bool $hasSessionFinding = false,
        public int $txHttpCount = 0,
        public int $totalRedis = 0,
        public int $totalRedisNs = 0,
        public int $redisLoops = 0,
        public int $sqlPlanIssues = 0,
        public int $sqlFullScans = 0,
    ) {}

    public static function fromProfile(Profile $p, string $fallbackApp = ''): self
    {
        $diags = $p->diagnostics();
        $top = $diags[0] ?? null;
        $topFinding = null !== $top
            ? "{$top->badge} {$top->title} ({$top->impact}) · {$top->shortLocation()}"
            : null;
        $app = '' !== $p->app ? $p->app : Format::sanitizeText($fallbackApp);

        return new self(
            sourcePath: $p->sourcePath,
            script: $p->script,
            startedAt: $p->startedAt,
            wallNs: $p->wallNs,
            peakMemBytes: $p->peakMemBytes,
            totalCalls: $p->totalCalls,
            totalSql: $p->totalSql,
            totalSqlNs: $p->totalSqlNs,
            httpMethod: $p->httpMethod,
            httpUri: $p->httpUri,
            httpStatus: $p->httpStatus,
            nPlusOneCount: $p->nPlusOneCount(),
            topFinding: $topFinding,
            gcNs: $p->gcNs,
            gcRuns: $p->gcRuns,
            compileCount: $p->compileCount,
            totalHttp: $p->totalHttp,
            httpLoops: $p->httpNPlusOneCount(),
            app: $app,
            nodesDropped: $p->nodesDropped,
            sessionNs: $p->sessionNs,
            hasSessionFinding: \in_array(Diagnostic::KIND_SESSION, array_column($diags, 'kind'), true),
            label: $p->label,
            txHttpCount: \count($p->transactionHttpEvents()),
            totalRedis: $p->totalRedis,
            totalRedisNs: $p->totalRedisNs,
            redisLoops: $p->redisLoopCount(),
            sqlPlanIssues: $p->sqlPlanIssueCount(),
            sqlFullScans: $p->sqlFullScanCount(),
        );
    }

    public function displayScript(): string
    {
        if ('' !== $this->label) {
            return $this->label;
        }
        if ('' !== $this->httpMethod && '' !== $this->httpUri) {
            return $this->httpMethod.' '.$this->httpUri;
        }

        return '' !== $this->script
            ? basename(str_replace('\\', '/', $this->script))
            : Format::sanitizeText(basename(str_replace('\\', '/', $this->sourcePath)));
    }

    public function isHttp(): bool
    {
        return '' !== $this->httpMethod && '' !== $this->httpUri;
    }

    public function nPlusOneCount(): int
    {
        return $this->nPlusOneCount;
    }
}
