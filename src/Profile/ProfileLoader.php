<?php

declare(strict_types=1);

namespace ZendTop\Profile;

use ZendTop\Format;
use ZendTop\Sql\SqlPlan;
use ZendTop\Sql\SqlPlanAnalyzer;

final class ProfileLoader
{
    public static function loadFile(string $path): Profile
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new \RuntimeException(sprintf('Profile file "%s" does not exist or is not readable.', $path));
        }

        $raw = file_get_contents($path);
        if (false === $raw) {
            throw new \RuntimeException(sprintf('Unable to read profile file "%s".', $path));
        }

        try {
            return self::fromJson($raw, $path);
        } catch (\JsonException $e) {
            throw new \RuntimeException(sprintf('Invalid profile "%s". %s.', $path, $e->getMessage()), 0, $e);
        }
    }

    public static function fromJson(string $json, string $sourcePath = '<memory>'): Profile
    {
        $data = json_decode($json, true, 512, \JSON_THROW_ON_ERROR | \JSON_INVALID_UTF8_SUBSTITUTE);
        if (!\is_array($data) || 1 !== ($data['version'] ?? null)) {
            throw new \RuntimeException(sprintf('Unsupported zendtop profile format in "%s".', $sourcePath));
        }

        $meta = $data['meta'] ?? [];
        if (!\is_array($meta)) {
            throw new \RuntimeException(sprintf('Invalid profile "%s": meta must be an object.', $sourcePath));
        }

        $sanitizeCache = [];
        $sanitize = static function (string $s) use (&$sanitizeCache): string {
            if (isset($sanitizeCache[$s])) {
                return $sanitizeCache[$s];
            }
            $clean = Format::sanitizeText($s);
            if (\count($sanitizeCache) < 4096) {
                $sanitizeCache[$s] = $clean;
            }

            return $clean;
        };

        $funcs = [];
        $rawFuncs = $data['funcs'] ?? [];
        if (!\is_array($rawFuncs)) {
            throw new \RuntimeException(sprintf('Invalid profile "%s": funcs must be a list.', $sourcePath));
        }
        foreach ($rawFuncs as $f) {
            if (!\is_array($f) || !isset($f['id'], $f['name'])) {
                throw new \RuntimeException(sprintf('Invalid profile "%s": func entry is missing required id or name.', $sourcePath));
            }
            $stat = new FunctionStat(
                id: (int) $f['id'],
                name: $sanitize((string) $f['name']),
                file: $sanitize((string) ($f['file'] ?? '')),
                line: (int) ($f['line'] ?? 0),
                internal: (bool) ($f['internal'] ?? false),
                calls: (int) ($f['calls'] ?? 0),
                selfNs: (int) ($f['self_ns'] ?? 0),
                inclNs: (int) ($f['incl_ns'] ?? 0),
                selfAlloc: (int) ($f['self_alloc'] ?? 0),
                inclAlloc: (int) ($f['incl_alloc'] ?? 0),
                selfNetAlloc: (int) ($f['self_net_alloc'] ?? 0),
                inclNetAlloc: (int) ($f['incl_net_alloc'] ?? 0),
            );
            $funcs[$stat->id] = $stat;
        }

        $nodes = [];
        $rawNodes = $data['nodes'] ?? [];
        if (!\is_array($rawNodes)) {
            throw new \RuntimeException(sprintf('Invalid profile "%s": nodes must be a list.', $sourcePath));
        }
        foreach ($rawNodes as $n) {
            if (!\is_array($n) || !isset($n['id'], $n['parent'], $n['func'])) {
                throw new \RuntimeException(sprintf('Invalid profile "%s": node entry is missing required id, parent, or func.', $sourcePath));
            }
            $fid = (int) $n['func'];
            $func = $funcs[$fid] ?? new FunctionStat($fid, '{unknown}', '', 0, false, 0, 0, 0, 0, 0);
            $node = new CallNode(
                id: (int) $n['id'],
                parentId: (int) $n['parent'],
                funcId: $fid,
                func: $func,
                calls: (int) ($n['calls'] ?? 0),
                selfNs: (int) ($n['self_ns'] ?? 0),
                inclNs: (int) ($n['incl_ns'] ?? 0),
                selfAlloc: (int) ($n['self_alloc'] ?? 0),
                inclAlloc: (int) ($n['incl_alloc'] ?? 0),
                selfNetAlloc: (int) ($n['self_net_alloc'] ?? 0),
                inclNetAlloc: (int) ($n['incl_net_alloc'] ?? 0),
            );
            $nodes[$node->id] = $node;
        }

        $roots = [];
        foreach ($nodes as $node) {
            if ($node->parentId >= 0 && isset($nodes[$node->parentId])) {
                $nodes[$node->parentId]->children[] = $node;
            } else {
                $roots[] = $node;
            }
        }

        $processes = max(1, (int) ($meta['processes'] ?? 1));
        $sqlEvents = [];
        $rawSql = $data['sql'] ?? [];
        if (!\is_array($rawSql)) {
            throw new \RuntimeException(sprintf('Invalid profile "%s": sql must be a list.', $sourcePath));
        }
        foreach ($rawSql as $s) {
            if (!\is_array($s)) {
                throw new \RuntimeException(sprintf('Invalid profile "%s": sql entry must be an object.', $sourcePath));
            }
            $sqlEvents[] = new SqlEvent(
                sql: (string) ($s['sql'] ?? ''),
                ns: (int) ($s['ns'] ?? 0),
                alloc: (int) ($s['alloc'] ?? 0),
                caller: $sanitize((string) ($s['caller'] ?? '{main}')),
                file: $sanitize((string) ($s['file'] ?? '')),
                line: (int) ($s['line'] ?? 0),
                startNs: isset($s['start_ns']) ? (int) $s['start_ns'] : null,
                driver: $sanitize((string) ($s['driver'] ?? '')),
                async: (bool) ($s['async'] ?? false),
                nodeId: isset($s['node']) ? (int) $s['node'] : -1,
                process: isset($s['process']) ? (int) $s['process'] : ($processes > 1 ? null : 0),
                dtorCall: isset($s['dtor_call']) ? max(0, (int) $s['dtor_call']) : 0,
                planId: isset($s['plan']) && \is_int($s['plan']) && $s['plan'] >= 0 ? $s['plan'] : null,
                connId: isset($s['conn']) && \is_int($s['conn']) && $s['conn'] > 0 ? $s['conn'] : 0,
            );
        }

        /** @var array<int, SqlPlan> $sqlPlans */
        $sqlPlans = [];
        if (\is_array($data['sql_plans'] ?? null)) {
            foreach ($data['sql_plans'] as $idx => $rawPlan) {
                if (!\is_int($idx) || !\is_array($rawPlan)) {
                    continue;
                }
                $parsed = SqlPlanAnalyzer::parse($rawPlan);
                if (null !== $parsed) {
                    $sqlPlans[$idx] = $parsed;
                }
            }
        }

        $httpEvents = [];
        $rawHttp = $data['http'] ?? [];
        if (!\is_array($rawHttp)) {
            throw new \RuntimeException(sprintf('Invalid profile "%s": http must be a list.', $sourcePath));
        }
        foreach ($rawHttp as $h) {
            if (!\is_array($h)) {
                throw new \RuntimeException(sprintf('Invalid profile "%s": http entry must be an object.', $sourcePath));
            }
            $txDriver = $sanitize((string) ($h['tx_driver'] ?? ''));
            $inTx = (bool) ($h['in_pdo_tx'] ?? false) || '' !== $txDriver;
            if ($inTx && '' === $txDriver) {
                $txDriver = 'pdo';
            }
            $httpEvents[] = new HttpEvent(
                url: $sanitize((string) ($h['url'] ?? '')),
                ns: (int) ($h['ns'] ?? 0),
                alloc: (int) ($h['alloc'] ?? 0),
                caller: $sanitize((string) ($h['caller'] ?? '{main}')),
                file: $sanitize((string) ($h['file'] ?? '')),
                line: (int) ($h['line'] ?? 0),
                startNs: isset($h['start_ns']) ? (int) $h['start_ns'] : null,
                process: isset($h['process']) ? (int) $h['process'] : ($processes > 1 ? null : 0),
                nodeId: isset($h['node']) ? (int) $h['node'] : -1,
                inPdoTx: $inTx,
                dtorCall: isset($h['dtor_call']) ? max(0, (int) $h['dtor_call']) : 0,
                txDriver: $txDriver,
            );
        }

        $redisEvents = [];
        $redisTracked = \array_key_exists('redis', $data) || \array_key_exists('total_redis', $meta);
        $rawRedis = $data['redis'] ?? [];
        if (!\is_array($rawRedis)) {
            throw new \RuntimeException(sprintf('Invalid profile "%s": redis must be a list.', $sourcePath));
        }
        foreach ($rawRedis as $r) {
            if (!\is_array($r)) {
                throw new \RuntimeException(sprintf('Invalid profile "%s": redis entry must be an object.', $sourcePath));
            }
            $mode = $sanitize((string) ($r['mode'] ?? 'direct'));
            if (!\in_array($mode, ['direct', 'pipeline', 'multi'], true)) {
                $mode = 'direct';
            }
            $redisEvents[] = new RedisEvent(
                cmd: self::redisCommand($r['cmd'] ?? '', 'RAW'),
                mode: $mode,
                cmds: max(0, (int) ($r['cmds'] ?? 1)),
                keys: max(0, (int) ($r['keys'] ?? 0)),
                ns: (int) ($r['ns'] ?? 0),
                alloc: (int) ($r['alloc'] ?? 0),
                caller: $sanitize((string) ($r['caller'] ?? '{main}')),
                file: $sanitize((string) ($r['file'] ?? '')),
                line: (int) ($r['line'] ?? 0),
                startNs: isset($r['start_ns']) ? (int) $r['start_ns'] : null,
                ops: self::redisCommand($r['ops'] ?? '', ''),
                discarded: (bool) ($r['discarded'] ?? false),
                failed: (bool) ($r['failed'] ?? false),
                txDriver: $sanitize((string) ($r['tx_driver'] ?? '')),
                nodeId: isset($r['node']) ? (int) $r['node'] : -1,
                process: isset($r['process']) ? (int) $r['process'] : ($processes > 1 ? null : 0),
                dtorCall: isset($r['dtor_call']) ? max(0, (int) $r['dtor_call']) : 0,
                timedOut: (bool) ($r['timed_out'] ?? false),
            );
        }

        $workerCapture = 0;
        $workerDtorLive = 0;
        $workerDtorSkipped = 0;
        $workerDtorPartial = false;
        /** @var array<int, WorkerDtorCall> $workerDtorCalls */
        $workerDtorCalls = [];
        if (1 === $processes && \is_array($meta['worker_dtors'] ?? null)) {
            $wd = $meta['worker_dtors'];
            $workerCapture = max(0, (int) ($wd['capture'] ?? 0));
            $workerDtorLive = max(0, (int) ($wd['live'] ?? 0));
            $workerDtorSkipped = max(0, (int) ($wd['skipped'] ?? 0));
            $workerDtorPartial = (bool) ($wd['partial'] ?? false);
            if (\is_array($wd['calls'] ?? null)) {
                foreach ($wd['calls'] as $dc) {
                    if (!\is_array($dc)) {
                        continue;
                    }
                    $dcId = (int) ($dc['id'] ?? 0);
                    if ($dcId <= 0) {
                        continue;
                    }
                    $workerDtorCalls[$dcId] = new WorkerDtorCall(
                        id: $dcId,
                        nodeId: isset($dc['node']) ? (int) $dc['node'] : -1,
                        firstCtorCapture: isset($dc['first_ctor']) && \is_int($dc['first_ctor']) && $dc['first_ctor'] > 0
                            ? $dc['first_ctor']
                            : null,
                    );
                }
            }
        }

        $workerStartMem = null;
        $workerEndMem = null;
        $workerRetained = null;
        $workerGcRootsDelta = null;
        $workerLiveObjectsDelta = null;
        $workerObjectsTruncated = false;
        $workerGrownClasses = [];
        $workerPid = null;
        $workerLiveObjectsStart = null;
        $workerLiveObjectsEnd = null;
        $workerGcRunsStart = null;
        $workerGcRunsEnd = null;
        $workerStartGcRoots = null;
        $workerEndGcRoots = null;
        /** @var array<string, int> $workerTopClasses */
        $workerTopClasses = [];
        if (\is_array($meta['worker_memory'] ?? null)) {
            $wm = $meta['worker_memory'];
            if (isset($wm['pid']) && \is_int($wm['pid']) && $wm['pid'] > 0) {
                $workerPid = $wm['pid'];
            }
            if (isset($wm['start_bytes']) && \is_int($wm['start_bytes'])) {
                $workerStartMem = max(0, $wm['start_bytes']);
            }
            if (isset($wm['end_bytes']) && \is_int($wm['end_bytes'])) {
                $workerEndMem = max(0, $wm['end_bytes']);
            }
            if (isset($wm['retained_bytes']) && \is_int($wm['retained_bytes'])) {
                $workerRetained = $wm['retained_bytes'];
            }
            if (isset($wm['gc_roots_delta']) && \is_int($wm['gc_roots_delta'])) {
                $workerGcRootsDelta = $wm['gc_roots_delta'];
            }
            if (isset($wm['start_gc_roots']) && \is_int($wm['start_gc_roots'])) {
                $workerStartGcRoots = max(0, $wm['start_gc_roots']);
            }
            if (isset($wm['end_gc_roots']) && \is_int($wm['end_gc_roots'])) {
                $workerEndGcRoots = max(0, $wm['end_gc_roots']);
            }
            if (isset($wm['live_objects_start']) && \is_int($wm['live_objects_start'])) {
                $workerLiveObjectsStart = max(0, $wm['live_objects_start']);
            }
            if (isset($wm['live_objects_end']) && \is_int($wm['live_objects_end'])) {
                $workerLiveObjectsEnd = max(0, $wm['live_objects_end']);
            }
            if (isset($wm['live_objects_delta']) && \is_int($wm['live_objects_delta'])) {
                $workerLiveObjectsDelta = $wm['live_objects_delta'];
            }
            if (isset($wm['gc_runs_start']) && \is_int($wm['gc_runs_start'])) {
                $workerGcRunsStart = max(0, $wm['gc_runs_start']);
            }
            if (isset($wm['gc_runs_end']) && \is_int($wm['gc_runs_end'])) {
                $workerGcRunsEnd = max(0, $wm['gc_runs_end']);
            }
            $workerObjectsTruncated = (bool) ($wm['objects_truncated'] ?? false);
            if (\is_array($wm['grown_classes'] ?? null)) {
                foreach (\array_slice($wm['grown_classes'], 0, 16) as $gc) {
                    if (!\is_array($gc) || !\is_string($gc['class'] ?? null)) {
                        continue;
                    }
                    $delta = (int) ($gc['delta'] ?? 0);
                    $live = (int) ($gc['live'] ?? 0);
                    if ($delta <= 0) {
                        continue;
                    }
                    $cleanCls = Format::cleanFuncName(Format::sanitizeText($gc['class']));
                    $workerGrownClasses[] = [
                        'class' => $cleanCls,
                        'delta' => $delta,
                        'live' => max(0, $live),
                    ];
                    $workerTopClasses[$cleanCls] = max($workerTopClasses[$cleanCls] ?? 0, max(0, $live));
                }
            }
            if (\is_array($wm['top_classes'] ?? null)) {
                foreach (\array_slice($wm['top_classes'], 0, 16) as $tc) {
                    if (!\is_array($tc) || !\is_string($tc['class'] ?? null)) {
                        continue;
                    }
                    $live = (int) ($tc['live'] ?? 0);
                    if ($live <= 0) {
                        continue;
                    }
                    $cleanCls = Format::cleanFuncName(Format::sanitizeText($tc['class']));
                    $workerTopClasses[$cleanCls] = max($workerTopClasses[$cleanCls] ?? 0, $live);
                }
            }
        }

        $sampleIntervalMs = 0;
        $sampleOnly = false;
        $partialSampleOnly = false;
        $sampleCount = 0;
        $sampleDropped = 0;
        if (\is_array($meta['sampling'] ?? null)) {
            $sm = $meta['sampling'];
            $sampleIntervalMs = max(0, (int) ($sm['interval_ms'] ?? 0));
            $sampleOnly = (bool) ($sm['sample_only'] ?? false);
            $partialSampleOnly = !$sampleOnly && (bool) ($sm['partial_sample_only'] ?? false);
            $sampleCount = max(0, (int) ($sm['samples'] ?? 0));
            $sampleDropped = max(0, (int) ($sm['dropped'] ?? 0));
        }

        /** @var list<array{file: string, line: int, func: string, samples: int, ns: int}> $lineSamples */
        $lineSamples = [];
        if (\is_array($data['line_samples'] ?? null)) {
            foreach (\array_slice($data['line_samples'], 0, 256) as $ls) {
                if (!\is_array($ls)) {
                    continue;
                }
                $lFile = Format::sanitizeText((string) ($ls['file'] ?? ''));
                $lLine = max(0, (int) ($ls['line'] ?? 0));
                $lSamples = max(0, (int) ($ls['samples'] ?? 0));
                $lNs = max(0, (int) ($ls['ns'] ?? 0));
                if ('' === $lFile || $lSamples <= 0) {
                    continue;
                }
                $lineSamples[] = [
                    'file' => $lFile,
                    'line' => $lLine,
                    'func' => Format::cleanFuncName(Format::sanitizeText((string) ($ls['func'] ?? '{main}'))),
                    'samples' => $lSamples,
                    'ns' => $lNs,
                ];
            }
            usort($lineSamples, static fn (array $a, array $b): int => ($b['ns'] <=> $a['ns']) ?: ($b['samples'] <=> $a['samples']) ?: ($a['line'] <=> $b['line']));
        }

        $extraInternals = [];
        if (\is_array($meta['extra_internals'] ?? null)) {
            foreach ($meta['extra_internals'] as $pat) {
                if (\is_string($pat) && '' !== $pat) {
                    $extraInternals[] = Format::sanitizeText($pat);
                }
            }
        }
        $internalsMode = (string) ($meta['internals_mode'] ?? ([] !== $extraInternals ? 'custom' : 'default'));

        return new Profile(
            sourcePath: $sourcePath,
            phpVersion: Format::sanitizeText((string) ($meta['php_version'] ?? PHP_VERSION)),
            sapi: Format::sanitizeText((string) ($meta['sapi'] ?? 'cli')),
            script: Format::sanitizeText((string) ($meta['script'] ?? '')),
            startedAt: (int) ($meta['started_at'] ?? 0),
            wallNs: (int) ($meta['wall_ns'] ?? 0),
            peakMemBytes: (int) ($meta['peak_mem_bytes'] ?? 0),
            totalCalls: (int) ($meta['total_calls'] ?? 0),
            totalSql: (int) ($meta['total_sql'] ?? \count($sqlEvents)),
            totalSqlNs: (int) ($meta['total_sql_ns'] ?? array_sum(array_column($sqlEvents, 'ns'))),
            sqlDropped: (int) ($meta['sql_dropped'] ?? 0),
            funcs: $funcs,
            nodes: $nodes,
            roots: $roots,
            sqlEvents: $sqlEvents,
            httpMethod: Format::sanitizeText((string) ($meta['http_method'] ?? '')),
            httpUri: self::requestPath((string) ($meta['http_uri'] ?? '')),
            httpStatus: (int) ($meta['http_status'] ?? 0),
            processes: $processes,
            internalsMode: $internalsMode,
            extraInternals: $extraInternals,
            cpuNs: (int) ($meta['cpu_ns'] ?? 0),
            gcRuns: (int) ($meta['gc_runs'] ?? 0),
            gcCollected: (int) ($meta['gc_collected'] ?? 0),
            gcNs: (int) ($meta['gc_ns'] ?? 0),
            gcFreedBytes: (int) ($meta['gc_freed_bytes'] ?? 0),
            compileCount: (int) ($meta['compile_count'] ?? 0),
            compileNs: (int) ($meta['compile_ns'] ?? 0),
            compileTracked: isset($meta['compile_ns'], $meta['wall_ns']),
            totalHttp: (int) ($meta['total_http'] ?? \count($httpEvents)),
            totalHttpNs: (int) ($meta['total_http_ns'] ?? array_sum(array_column($httpEvents, 'ns'))),
            httpDropped: (int) ($meta['http_dropped'] ?? 0),
            httpEvents: $httpEvents,
            app: Format::sanitizeText((string) ($meta['app'] ?? '')),
            nodesDropped: (int) ($meta['nodes_dropped'] ?? 0),
            sessionCalls: (int) ($meta['session_calls'] ?? 0),
            sessionNs: (int) ($meta['session_ns'] ?? 0),
            sessionMaxNs: (int) ($meta['session_max_ns'] ?? 0),
            sessionNodeId: (int) ($meta['session_node'] ?? -1),
            sessionCaller: Format::sanitizeText((string) ($meta['session_caller'] ?? '')),
            sessionFile: Format::sanitizeText((string) ($meta['session_file'] ?? '')),
            sessionLine: (int) ($meta['session_line'] ?? 0),
            label: Format::sanitizeText((string) ($meta['label'] ?? '')),
            peakMemMode: Format::sanitizeText((string) ($meta['peak_mem_mode'] ?? 'exact')),
            sqlRedacted: (bool) ($meta['sql_redacted'] ?? false),
            pdoTransactions: (bool) ($meta['pdo_transactions'] ?? $meta['db_transactions'] ?? false),
            workerCapture: $workerCapture,
            workerDtorLive: $workerDtorLive,
            workerDtorSkipped: $workerDtorSkipped,
            workerDtorPartial: $workerDtorPartial,
            workerDtorCalls: $workerDtorCalls,
            totalRedis: (int) ($meta['total_redis'] ?? \count($redisEvents)),
            totalRedisNs: (int) ($meta['total_redis_ns'] ?? array_sum(array_column($redisEvents, 'ns'))),
            redisDropped: (int) ($meta['redis_dropped'] ?? 0),
            redisEvents: $redisEvents,
            redisTracked: $redisTracked,
            workerStartMemBytes: $workerStartMem,
            workerEndMemBytes: $workerEndMem,
            workerRetainedBytes: $workerRetained,
            workerGcRootsDelta: $workerGcRootsDelta,
            workerLiveObjectsDelta: $workerLiveObjectsDelta,
            workerObjectsTruncated: $workerObjectsTruncated,
            workerGrownClasses: $workerGrownClasses,
            workerPid: $workerPid,
            workerLiveObjectsStart: $workerLiveObjectsStart,
            workerLiveObjectsEnd: $workerLiveObjectsEnd,
            workerGcRunsStart: $workerGcRunsStart,
            workerGcRunsEnd: $workerGcRunsEnd,
            workerTopClasses: $workerTopClasses,
            workerStartGcRoots: $workerStartGcRoots,
            workerEndGcRoots: $workerEndGcRoots,
            sampleIntervalMs: $sampleIntervalMs,
            sampleOnly: $sampleOnly,
            sampleCount: $sampleCount,
            sampleDropped: $sampleDropped,
            lineSamples: $lineSamples,
            sqlPlans: $sqlPlans,
            partialSampleOnly: $partialSampleOnly,
        );
    }

    // Only the command token is recorded by the extension, never its arguments.
    private static function redisCommand(mixed $value, string $fallback): string
    {
        return \is_string($value) && preg_match('/^[A-Za-z0-9_-]{1,27}\z/', $value) ? $value : $fallback;
    }

    private static function requestPath(string $uri): string
    {
        // Older captures included the full request URI.
        $path = trim(Format::sanitizeText(substr($uri, 0, strcspn($uri, '?#'))));
        if (preg_match('~^(?:https?:)?//~i', $path)) {
            return parse_url($path, \PHP_URL_PATH) ?: '/';
        }

        return $path;
    }

    /**
     * Merges multiple .ztp profile files (e.g. parent + spawned child PHP processes such as
     * `php artisan test` -> `vendor/bin/phpunit`) into a single valid v1 .ztp file.
     *
     * @param list<string> $paths
     */
    public static function mergeFilesToFile(array $paths, string $outPath, int $wallNs = 0): int
    {
        $mergedFuncs = [];
        /** @var array<string, int> $funcKeyToId */
        $funcKeyToId = [];
        $mergedNodes = [];
        $eventBatches = [];

        $primaryMeta = null;
        $firstStart = null;
        $lastEnd = 0;
        $maxWallNs = max(0, $wallNs);
        $totalCpuNs = 0;
        $maxPeakMem = 0;
        $totalCalls = 0;
        $totalSql = 0;
        $sqlDropped = 0;
        $totalSqlNs = 0;
        $totalHttp = 0;
        $httpDropped = 0;
        $totalHttpNs = 0;
        $totalRedis = 0;
        $redisDropped = 0;
        $totalRedisNs = 0;
        $allRedisTracked = true;
        $allDbTx = true;
        $gcRuns = 0;
        $gcCollected = 0;
        $gcNs = 0;
        $gcFreedBytes = 0;
        $compileCount = 0;
        $compileNs = 0;
        $sessionCalls = 0;
        $sessionNs = 0;
        $maxSessionNs = -1;
        $sessionNodeId = -1;
        $sessionCaller = '';
        $sessionFile = '';
        $sessionLine = 0;
        $nodesDropped = 0;
        $procCount = 0;
        $allPdoTx = true;
        $allSqlRedacted = true;
        $anySampledMem = false;
        $sampleIntervalMs = 0;
        $allSampleOnly = true;
        $anySampleOnly = false;
        $anySampled = false;
        $sampleCount = 0;
        $sampleDropped = 0;
        /** @var array<string, array{file: string, line: int, func: string, samples: int, ns: int}> $mergedLineSamples */
        $mergedLineSamples = [];
        /** @var list<array<string, mixed>> $mergedSqlPlans */
        $mergedSqlPlans = [];
        /** @var array<string, int> $planKeyToId */
        $planKeyToId = [];

        foreach ($paths as $path) {
            if (!is_file($path) || !is_readable($path)) {
                return 0;
            }
            $raw = @file_get_contents($path);
            if (!\is_string($raw) || '' === $raw) {
                return 0;
            }
            try {
                $data = json_decode($raw, true, 512, \JSON_THROW_ON_ERROR | \JSON_INVALID_UTF8_SUBSTITUTE);
            } catch (\JsonException) {
                return 0;
            }
            if (!\is_array($data) || 1 !== ($data['version'] ?? null)) {
                return 0;
            }

            $meta = \is_array($data['meta'] ?? null) ? $data['meta'] : [];
            $start = isset($meta['request_start_ns']) ? (int) $meta['request_start_ns'] : null;
            $duration = (int) ($meta['wall_ns'] ?? 0);
            if (null === $primaryMeta || (null !== $start && (null === $firstStart || $start < $firstStart))) {
                $primaryMeta = $meta;
                $firstStart = $start;
            }
            if (null !== $start) {
                $lastEnd = max($lastEnd, $start + $duration);
            }

            $batchSize = max(1, (int) ($meta['processes'] ?? 1));
            $allPdoTx = $allPdoTx && !empty($meta['pdo_transactions']);
            $allDbTx = $allDbTx && !empty($meta['db_transactions']);
            $allRedisTracked = $allRedisTracked && (\array_key_exists('redis', $data) || \array_key_exists('total_redis', $meta));
            $allSqlRedacted = $allSqlRedacted && !empty($meta['sql_redacted']);
            if ('sampled' === ($meta['peak_mem_mode'] ?? '')) {
                $anySampledMem = true;
            }
            $maxWallNs = max($maxWallNs, $duration);
            $totalCpuNs += (int) ($meta['cpu_ns'] ?? 0);
            $maxPeakMem = max($maxPeakMem, (int) ($meta['peak_mem_bytes'] ?? 0));
            $totalCalls += (int) ($meta['total_calls'] ?? 0);
            $sql = $data['sql'] ?? [];
            $http = $data['http'] ?? [];
            $redis = \is_array($data['redis'] ?? null) ? $data['redis'] : [];
            $batchProcBase = $procCount;
            $procCount += $batchSize;
            $totalSql += (int) ($meta['total_sql'] ?? \count($sql));
            $sqlDropped += (int) ($meta['sql_dropped'] ?? 0);
            $totalSqlNs += (int) ($meta['total_sql_ns'] ?? array_sum(array_column($sql, 'ns')));
            $totalHttp += (int) ($meta['total_http'] ?? \count($http));
            $httpDropped += (int) ($meta['http_dropped'] ?? 0);
            $totalHttpNs += (int) ($meta['total_http_ns'] ?? array_sum(array_column($http, 'ns')));
            $totalRedis += (int) ($meta['total_redis'] ?? \count($redis));
            $redisDropped += (int) ($meta['redis_dropped'] ?? 0);
            $totalRedisNs += (int) ($meta['total_redis_ns'] ?? array_sum(array_column($redis, 'ns')));
            $gcRuns += (int) ($meta['gc_runs'] ?? 0);
            $gcCollected += (int) ($meta['gc_collected'] ?? 0);
            $gcNs += (int) ($meta['gc_ns'] ?? 0);
            $gcFreedBytes += (int) ($meta['gc_freed_bytes'] ?? 0);
            $compileCount += (int) ($meta['compile_count'] ?? 0);
            $compileNs += (int) ($meta['compile_ns'] ?? 0);
            $nodesDropped += (int) ($meta['nodes_dropped'] ?? 0);
            if (\is_array($meta['sampling'] ?? null)) {
                $sm = $meta['sampling'];
                $iv = max(0, (int) ($sm['interval_ms'] ?? 0));
                if ($iv > 0) {
                    $anySampled = true;
                    $sampleIntervalMs = 0 === $sampleIntervalMs ? $iv : min($sampleIntervalMs, $iv);
                }
                $procSampleOnly = !empty($sm['sample_only']);
                $procPartialSampleOnly = !empty($sm['partial_sample_only']);
                if ($procSampleOnly || $procPartialSampleOnly) {
                    $anySampleOnly = true;
                }
                $allSampleOnly = $allSampleOnly && $procSampleOnly;
                $sampleCount += max(0, (int) ($sm['samples'] ?? 0));
                $sampleDropped += max(0, (int) ($sm['dropped'] ?? 0));
            } else {
                $allSampleOnly = false;
            }
            if (\is_array($data['line_samples'] ?? null)) {
                foreach ($data['line_samples'] as $ls) {
                    if (!\is_array($ls)) {
                        continue;
                    }
                    $lf = (string) ($ls['file'] ?? '');
                    $ll = max(0, (int) ($ls['line'] ?? 0));
                    $lfn = (string) ($ls['func'] ?? '{main}');
                    $lsamp = max(0, (int) ($ls['samples'] ?? 0));
                    $lns = max(0, (int) ($ls['ns'] ?? 0));
                    if ('' === $lf || $lsamp <= 0) {
                        continue;
                    }
                    $lkey = $lf."\0".$ll."\0".$lfn;
                    if (!isset($mergedLineSamples[$lkey])) {
                        $mergedLineSamples[$lkey] = [
                            'file' => $lf,
                            'line' => $ll,
                            'func' => $lfn,
                            'samples' => 0,
                            'ns' => 0,
                        ];
                    }
                    $mergedLineSamples[$lkey]['samples'] += $lsamp;
                    $mergedLineSamples[$lkey]['ns'] += $lns;
                }
            }

            /** @var array<int, int> $localToGlobalFunc */
            $localToGlobalFunc = [];
            foreach ($data['funcs'] ?? [] as $idx => $f) {
                $oldId = (int) ($f['id'] ?? $idx);
                $name = (string) ($f['name'] ?? '{unknown}');
                $file = (string) ($f['file'] ?? '');
                $line = (int) ($f['line'] ?? 0);
                $internal = (bool) ($f['internal'] ?? false);
                $key = $name."\0".$file."\0".$line."\0".($internal ? '1' : '0');

                if (!isset($funcKeyToId[$key])) {
                    $newId = \count($mergedFuncs);
                    $funcKeyToId[$key] = $newId;
                    $mergedFuncs[] = [
                        'id' => $newId,
                        'name' => $name,
                        'file' => $file,
                        'line' => $line,
                        'internal' => $internal,
                        'calls' => 0,
                        'self_ns' => 0,
                        'incl_ns' => 0,
                        'self_alloc' => 0,
                        'incl_alloc' => 0,
                        'self_net_alloc' => 0,
                        'incl_net_alloc' => 0,
                    ];
                }

                $gid = $funcKeyToId[$key];
                $localToGlobalFunc[$oldId] = $gid;
                $mergedFuncs[$gid]['calls'] += (int) ($f['calls'] ?? 0);
                $mergedFuncs[$gid]['self_ns'] += (int) ($f['self_ns'] ?? 0);
                $mergedFuncs[$gid]['incl_ns'] += (int) ($f['incl_ns'] ?? 0);
                $mergedFuncs[$gid]['self_alloc'] += (int) ($f['self_alloc'] ?? 0);
                $mergedFuncs[$gid]['incl_alloc'] += (int) ($f['incl_alloc'] ?? 0);
                $mergedFuncs[$gid]['self_net_alloc'] += (int) ($f['self_net_alloc'] ?? 0);
                $mergedFuncs[$gid]['incl_net_alloc'] += (int) ($f['incl_net_alloc'] ?? 0);
            }

            /** @var array<int, int> $localToGlobalNode */
            $localToGlobalNode = [];
            $nodeBase = \count($mergedNodes);
            $rawNodes = $data['nodes'] ?? [];
            foreach ($rawNodes as $idx => $n) {
                $localToGlobalNode[(int) $n['id']] = $nodeBase + $idx;
            }
            $procSessionCalls = (int) ($meta['session_calls'] ?? 0);
            if ($procSessionCalls > 0) {
                $sessionCalls += $procSessionCalls;
                $sessionNs += (int) ($meta['session_ns'] ?? 0);
                $procMax = (int) ($meta['session_max_ns'] ?? 0);
                if ($procMax > $maxSessionNs) {
                    $maxSessionNs = $procMax;
                    $sessionNodeId = $localToGlobalNode[(int) ($meta['session_node'] ?? -1)] ?? -1;
                    $sessionCaller = (string) ($meta['session_caller'] ?? '');
                    $sessionFile = (string) ($meta['session_file'] ?? '');
                    $sessionLine = (int) ($meta['session_line'] ?? 0);
                }
            }
            foreach ($rawNodes as $idx => $n) {
                $oldParent = (int) ($n['parent'] ?? -1);
                $newParent = ($oldParent >= 0 && isset($localToGlobalNode[$oldParent]))
                    ? $localToGlobalNode[$oldParent]
                    : -1;
                $mergedNodes[] = [
                    'id' => $nodeBase + $idx,
                    'parent' => $newParent,
                    'func' => $localToGlobalFunc[(int) ($n['func'] ?? 0)] ?? 0,
                    'calls' => (int) ($n['calls'] ?? 0),
                    'self_ns' => (int) ($n['self_ns'] ?? 0),
                    'incl_ns' => (int) ($n['incl_ns'] ?? 0),
                    'self_alloc' => (int) ($n['self_alloc'] ?? 0),
                    'incl_alloc' => (int) ($n['incl_alloc'] ?? 0),
                    'self_net_alloc' => (int) ($n['self_net_alloc'] ?? 0),
                    'incl_net_alloc' => (int) ($n['incl_net_alloc'] ?? 0),
                ];
            }
            /** @var array<int, int> $localToGlobalPlan */
            $localToGlobalPlan = [];
            if (\is_array($data['sql_plans'] ?? null)) {
                foreach ($data['sql_plans'] as $pidx => $rawPlan) {
                    if (!\is_int($pidx) || !\is_array($rawPlan)) {
                        continue;
                    }
                    $pkey = json_encode($rawPlan, \JSON_INVALID_UTF8_SUBSTITUTE);
                    if (!\is_string($pkey)) {
                        continue;
                    }
                    if (!isset($planKeyToId[$pkey])) {
                        $planKeyToId[$pkey] = \count($mergedSqlPlans);
                        $mergedSqlPlans[] = $rawPlan;
                    }
                    $localToGlobalPlan[$pidx] = $planKeyToId[$pkey];
                }
            }
            $eventBatches[] = [$start, $sql, $http, $redis, $batchProcBase, $batchSize, $localToGlobalNode, $localToGlobalPlan];
        }

        if (0 === $procCount) {
            return 0;
        }

        // All child clocks share the same monotonic origin. File order can differ from startup order.
        $mergedSql = [];
        $mergedHttp = [];
        $mergedRedis = [];
        foreach ($eventBatches as [$start, $sql, $http, $redis, $base, $batchSize, $nodeMap, $planMap]) {
            $offset = null === $start ? 0 : $start - $firstStart;
            foreach ($sql as $event) {
                if ($procCount > 1) {
                    if (1 === $batchSize || isset($event['process'])) {
                        $event['process'] = $base + (int) ($event['process'] ?? 0);
                    }
                    unset($event['dtor_call']);
                }
                if (isset($event['node'])) {
                    $mapped = $nodeMap[(int) $event['node']] ?? -1;
                    if ($mapped >= 0) {
                        $event['node'] = $mapped;
                    } else {
                        unset($event['node']);
                    }
                }
                if (isset($event['plan'])) {
                    $mappedPlan = $planMap[(int) $event['plan']] ?? null;
                    if (null !== $mappedPlan) {
                        $event['plan'] = $mappedPlan;
                    } else {
                        unset($event['plan']);
                    }
                }
                if ($offset && isset($event['start_ns'])) {
                    $event['start_ns'] += $offset;
                }
                $mergedSql[] = $event;
            }
            foreach ($http as $event) {
                // Anatomy uses aggregate process time. Collapse overlap only within each process.
                if ($procCount > 1) {
                    if (1 === $batchSize || isset($event['process'])) {
                        $event['process'] = $base + (int) ($event['process'] ?? 0);
                    }
                    unset($event['dtor_call']);
                }
                if (isset($event['node'])) {
                    $mapped = $nodeMap[(int) $event['node']] ?? -1;
                    if ($mapped >= 0) {
                        $event['node'] = $mapped;
                    } else {
                        unset($event['node']);
                    }
                }
                if ($offset && isset($event['start_ns'])) {
                    $event['start_ns'] += $offset;
                }
                $mergedHttp[] = $event;
            }
            foreach ($redis as $event) {
                if ($procCount > 1) {
                    if (1 === $batchSize || isset($event['process'])) {
                        $event['process'] = $base + (int) ($event['process'] ?? 0);
                    }
                    unset($event['dtor_call']);
                }
                if (isset($event['node'])) {
                    $mapped = $nodeMap[(int) $event['node']] ?? -1;
                    if ($mapped >= 0) {
                        $event['node'] = $mapped;
                    } else {
                        unset($event['node']);
                    }
                }
                if ($offset && isset($event['start_ns'])) {
                    $event['start_ns'] += $offset;
                }
                $mergedRedis[] = $event;
            }
        }
        unset($eventBatches);

        $outMeta = [
            'php_version' => (string) ($primaryMeta['php_version'] ?? PHP_VERSION),
            'sapi' => (string) ($primaryMeta['sapi'] ?? 'cli'),
            'script' => (string) ($primaryMeta['script'] ?? ''),
            'started_at' => (int) ($primaryMeta['started_at'] ?? time()),
            'wall_ns' => $maxWallNs,
            'cpu_ns' => $totalCpuNs,
            'peak_mem_bytes' => $maxPeakMem,
            'total_calls' => $totalCalls,
            'total_sql' => $totalSql,
            'sql_dropped' => $sqlDropped,
            'total_sql_ns' => $totalSqlNs,
            'total_http' => $totalHttp,
            'http_dropped' => $httpDropped,
            'total_http_ns' => $totalHttpNs,
            'gc_runs' => $gcRuns,
            'gc_collected' => $gcCollected,
            'gc_ns' => $gcNs,
            'gc_freed_bytes' => $gcFreedBytes,
            'compile_count' => $compileCount,
            'compile_ns' => $compileNs,
            'processes' => $procCount,
            'internals_mode' => (string) ($primaryMeta['internals_mode'] ?? 'default'),
        ];
        if (null !== $firstStart) {
            $outMeta['request_start_ns'] = $firstStart;
            $outMeta['wall_ns'] = max($maxWallNs, $lastEnd - $firstStart);
        }
        if ('all' !== $outMeta['internals_mode']) {
            $outMeta['unobserved_internals_attribution'] = 'caller_self';
        }
        if (\is_array($primaryMeta['extra_internals'] ?? null) && [] !== $primaryMeta['extra_internals']) {
            $outMeta['extra_internals'] = array_values($primaryMeta['extra_internals']);
        }
        if (!empty($primaryMeta['app'])) {
            $outMeta['app'] = (string) $primaryMeta['app'];
        }
        if (!empty($primaryMeta['label'])) {
            $outMeta['label'] = (string) $primaryMeta['label'];
        }
        if ($sessionCalls > 0) {
            $outMeta['session_calls'] = $sessionCalls;
            $outMeta['session_ns'] = $sessionNs;
            $outMeta['session_max_ns'] = $maxSessionNs;
            $outMeta['session_node'] = $sessionNodeId;
            $outMeta['session_caller'] = $sessionCaller;
            $outMeta['session_file'] = $sessionFile;
            $outMeta['session_line'] = $sessionLine;
        }
        if ($nodesDropped > 0) {
            $outMeta['nodes_dropped'] = $nodesDropped;
        }
        if ($anySampledMem) {
            $outMeta['peak_mem_mode'] = 'sampled';
        }
        if ($allSqlRedacted) {
            $outMeta['sql_redacted'] = true;
        }
        if ($allPdoTx) {
            $outMeta['pdo_transactions'] = true;
        }
        if ($allDbTx) {
            $outMeta['db_transactions'] = true;
        }
        if ($allRedisTracked || $totalRedis > 0 || $redisDropped > 0) {
            $outMeta['total_redis'] = $totalRedis;
            $outMeta['redis_dropped'] = $redisDropped;
            $outMeta['total_redis_ns'] = $totalRedisNs;
        }
        if ($anySampled || $anySampleOnly || $sampleCount > 0 || [] !== $mergedLineSamples) {
            $samplingMeta = [
                'interval_ms' => $sampleIntervalMs,
                'sample_only' => $allSampleOnly,
                'samples' => $sampleCount,
                'dropped' => $sampleDropped,
            ];
            if ($anySampleOnly && !$allSampleOnly) {
                $samplingMeta['partial_sample_only'] = true;
            }
            $outMeta['sampling'] = $samplingMeta;
        }
        if (!empty($primaryMeta['http_method'])) {
            $outMeta['http_method'] = (string) $primaryMeta['http_method'];
            $outMeta['http_uri'] = self::requestPath((string) ($primaryMeta['http_uri'] ?? ''));
            $outMeta['http_status'] = (int) ($primaryMeta['http_status'] ?? 200);
        }

        $payload = [
            'version' => 1,
            'meta' => $outMeta,
            'funcs' => $mergedFuncs,
            'nodes' => $mergedNodes,
            'sql' => $mergedSql,
            'http' => $mergedHttp,
        ];
        if ($allRedisTracked || [] !== $mergedRedis) {
            $payload['redis'] = $mergedRedis;
        }
        if ([] !== $mergedSqlPlans) {
            $payload['sql_plans'] = $mergedSqlPlans;
        }
        if ([] !== $mergedLineSamples) {
            $lineList = array_values($mergedLineSamples);
            usort($lineList, static fn (array $a, array $b): int => ($b['ns'] <=> $a['ns']) ?: ($b['samples'] <=> $a['samples']) ?: ($a['line'] <=> $b['line']));
            $payload['line_samples'] = \array_slice($lineList, 0, 128);
        }

        $json = json_encode($payload, \JSON_THROW_ON_ERROR | \JSON_INVALID_UTF8_SUBSTITUTE);

        if ('' === $outPath || !is_dir(\dirname($outPath))) {
            return 0;
        }
        $tmp = @tempnam(\dirname($outPath), '.zendtop-');
        if (false === $tmp) {
            return 0;
        }
        if (\strlen($json) + 1 !== file_put_contents($tmp, $json."\n")
            || ('Windows' !== \PHP_OS_FAMILY && !chmod($tmp, 0640 & ~umask()))
            || !@rename($tmp, $outPath)
        ) {
            unlink($tmp);

            return 0;
        }

        return $procCount;
    }
}
