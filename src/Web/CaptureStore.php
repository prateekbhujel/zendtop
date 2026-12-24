<?php

declare(strict_types=1);

namespace ZendTop\Web;

use ZendTop\Format;
use ZendTop\Profile\Profile;
use ZendTop\Profile\ProfileDiff;
use ZendTop\Profile\ProfileLoader;
use ZendTop\Tui\WatchEntry;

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
     * Ordered newest-first by capture discovery.
     *
     * @var array<string, array{id: string, path: string, sig: string, seq: int, entry: WatchEntry}>
     */
    private array $records = [];

    /** @var array<string, string> Full path -> current opaque ID */
    private array $idByPath = [];

    /** @var array<string, string> Full path -> failed signature for in-transit files */
    private array $failedSigs = [];

    /**
     * Immutable in-memory snapshots of pinned baselines (bounded LRU).
     *
     * @var array<string, array{pinId: string, captureId: string, seq: int, entry: WatchEntry, profile: Profile}>
     */
    private array $pins = [];

    private int $nextSeq = 0;

    /** @param string|array<int|string, string> $watchDir */
    public function __construct(
        string|array $watchDir,
        private readonly int $maxEntries = self::DEFAULT_MAX_ENTRIES,
        private readonly int $maxPins = self::DEFAULT_MAX_PINS,
    ) {
        if (\is_string($watchDir)) {
            $this->watchDirs = [['dir' => $watchDir, 'app' => '']];
        } else {
            $dirs = [];
            foreach ($watchDir as $key => $dir) {
                $dirs[] = [
                    'dir' => $dir,
                    'app' => \is_string($key) ? Format::sanitizeText($key) : '',
                ];
            }
            $this->watchDirs = $dirs;
        }
    }

    public static function isValidOpaqueId(string $id): bool
    {
        return 1 === preg_match('/^[0-9a-f]{16}$/', $id);
    }

    /**
     * Refreshes bounded summaries from watched directories.
     * Detects new files, file removals, and atomic/in-place replacements without holding full trees.
     */
    public function poll(): int
    {
        /** @var array<string, string> $currentFiles */
        $currentFiles = [];
        foreach ($this->watchDirs as $target) {
            $dir = $target['dir'];
            if (!is_dir($dir)) {
                continue;
            }
            foreach (glob(rtrim($dir, '/\\').'/*.ztp') ?: [] as $file) {
                if (!isset($currentFiles[$file])) {
                    $currentFiles[$file] = $target['app'];
                }
            }
        }

        // Remove entries whose backing files disappeared on disk; pinned snapshots stay untouched.
        foreach (array_keys($this->idByPath) as $knownPath) {
            if (!isset($currentFiles[$knownPath])) {
                $oldId = $this->idByPath[$knownPath];
                unset($this->idByPath[$knownPath], $this->records[$oldId]);
            }
        }
        foreach (array_keys($this->failedSigs) as $failedPath) {
            if (!isset($currentFiles[$failedPath])) {
                unset($this->failedSigs[$failedPath]);
            }
        }

        $files = array_keys($currentFiles);
        usort($files, static fn (string $a, string $b): int => (basename($a) <=> basename($b)) ?: ($a <=> $b));

        $toLoad = [];
        foreach ($files as $file) {
            $sig = self::fileSignature($file);
            if (isset($this->idByPath[$file])) {
                $existingId = $this->idByPath[$file];
                if (isset($this->records[$existingId]) && $this->records[$existingId]['sig'] === $sig) {
                    continue;
                }
                // Backing file changed on disk: drop stale opaque ID and index the replacement cleanly.
                unset($this->records[$existingId], $this->idByPath[$file]);
            } elseif (($this->failedSigs[$file] ?? null) === $sig) {
                continue;
            }
            $toLoad[] = [$file, $sig];
        }

        if ([] === $toLoad) {
            return 0;
        }

        if (\count($toLoad) > $this->maxEntries) {
            $toLoad = \array_slice($toLoad, -$this->maxEntries);
        }

        $added = 0;
        foreach ($toLoad as [$file, $sig]) {
            try {
                $profile = ProfileLoader::loadFile($file);
                $entry = WatchEntry::fromProfile($profile, $currentFiles[$file] ?? '');
                unset($profile);
            } catch (\Throwable) {
                $this->failedSigs[$file] = $sig;
                continue;
            }

            unset($this->failedSigs[$file]);
            $id = bin2hex(random_bytes(8));
            $rec = [
                'id' => $id,
                'path' => $file,
                'sig' => $sig,
                'seq' => ++$this->nextSeq,
                'entry' => $entry,
            ];
            $this->records = [$id => $rec] + $this->records;
            $this->idByPath[$file] = $id;
            $added++;
        }

        if (\count($this->records) > $this->maxEntries) {
            $evicted = \array_slice($this->records, $this->maxEntries, null, true);
            $this->records = \array_slice($this->records, 0, $this->maxEntries, true);
            foreach ($evicted as $evId => $evRec) {
                if (($this->idByPath[$evRec['path']] ?? null) === $evId) {
                    unset($this->idByPath[$evRec['path']]);
                }
            }
        }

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
            if ('' !== $rec['entry']->app) {
                $appCounts[$rec['entry']->app] = ($appCounts[$rec['entry']->app] ?? 0) + 1;
            }
        }
        ksort($appCounts, \SORT_STRING);
        $apps = [];
        foreach ($appCounts as $name => $count) {
            $apps[] = ['name' => $name, 'count' => $count];
        }

        $filter = null !== $appFilter && '' !== $appFilter ? $appFilter : null;
        $filtered = [];
        foreach ($this->records as $rec) {
            if (null !== $filter && $rec['entry']->app !== $filter) {
                continue;
            }
            $filtered[] = $rec;
        }

        $dupCounts = [];
        foreach ($filtered as $rec) {
            $e = $rec['entry'];
            $k = $e->startedAt."\0".$e->displayScript();
            $dupCounts[$k] = ($dupCounts[$k] ?? 0) + 1;
        }

        $requests = [];
        foreach ($filtered as $rec) {
            $e = $rec['entry'];
            $k = $e->startedAt."\0".$e->displayScript();
            $requests[] = self::serializeEntry($rec['id'], $rec['seq'], $e, ($dupCounts[$k] ?? 0) > 1);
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
     * @return array{id: string, seq: int, entry: WatchEntry, profile: Profile}|null
     */
    public function loadCapture(string $id): ?array
    {
        if (!self::isValidOpaqueId($id) || !isset($this->records[$id])) {
            return null;
        }
        $rec = $this->records[$id];
        if (!is_file($rec['path']) || self::fileSignature($rec['path']) !== $rec['sig']) {
            $this->poll();

            return null;
        }

        try {
            $profile = ProfileLoader::loadFile($rec['path']);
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
     * @return array{pinId: string, captureId: string, seq: int, entry: WatchEntry, profile: Profile}|null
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

        while (\count($this->pins) > $this->maxPins) {
            array_shift($this->pins);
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
     * @return array{pinId: string, captureId: string, seq: int, entry: WatchEntry, profile: Profile}|null
     */
    public function getPin(string $pinId): ?array
    {
        if (!self::isValidOpaqueId($pinId)) {
            return null;
        }

        return $this->pins[$pinId] ?? null;
    }

    /**
     * Compares an immutable pinned baseline against a known live capture or another pin.
     *
     * @return array{pin: array{pinId: string, captureId: string, seq: int, entry: WatchEntry, profile: Profile}, targetSeq: int, targetEntry: WatchEntry, targetProfile: Profile, diff: ProfileDiff}|null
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
    public static function serializeEntry(string $id, int $seq, WatchEntry $e, bool $duplicateSecond = false): array
    {
        $display = $e->displayScript();

        return [
            'id' => $id,
            'seq' => $seq,
            'duplicateSecond' => $duplicateSecond,
            'app' => $e->app,
            'isHttp' => $e->isHttp(),
            'method' => $e->isHttp() ? $e->httpMethod : 'CLI',
            'uri' => $e->isHttp() ? $e->httpUri : $display,
            'status' => $e->isHttp() ? ($e->httpStatus ?: 200) : 0,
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
            'nPlusOneCount' => $e->nPlusOneCount,
            'httpLoops' => $e->httpLoops,
            'redisLoops' => $e->redisLoops,
            'txHttpCount' => $e->txHttpCount,
            'hasSessionFinding' => $e->hasSessionFinding,
            'gcRuns' => $e->gcRuns,
            'gcNs' => $e->gcNs,
            'compileCount' => $e->compileCount,
            'nodesDropped' => $e->nodesDropped,
            'topFinding' => $e->topFinding,
        ];
    }

    private static function fileSignature(string $file): string
    {
        clearstatcache(true, $file);
        $stat = @stat($file);

        return $stat ? $stat['ino'].':'.$stat['mtime'].':'.$stat['size'] : 'missing';
    }
}
