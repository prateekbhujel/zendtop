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
        $data = json_decode($json, true, 512, \JSON_THROW_ON_ERROR);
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
        );
    }
}
