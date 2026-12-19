<?php

declare(strict_types=1);

namespace ZendTop\Profile;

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

        return self::fromJson($raw, $path);
    }

    public static function fromJson(string $json, string $sourcePath = '<memory>'): Profile
    {
        $data = json_decode($json, true, 512, \JSON_THROW_ON_ERROR | \JSON_INVALID_UTF8_SUBSTITUTE);
        if (!\is_array($data) || 1 !== ($data['version'] ?? null)) {
            throw new \RuntimeException(sprintf('Unsupported zendtop profile format in "%s".', $sourcePath));
        }

        $meta = $data['meta'] ?? [];
        $funcs = [];
        foreach ($data['funcs'] ?? [] as $f) {
            $stat = new FunctionStat(
                id: (int) $f['id'],
                name: (string) $f['name'],
                file: (string) ($f['file'] ?? ''),
                line: (int) ($f['line'] ?? 0),
                internal: (bool) ($f['internal'] ?? false),
                calls: (int) ($f['calls'] ?? 0),
                selfNs: (int) ($f['self_ns'] ?? 0),
                inclNs: (int) ($f['incl_ns'] ?? 0),
                selfAlloc: (int) ($f['self_alloc'] ?? 0),
                inclAlloc: (int) ($f['incl_alloc'] ?? 0),
            );
            $funcs[$stat->id] = $stat;
        }

        $nodes = [];
        foreach ($data['nodes'] ?? [] as $n) {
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

        $sqlEvents = [];
        foreach ($data['sql'] ?? [] as $s) {
            $sqlEvents[] = new SqlEvent(
                sql: (string) ($s['sql'] ?? ''),
                ns: (int) ($s['ns'] ?? 0),
                alloc: (int) ($s['alloc'] ?? 0),
                caller: (string) ($s['caller'] ?? '{main}'),
                file: (string) ($s['file'] ?? ''),
                line: (int) ($s['line'] ?? 0),
            );
        }

        $extraInternals = [];
        if (\is_array($meta['extra_internals'] ?? null)) {
            foreach ($meta['extra_internals'] as $pat) {
                if (\is_string($pat) && '' !== $pat) {
                    $extraInternals[] = $pat;
                }
            }
        }
        $internalsMode = (string) ($meta['internals_mode'] ?? ([] !== $extraInternals ? 'custom' : 'default'));

        return new Profile(
            sourcePath: $sourcePath,
            phpVersion: (string) ($meta['php_version'] ?? PHP_VERSION),
            sapi: (string) ($meta['sapi'] ?? 'cli'),
            script: (string) ($meta['script'] ?? ''),
            startedAt: (int) ($meta['started_at'] ?? 0),
            wallNs: (int) ($meta['wall_ns'] ?? 0),
            peakMemBytes: (int) ($meta['peak_mem_bytes'] ?? 0),
            totalCalls: (int) ($meta['total_calls'] ?? 0),
            totalSql: (int) ($meta['total_sql'] ?? \count($sqlEvents)),
            totalSqlNs: (int) ($meta['total_sql_ns'] ?? 0),
            sqlDropped: (int) ($meta['sql_dropped'] ?? 0),
            funcs: $funcs,
            nodes: $nodes,
            roots: $roots,
            sqlEvents: $sqlEvents,
            httpMethod: (string) ($meta['http_method'] ?? ''),
            httpUri: (string) ($meta['http_uri'] ?? ''),
            httpStatus: (int) ($meta['http_status'] ?? 0),
            processes: max(1, (int) ($meta['processes'] ?? 1)),
            internalsMode: $internalsMode,
            extraInternals: $extraInternals,
        );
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
        $mergedSql = [];

        $primaryMeta = null;
        $maxWallNs = max(0, $wallNs);
        $maxPeakMem = 0;
        $totalCalls = 0;
        $totalSql = 0;
        $sqlDropped = 0;
        $totalSqlNs = 0;
        $procCount = 0;

        foreach ($paths as $path) {
            if (!is_file($path) || !is_readable($path)) {
                continue;
            }
            $raw = @file_get_contents($path);
            if (!\is_string($raw) || '' === $raw) {
                continue;
            }
            try {
                $data = json_decode($raw, true, 512, \JSON_THROW_ON_ERROR | \JSON_INVALID_UTF8_SUBSTITUTE);
            } catch (\Throwable) {
                continue;
            }
            if (!\is_array($data) || 1 !== ($data['version'] ?? null)) {
                continue;
            }

            $meta = \is_array($data['meta'] ?? null) ? $data['meta'] : [];
            if (null === $primaryMeta) {
                $primaryMeta = $meta;
            }

            $procCount++;
            $maxWallNs = max($maxWallNs, (int) ($meta['wall_ns'] ?? 0));
            $maxPeakMem = max($maxPeakMem, (int) ($meta['peak_mem_bytes'] ?? 0));
            $totalCalls += (int) ($meta['total_calls'] ?? 0);
            $totalSql += (int) ($meta['total_sql'] ?? 0);
            $sqlDropped += (int) ($meta['sql_dropped'] ?? 0);
            $totalSqlNs += (int) ($meta['total_sql_ns'] ?? 0);

            /** @var array<int, int> $localToGlobalFunc */
            $localToGlobalFunc = [];
            foreach ($data['funcs'] ?? [] as $f) {
                $oldId = (int) $f['id'];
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
                    ];
                }

                $gid = $funcKeyToId[$key];
                $localToGlobalFunc[$oldId] = $gid;
                $mergedFuncs[$gid]['calls'] += (int) ($f['calls'] ?? 0);
                $mergedFuncs[$gid]['self_ns'] += (int) ($f['self_ns'] ?? 0);
                $mergedFuncs[$gid]['incl_ns'] += (int) ($f['incl_ns'] ?? 0);
                $mergedFuncs[$gid]['self_alloc'] += (int) ($f['self_alloc'] ?? 0);
                $mergedFuncs[$gid]['incl_alloc'] += (int) ($f['incl_alloc'] ?? 0);
            }

            /** @var array<int, int> $localToGlobalNode */
            $localToGlobalNode = [];
            $nodeBase = \count($mergedNodes);
            $rawNodes = $data['nodes'] ?? [];
            foreach ($rawNodes as $idx => $n) {
                $localToGlobalNode[(int) $n['id']] = $nodeBase + $idx;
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
                ];
            }

            foreach ($data['sql'] ?? [] as $s) {
                $mergedSql[] = $s;
            }
        }

        if (0 === $procCount) {
            return 0;
        }

        $outMeta = [
            'php_version' => (string) ($primaryMeta['php_version'] ?? PHP_VERSION),
            'sapi' => (string) ($primaryMeta['sapi'] ?? 'cli'),
            'script' => (string) ($primaryMeta['script'] ?? ''),
            'started_at' => (int) ($primaryMeta['started_at'] ?? time()),
            'wall_ns' => $maxWallNs,
            'peak_mem_bytes' => $maxPeakMem,
            'total_calls' => $totalCalls,
            'total_sql' => $totalSql,
            'sql_dropped' => $sqlDropped,
            'total_sql_ns' => $totalSqlNs,
            'processes' => $procCount,
            'internals_mode' => (string) ($primaryMeta['internals_mode'] ?? 'default'),
        ];
        if ('all' !== $outMeta['internals_mode']) {
            $outMeta['unobserved_internals_attribution'] = 'caller_self';
        }
        if (\is_array($primaryMeta['extra_internals'] ?? null) && [] !== $primaryMeta['extra_internals']) {
            $outMeta['extra_internals'] = array_values($primaryMeta['extra_internals']);
        }
        if (!empty($primaryMeta['http_method'])) {
            $outMeta['http_method'] = (string) $primaryMeta['http_method'];
            $outMeta['http_uri'] = (string) ($primaryMeta['http_uri'] ?? '');
            $outMeta['http_status'] = (int) ($primaryMeta['http_status'] ?? 200);
        }

        $json = json_encode([
            'version' => 1,
            'meta' => $outMeta,
            'funcs' => $mergedFuncs,
            'nodes' => $mergedNodes,
            'sql' => $mergedSql,
        ], \JSON_THROW_ON_ERROR | \JSON_INVALID_UTF8_SUBSTITUTE);

        // Publish a complete profile with the same permissions as the native writer.
        $tmp = tempnam(\dirname($outPath), '.zendtop-');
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
