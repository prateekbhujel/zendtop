<?php

declare(strict_types=1);

namespace ZendTop\Web;

use ZendTop\Format;
use ZendTop\Profile\CaptureOrdering;
use ZendTop\Profile\Profile;
use ZendTop\Profile\ProfileDiff;
use ZendTop\Profile\ProfileLoader;

/**
 * Bounded in-memory registry of watched .ztp captures and immutable pinned baselines.
 * Exposes opaque 16-hex-char IDs only and never returns filesystem paths to callers.
 */
final class CaptureStore
{
    public const DEFAULT_MAX_ENTRIES = 200;
    public const DEFAULT_MAX_PINS = 8;

    /** @var list<array{dir: string, app: string}> */
    private readonly array $watchDirs;

    /**
     * Newest first, with stable IDs for unchanged files in the visible window.
     *
     * @var array<string, array{id: string, path: string, sig: string, digest: string, verify: bool, seq: int, entry: array<string, mixed>}>
     */
    private array $records = [];

    /** @var array<string, string> Stable invalid files, bounded separately from valid captures. */
    private array $failedSigs = [];

    /**
     * Immutable in-memory snapshots of pinned baselines (bounded LRU).
     *
     * @var array<string, array{pinId: string, captureId: string, seq: int, entry: array<string, mixed>, profile: Profile}>
     */
    private array $pins = [];

    private int $nextSeq = 0;

    /** @param string|array<int|string, string> $watchDir */
    public function __construct(
        string|array $watchDir,
        private readonly int $maxEntries = self::DEFAULT_MAX_ENTRIES,
        private readonly int $maxPins = self::DEFAULT_MAX_PINS,
    ) {
        if ($maxEntries < 1 || $maxPins < 1) {
            throw new \InvalidArgumentException('Capture and pin limits must be positive.');
        }
        if (\is_string($watchDir)) {
            $this->watchDirs = [['dir' => $watchDir, 'app' => '']];
        } else {
            $dirs = [];
            foreach ($watchDir as $key => $dir) {
                $dirs[] = [
                    'dir' => $dir,
                    'app' => \is_string($key) ? Format::reportLabel($key) : '',
                ];
            }
            $this->watchDirs = $dirs;
        }
    }

    public static function isValidOpaqueId(string $id): bool
    {
        return 1 === preg_match('/^[0-9a-f]{16}\z/', $id);
    }

    /**
     * Refreshes bounded summaries from watched directories.
     * Detects new files, file removals, and atomic/in-place replacements without holding full trees.
     */
    public function poll(): int
    {
        $now = time();
        $previous = array_column($this->records, null, 'path');
        $files = [];
        foreach ($this->watchDirs as $dirIdx => $target) {
            if ('' === $target['dir']) {
                continue;
            }
            $dir = rtrim($target['dir'], '/\\').'/';
            foreach (@scandir($dir, \SCANDIR_SORT_NONE) ?: [] as $name) {
                if (!str_ends_with($name, '.ztp') || '.' === $name[0]) {
                    continue;
                }
                $path = $dir.$name;
                $stat = self::regularFile($path);
                if (null !== $stat && !isset($files[$path])) {
                    $files[$path] = [
                        'mtime' => $stat['mtime'],
                        'name' => $name,
                        'path' => $path,
                        'dirIdx' => $dirIdx,
                        'app' => $target['app'],
                        'sig' => self::signature($stat),
                        'verify' => $stat['mtime'] >= $now - 1 || $stat['ctime'] >= $now - 1,
                    ];
                }
            }
        }

        // Choose the window before skipping cached rows. Otherwise evicted files
        // look new on the next poll and displace the same rows over and over.
        $ordered = CaptureOrdering::orderNewestFirst(array_values($files));
        $next = $failed = [];
        foreach ($ordered as $file) {
            if (\count($next) === $this->maxEntries) {
                break;
            }
            $path = $file['path'];
            $sig = $file['sig'];
            $rec = $previous[$path] ?? null;
            if (null !== $rec && $rec['sig'] === $sig && !$rec['verify']) {
                $next[$rec['id']] = $rec;
                continue;
            }
            if (($this->failedSigs[$path] ?? null) === $sig) {
                $failed[$path] = $sig;
                continue;
            }

            // PHP stat timestamps have second precision. Recheck recent writes
            // until the timestamp settles, without decoding unchanged profiles.
            $raw = self::read($path, $sig);
            if (null === $raw) {
                continue;
            }
            $digest = hash('xxh128', $raw);
            if (null !== $rec && $rec['sig'] === $sig && $rec['digest'] === $digest) {
                $rec['verify'] = $file['verify'];
                $next[$rec['id']] = $rec;
                continue;
            }
            try {
                $entry = self::summary(ProfileLoader::fromJson($raw, $path), $file['app']);
            } catch (\Throwable) {
                if (!$file['verify']) {
                    $failed[$path] = $sig;
                }
                continue;
            }
            $id = bin2hex(random_bytes(8));
            $next[$id] = [
                'id' => $id,
                'path' => $path,
                'sig' => $sig,
                'digest' => $digest,
                'verify' => $file['verify'],
                'seq' => 0,
                'entry' => $entry,
            ];
        }

        $added = 0;
        foreach (array_reverse(array_keys($next)) as $id) {
            if (0 === $next[$id]['seq']) {
                $next[$id]['seq'] = ++$this->nextSeq;
                $added++;
            }
        }
        $this->records = $next;
        $this->failedSigs = \array_slice($failed, 0, $this->maxEntries, true);

        return $added;
    }

    /**
     * Returns bounded sanitized request summaries and per-app counts.
     *
     * @return array{apps: list<array{name: string, count: int}>, total: int, requests: list<array<string, mixed>>}
     */
    public function listRequests(?string $appFilter = null): array
    {
        $this->poll();

        $appCounts = [];
        foreach ($this->watchDirs as $target) {
            if ('' !== $target['app']) {
                $appCounts[$target['app']] = 0;
            }
        }
        foreach ($this->records as $rec) {
            if ('' !== $rec['entry']['app']) {
                $appCounts[$rec['entry']['app']] = ($appCounts[$rec['entry']['app']] ?? 0) + 1;
            }
        }
        ksort($appCounts, \SORT_STRING);
        $apps = [];
        foreach ($appCounts as $name => $count) {
            $apps[] = ['name' => (string) $name, 'count' => $count];
        }

        $filter = null !== $appFilter && '' !== $appFilter ? $appFilter : null;
        $filtered = [];
        foreach ($this->records as $rec) {
            if (null !== $filter && $rec['entry']['app'] !== $filter) {
                continue;
            }
            $filtered[] = $rec;
        }

        $dupCounts = [];
        foreach ($filtered as $rec) {
            $e = $rec['entry'];
            $k = $e['startedAt']."\0".$e['display'];
            $dupCounts[$k] = ($dupCounts[$k] ?? 0) + 1;
        }

        $requests = [];
        foreach ($filtered as $rec) {
            $e = $rec['entry'];
            $k = $e['startedAt']."\0".$e['display'];
            $requests[] = ['id' => $rec['id'], 'seq' => $rec['seq'], 'duplicateSecond' => $dupCounts[$k] > 1] + $e;
        }

        return [
            'apps' => $apps,
            'total' => \count($this->records),
            'requests' => $requests,
        ];
    }

    /**
     * Loads the full Profile on demand for a known opaque capture ID.
     *
     * @return array{id: string, seq: int, entry: array<string, mixed>, profile: Profile}|null
     */
    public function loadCapture(string $id): ?array
    {
        if (!self::isValidOpaqueId($id) || !isset($this->records[$id])) {
            return null;
        }
        $rec = $this->records[$id];
        $raw = self::read($rec['path'], $rec['sig']);
        if (null === $raw || hash('xxh128', $raw) !== $rec['digest']) {
            unset($this->records[$id]);

            return null;
        }

        try {
            $profile = ProfileLoader::fromJson($raw, $rec['path']);
        } catch (\Throwable) {
            return null;
        }

        return [
            'id' => $id,
            'seq' => $rec['seq'],
            'entry' => $rec['entry'],
            'profile' => $profile,
        ];
    }

    /**
     * Snapshots a known capture into an immutable in-memory baseline identified by an opaque pin ID.
     *
     * @return array{pinId: string, captureId: string, seq: int, entry: array<string, mixed>, profile: Profile}|null
     */
    public function pin(string $id): ?array
    {
        $loaded = $this->loadCapture($id);
        if (null === $loaded) {
            return null;
        }

        $pinId = bin2hex(random_bytes(8));
        $pin = [
            'pinId' => $pinId,
            'captureId' => $id,
            'seq' => $loaded['seq'],
            'entry' => $loaded['entry'],
            'profile' => $loaded['profile'],
        ];
        $this->pins[$pinId] = $pin;

        if (\count($this->pins) > $this->maxPins) {
            unset($this->pins[array_key_first($this->pins)]);
        }

        return $pin;
    }

    public function unpin(string $pinId): bool
    {
        if (!self::isValidOpaqueId($pinId) || !isset($this->pins[$pinId])) {
            return false;
        }
        unset($this->pins[$pinId]);

        return true;
    }

    /**
     * @return array{pinId: string, captureId: string, seq: int, entry: array<string, mixed>, profile: Profile}|null
     */
    public function getPin(string $pinId): ?array
    {
        if (!self::isValidOpaqueId($pinId)) {
            return null;
        }

        $pin = $this->pins[$pinId] ?? null;
        if (null !== $pin) {
            unset($this->pins[$pinId]);
            $this->pins[$pinId] = $pin;
        }

        return $pin;
    }

    /**
     * Compares an immutable pinned baseline against a known live capture.
     *
     * @return array{pin: array{pinId: string, captureId: string, seq: int, entry: array<string, mixed>, profile: Profile}, targetSeq: int, targetEntry: array<string, mixed>, targetProfile: Profile, diff: ProfileDiff}|null
     */
    public function compare(string $pinId, string $targetId): ?array
    {
        $pin = $this->getPin($pinId);
        if (null === $pin) {
            return null;
        }

        $loaded = $this->loadCapture($targetId);
        if (null === $loaded) {
            return null;
        }

        return [
            'pin' => $pin,
            'targetSeq' => $loaded['seq'],
            'targetEntry' => $loaded['entry'],
            'targetProfile' => $loaded['profile'],
            'diff' => ProfileDiff::compare($pin['profile'], $loaded['profile']),
        ];
    }

    /** @return array<string, mixed> */
    private static function summary(Profile $e, string $fallbackApp): array
    {
        // Do not resolve local template source files when indexing captures.
        $display = $e->reportScript();

        return [
            'app' => Format::reportLabel('' !== $e->app ? $e->app : $fallbackApp),
            'isHttp' => $e->isHttp(),
            'method' => $e->isHttp() ? $e->httpMethod : 'CLI',
            'uri' => $e->isHttp() ? $e->httpUri : $display,
            'status' => $e->isHttp() ? $e->httpStatus : 0,
            'display' => $display,
            'startedAt' => $e->startedAt,
            'wallNs' => $e->wallNs,
            'peakMemBytes' => $e->peakMemBytes,
            'totalCalls' => $e->totalCalls,
            'totalSql' => $e->totalSql,
            'totalSqlNs' => $e->totalSqlNs,
            'totalHttp' => $e->totalHttp,
            'totalRedis' => $e->totalRedis,
            'totalRedisNs' => $e->totalRedisNs,
            'nPlusOneCount' => $e->nPlusOneCount(),
            'sqlXdupCount' => $e->crossCallsiteSqlDuplicateCount(),
            'sqlPlanIssues' => $e->sqlPlanIssueCount(),
            'sqlFullScans' => $e->sqlFullScanCount(),
            'httpLoops' => $e->httpNPlusOneCount(),
            'redisLoops' => $e->redisLoopCount(),
            'txHttpCount' => \count($e->transactionHttpEvents()),
            'hasSessionFinding' => $e->hasSessionFinding(),
            'gcRuns' => $e->gcRuns,
            'gcNs' => $e->gcNs,
            'compileCount' => $e->compileCount,
            'nodesDropped' => $e->nodesDropped,
        ];
    }

    private static function regularFile(string $path): ?array
    {
        clearstatcache(true, $path);
        $stat = @lstat($path);

        return $stat && 0100000 === ($stat['mode'] & 0170000) ? $stat : null;
    }

    private static function signature(array $stat): string
    {
        return implode(':', [$stat['dev'], $stat['ino'], $stat['mtime'], $stat['ctime'], $stat['size']]);
    }

    private static function read(string $path, string $sig): ?string
    {
        $stat = self::regularFile($path);
        if (null === $stat || self::signature($stat) !== $sig) {
            return null;
        }
        $handle = @fopen($path, 'rb');
        if (false === $handle) {
            return null;
        }
        try {
            $opened = fstat($handle);
            if (!$opened || self::signature($opened) !== $sig) {
                return null;
            }
            $raw = stream_get_contents($handle);
            $after = self::regularFile($path);

            return false !== $raw && \strlen($raw) === $stat['size']
                && null !== $after && self::signature($after) === $sig ? $raw : null;
        } finally {
            fclose($handle);
        }
    }
}
