<?php

declare(strict_types=1);

namespace ZendTop\Profile;

use ZendTop\Sql\SqlPlan;

final readonly class Diagnostic
{
    public const KIND_N_PLUS_ONE = 'n+1';
    public const KIND_SQL_DUP = 'sql_dup';
    public const KIND_SQL_SLOW = 'sql_slow';
    public const KIND_SQL_PLAN = 'sql_plan';
    public const KIND_HTTP = 'http';
    public const KIND_HTTP_SEQ = 'http_seq';
    public const KIND_TX_HTTP = 'tx_http';
    public const KIND_REDIS = 'redis';
    public const KIND_SESSION = 'session';
    public const KIND_GC = 'gc';
    public const KIND_COMPILE = 'compile';
    public const KIND_RETENTION = 'retention';
    public const KIND_MEMORY = 'memory';
    public const KIND_CPU = 'cpu';

    /**
     * @param array<string, string> $metrics
     * @param list<string>          $callPath
     * @param list<string>          $endpoints
     */
    public function __construct(
        public string $kind,
        public string $badge,
        public string $title,
        public string $impact,
        public string $summary,
        public string $advice,
        public string $file,
        public int $line,
        public array $metrics,
        public array $callPath,
        public ?string $sqlQuery = null,
        public ?int $sqlGroupIndex = null,
        public ?int $funcId = null,
        public ?int $httpGroupIndex = null,
        public array $endpoints = [],
        public ?int $redisGroupIndex = null,
        public ?int $appFuncId = null,
        public ?int $nodeId = null,
        public ?int $appNodeId = null,
        public ?SqlPlan $sqlPlan = null,
    ) {}

    public function shortLocation(): string
    {
        if ('' === $this->file) {
            return '[internal]';
        }

        return basename($this->file).($this->line > 0 ? ':'.$this->line : '');
    }
}
