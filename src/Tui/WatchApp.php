<?php

declare(strict_types=1);

namespace ZendTop\Tui;

use ZendTop\Format;
use ZendTop\Profile\Profile;
use ZendTop\Profile\ProfileDiff;
use ZendTop\Profile\ProfileLoader;
use ZendTop\Terminal\TerminalDriver;

final class WatchApp
{
    private const MAX_ENTRIES = 200;

    /** @var array<string, true|string> Completed files, or a file signature for failed reads. */
    private array $seenFiles = [];

    /** @var list<WatchEntry> Newest request first */
    public array $profiles = [];

    /** @var list<array{dir: string, app: string}> */
    private readonly array $watchDirs;

    /** @var array<string, int> Monotonic sequence numbers by profile path. */
    private array $seqByPath = [];
    private int $nextSeq = 0;

    public int $cursor = 0;
    public int $scroll = 0;
    public ?WatchEntry $baseline = null;
    public ?Profile $baselineProfile = null;
    public ?string $appFilter = null;
    public ?string $flashMessage = null;
    public ?string $webUiUrl = null;

    /** @var (callable(): ?string)|null */
    private $onWebAction;

    private readonly string $targetLabel;

    /**
     * @param string|array<int|string, string> $watchDir
     * @param (callable(): ?string)|null $onWebAction
     */
    public function __construct(
        private readonly TerminalDriver $driver,
        string|array $watchDir,
        private readonly string $modeTitle,
        string $targetLabel,
        private readonly string $emptyHint,
        ?callable $onWebAction = null,
        ?string $webUiUrl = null,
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
        $this->targetLabel = Format::sanitizeText($targetLabel);
        $this->onWebAction = $onWebAction;
        $this->webUiUrl = $webUiUrl;
    }

    public function run(): void
    {
        Ansi::setTrueColor($this->driver->supportsTrueColor());
        $this->driver->setTitle('zendtop '.$this->modeTitle.' - '.$this->targetLabel);
        $this->driver->enter();

        try {
            $dirty = true;
            $clearNext = false;
            $lastSize = $this->driver->size();
            $lastPoll = 0.0;

            while (true) {
                $now = microtime(true);
                if (($now - $lastPoll) >= 0.15) {
                    $lastPoll = $now;
                    $previousMessage = $this->flashMessage;
                    if ($this->pollDirectory() > 0 || $this->flashMessage !== $previousMessage) {
                        $dirty = true;
                    }
                }

                $size = $this->driver->size();
                if ($size !== $lastSize) {
                    $lastSize = $size;
                    $dirty = true;
                    $clearNext = true;
                }

                if ($dirty) {
                    $this->driver->write($this->renderFrame($size['cols'], $size['rows'], $clearNext));
                    $dirty = false;
                    $clearNext = false;
                }

                $key = $this->driver->readKey(0.05);
                if (null === $key) {
                    continue;
                }
                if ('resize' === $key) {
                    $lastSize = $this->driver->size();
                    $dirty = true;
                    $clearNext = true;
                    continue;
                }

                $action = $this->handleKey($key);
                if ('quit' === $action) {
                    break;
                }
                $visible = $this->visibleProfiles();
                if ('inspect' === $action && isset($visible[$this->cursor])) {
                    $profile = $this->loadFullProfile($visible[$this->cursor]);
                    if (null !== $profile) {
                        $app = new App($this->driver);
                        $app->run($profile, null, AppState::TAB_OVERVIEW, false);
                        unset($profile);
                        $this->driver->setTitle('zendtop '.$this->modeTitle.' - '.$this->targetLabel);
                        $clearNext = true;
                    }
                } elseif ('diff' === $action && null !== $this->baseline && isset($visible[$this->cursor])) {
                    $baseProfile = $this->resolveBaselineProfile();
                    $selProfile = null !== $baseProfile ? $this->loadFullProfile($visible[$this->cursor]) : null;
                    if (null !== $baseProfile && null !== $selProfile) {
                        $diff = ProfileDiff::compare($baseProfile, $selProfile);
                        $app = new App($this->driver);
                        $app->run($selProfile, $diff, AppState::TAB_DIFF, false);
                        unset($diff, $baseProfile, $selProfile);
                        $this->driver->setTitle('zendtop '.$this->modeTitle.' - '.$this->targetLabel);
                        $clearNext = true;
                    }
                }
                $dirty = true;
            }
        } finally {
            $this->driver->leave();
        }
    }

    /**
     * Scans $watchDir for newly written .ztp files, extracts lightweight summaries,
     * and prepends them newest-first without holding full call graphs in memory.
     */
    public function pollDirectory(): int
    {
        /** @var array<string, string> $fileApps */
        $fileApps = [];
        foreach ($this->watchDirs as $target) {
            $dir = $target['dir'];
            if (!is_dir($dir)) {
                continue;
            }
            $base = rtrim($dir, '/\\').\DIRECTORY_SEPARATOR;
            foreach (@scandir($dir, \SCANDIR_SORT_NONE) ?: [] as $name) {
                if (!str_ends_with($name, '.ztp') || '.' === $name[0]) {
                    continue;
                }
                $f = $base.$name;
                if (is_file($f) && !isset($fileApps[$f])) {
                    $fileApps[$f] = $target['app'];
                }
            }
        }
        $files = array_keys($fileApps);
        usort($files, static fn (string $a, string $b): int => (basename($a) <=> basename($b)) ?: ($a <=> $b));

        if ([] !== $this->seenFiles) {
            $this->seenFiles = array_intersect_key($this->seenFiles, array_flip($files));
        }

        $unseen = [];
        foreach ($files as $file) {
            $seen = $this->seenFiles[$file] ?? null;
            if (true === $seen || (null !== $seen && $seen === self::fileSignature($file))) {
                continue;
            }
            $unseen[] = $file;
        }
        if ([] === $unseen) {
            return 0;
        }

        if (\count($unseen) > self::MAX_ENTRIES) {
            $skipCount = \count($unseen) - self::MAX_ENTRIES;
            for ($i = 0; $i < $skipCount; $i++) {
                $this->seenFiles[$unseen[$i]] = true;
            }
            $unseen = \array_slice($unseen, $skipCount);
        }

        $selectedPath = ($this->visibleProfiles()[$this->cursor] ?? null)?->sourcePath;
        $added = 0;
        foreach ($unseen as $file) {
            $this->seenFiles[$file] = true;
            try {
                $profile = ProfileLoader::loadFile($file);
                $entry = WatchEntry::fromProfile($profile, $fileApps[$file] ?? '');
                unset($profile);

                array_unshift($this->profiles, $entry);
                $this->seqByPath[$entry->sourcePath] = ++$this->nextSeq;
                $added++;
            } catch (\Throwable) {
                // A profile copied into a watched directory can still be in transit.
                $this->seenFiles[$file] = self::fileSignature($file);
                $this->flashMessage = 'Cannot read '.basename($file);
                continue;
            }
            if ($this->flashMessage === 'Cannot read '.basename($file)) {
                $this->flashMessage = null;
            }
        }

        if (\count($this->profiles) > self::MAX_ENTRIES) {
            $this->profiles = \array_slice($this->profiles, 0, self::MAX_ENTRIES);
        }

        if (null !== $selectedPath && $added > 0) {
            foreach ($this->visibleProfiles() as $idx => $item) {
                if ($item->sourcePath === $selectedPath) {
                    $this->cursor = $idx;
                    break;
                }
            }
        }

        return $added;
    }

    private static function fileSignature(string $file): string
    {
        clearstatcache(true, $file);
        $stat = @stat($file);

        return $stat ? $stat['ino'].':'.$stat['mtime'].':'.$stat['size'] : 'missing';
    }

    public function loadFullProfile(WatchEntry $entry): ?Profile
    {
        try {
            return ProfileLoader::loadFile($entry->sourcePath);
        } catch (\Throwable $e) {
            $this->flashMessage = 'Cannot open profile: '.$e->getMessage();

            return null;
        }
    }

    public function resolveBaselineProfile(): ?Profile
    {
        if (null !== $this->baselineProfile) {
            return $this->baselineProfile;
        }

        return null !== $this->baseline ? $this->loadFullProfile($this->baseline) : null;
    }

    public function handleKey(string $key): string
    {
        $this->flashMessage = null;

        $visible = $this->visibleProfiles();
        $visibleCount = \count($visible);

        if ('q' === $key || "\x03" === $key) {
            return 'quit';
        }
        if ('down' === $key || 'j' === $key) {
            if ($this->cursor + 1 < $visibleCount) {
                $this->cursor++;
            }
        } elseif ('up' === $key || 'k' === $key) {
            $this->cursor = max(0, $this->cursor - 1);
        } elseif ('pagedown' === $key) {
            $this->cursor = min(max(0, $visibleCount - 1), $this->cursor + 8);
        } elseif ('pageup' === $key) {
            $this->cursor = max(0, $this->cursor - 8);
        } elseif ('home' === $key) {
            $this->cursor = 0;
            $this->scroll = 0;
        } elseif ('end' === $key) {
            $this->cursor = max(0, $visibleCount - 1);
        } elseif ('enter' === $key) {
            if (isset($visible[$this->cursor])) {
                return 'inspect';
            }
        } elseif ('a' === $key) {
            $apps = $this->distinctApps();
            if ([] === $apps) {
                $this->appFilter = null;
            } elseif (null === $this->appFilter) {
                $this->appFilter = $apps[0];
            } else {
                $idx = array_search($this->appFilter, $apps, true);
                $this->appFilter = (false === $idx || $idx + 1 >= \count($apps)) ? null : $apps[$idx + 1];
            }
            $this->cursor = 0;
            $this->scroll = 0;
        } elseif ('b' === $key) {
            if (isset($visible[$this->cursor])) {
                $entry = $visible[$this->cursor];
                $snapshot = $this->loadFullProfile($entry);
                if (null === $snapshot) {
                    return 'stay';
                }
                $this->baseline = $entry;
                $this->baselineProfile = $snapshot;
                $this->flashMessage = 'Baseline: '.$this->baseline->displayScript().' ('.Format::ns($this->baseline->wallNs).') · press d on another request to diff';
            }
        } elseif ('d' === $key) {
            if (null === $this->baseline) {
                $this->flashMessage = 'Press b on a request to set a baseline first.';
            } elseif (isset($visible[$this->cursor])) {
                return 'diff';
            }
        } elseif ('w' === $key) {
            if (null !== $this->onWebAction) {
                try {
                    $url = ($this->onWebAction)();
                    if (\is_string($url) && '' !== $url) {
                        $this->webUiUrl = $url;
                        $this->flashMessage = 'Web UI: '.$url.' (read-only loopback)';
                    }
                } catch (\Throwable $e) {
                    $this->flashMessage = 'Web UI error: '.$e->getMessage();
                }
            } elseif (null !== $this->webUiUrl) {
                $this->flashMessage = 'Web UI: '.$this->webUiUrl;
            }
        } elseif ('c' === $key) {
            $this->profiles = [];
            $this->seqByPath = [];
            $this->nextSeq = 0;
            $this->cursor = 0;
            $this->scroll = 0;
            $this->baseline = null;
            $this->baselineProfile = null;
            $this->appFilter = null;
            $this->flashMessage = 'Cleared.';
        }

        return 'stay';
    }

    /** @return list<string> */
    private function distinctApps(): array
    {
        $seen = [];
        foreach ($this->watchDirs as $target) {
            if ('' !== $target['app']) {
                $seen[$target['app']] = true;
            }
        }
        foreach ($this->profiles as $p) {
            if ('' !== $p->app) {
                $seen[$p->app] = true;
            }
        }
        $apps = array_keys($seen);
        sort($apps, \SORT_STRING);

        return $apps;
    }

    /** @return list<WatchEntry> */
    private function visibleProfiles(): array
    {
        if (null === $this->appFilter) {
            return $this->profiles;
        }

        return array_values(array_filter(
            $this->profiles,
            fn (WatchEntry $p): bool => $p->app === $this->appFilter,
        ));
    }

    public function renderFrame(int $cols, int $rows, bool $clearScreen = false): string
    {
        $cols = max(1, $cols);
        $rows = max(1, $rows);

        $out = "\e[?2026h".($clearScreen ? "\e[2J" : '')."\e[H".Ansi::style(Theme::TEXT, Theme::BG);
        if (DashboardRenderer::tooSmall($cols, $rows)) {
            return $out.DashboardRenderer::renderTooSmall($cols, $rows)."\e[J".Ansi::RESET."\e[?2026l";
        }

        $lines = [];
        $lines[] = $this->renderTopBar($cols);

        $bodyHeight = $rows - 2;
        $innerCols = $cols - 2;
        $margin = Ansi::bgRgb(Theme::BG).' '.Ansi::RESET;

        $bodyLines = $this->renderBody($innerCols, $bodyHeight);
        for ($i = 0; $i < $bodyHeight; $i++) {
            $row = $bodyLines[$i] ?? '';
            $lines[] = $margin.Ansi::fitAnsi($row, $innerCols, Theme::BG).$margin;
        }

        $lines[] = $this->renderFooter($cols);

        foreach ($lines as $idx => $line) {
            $rowNum = $idx + 1;
            $out .= "\e[{$rowNum};1H".$line.Ansi::bgRgb(Theme::BG)."\e[K";
        }

        return $out.Ansi::bgRgb(Theme::BG)."\e[J".Ansi::RESET."\e[?2026l";
    }

    private function renderTopBar(int $cols): string
    {
        $bg = Theme::BAR_BG;
        $maxTarget = max(14, $cols - 42);
        $left = ' '.Ansi::style(Theme::TEXT_BRIGHT, $bg, true).'zend'
            .Ansi::style(Theme::CRIMSON, $bg, true).'top '
            .Ansi::style(Theme::MUTED, $bg).$this->modeTitle.' '
            .Ansi::style(Theme::BORDER, $bg).'│ '
            .Ansi::style(Theme::GREEN, $bg, true).'● live '
            .Ansi::style(Theme::TEXT_BRIGHT, $bg).Format::truncate($this->targetLabel, $maxTarget).' ';

        $count = \count($this->profiles);
        $leftLen = Ansi::visibleLen($left);
        $webPart = null !== $this->webUiUrl
            ? 'web :'.(parse_url($this->webUiUrl, \PHP_URL_PORT) ?: '').' · '
            : '';
        $right = Ansi::style(Theme::MUTED, $bg).sprintf('%s%d captured · PHP %s ', $webPart, $count, PHP_VERSION);
        if ($leftLen + Ansi::visibleLen($right) + 1 > $cols) {
            $right = Ansi::style(Theme::MUTED, $bg).sprintf('%s%d reqs ', $webPart, $count);
        }
        if ($leftLen + Ansi::visibleLen($right) + 1 > $cols) {
            $right = Ansi::style(Theme::MUTED, $bg).sprintf('%d reqs ', $count);
        }
        $gap = max(1, $cols - $leftLen - Ansi::visibleLen($right));

        return Ansi::fitAnsi($left.Ansi::bgRgb($bg).str_repeat(' ', $gap).$right, $cols, $bg);
    }

    /** @return list<string> */
    private function renderBody(int $cols, int $height): array
    {
        $visible = $this->visibleProfiles();
        $apps = $this->distinctApps();
        $showAppCol = [] !== $apps;
        $count = \count($visible);
        $slowest = 0;
        $maxMem = 0;
        $withLoops = 0;
        $sumWall = 0;
        foreach ($visible as $p) {
            $sumWall += $p->wallNs;
            if ($p->wallNs > $slowest) {
                $slowest = $p->wallNs;
            }
            if ($p->peakMemBytes > $maxMem) {
                $maxMem = $p->peakMemBytes;
            }
            if ($p->nPlusOneCount + $p->httpLoops + $p->redisLoops > 0) {
                $withLoops++;
            }
        }
        $avgWall = $count > 0 ? intdiv($sumWall, $count) : 0;

        // 1-line summary strip (replaces 4 KPI cards)
        $statItems = [
            Ansi::style(Theme::TEXT_BRIGHT, Theme::BG, true).Format::count($count).Ansi::style(Theme::MUTED, Theme::BG).' requests',
            Ansi::style(Theme::MUTED, Theme::BG).'slowest '.Ansi::style($slowest >= 50_000_000 ? Theme::AMBER : Theme::TEXT_BRIGHT, Theme::BG, true).($count > 0 ? Format::ns($slowest) : '-'),
            Ansi::style(Theme::MUTED, Theme::BG).'avg '.Ansi::style(Theme::TEXT, Theme::BG).($count > 0 ? Format::ns($avgWall) : '-'),
            Ansi::style(Theme::MUTED, Theme::BG).'max ram '.Ansi::style(Theme::PURPLE, Theme::BG).($count > 0 ? self::compactBytes($maxMem) : '-'),
            $withLoops > 0
                ? Ansi::style(Theme::RED, Theme::BG, true).sprintf('%d with loops', $withLoops)
                : Ansi::style(Theme::GREEN, Theme::BG).'0 loops',
        ];
        if (null !== $this->appFilter) {
            $statItems[] = Ansi::style(Theme::TEAL, Theme::BG, true).'app '.$this->appFilter;
        } elseif (\count($apps) > 1) {
            $counts = array_fill_keys($apps, 0);
            foreach ($this->profiles as $p) {
                if ('' !== $p->app && isset($counts[$p->app])) {
                    $counts[$p->app]++;
                }
            }
            $parts = [];
            foreach ($counts as $name => $n) {
                $parts[] = "{$name}:{$n}";
            }
            $breakdown = implode(' ', $parts);
            $statItems[] = \strlen($breakdown) <= 28
                ? Ansi::style(Theme::TEAL, Theme::BG).$breakdown
                : Ansi::style(Theme::MUTED, Theme::BG).\count($apps).' apps';
        }
        $sep = Ansi::style(Theme::BORDER, Theme::BG).' · ';
        $strip = '';
        $used = 0;
        foreach ($statItems as $i => $item) {
            $len = Ansi::visibleLen($item) + ($i > 0 ? 3 : 0);
            if ($used + $len > $cols) {
                break;
            }
            $strip .= ($i > 0 ? $sep : '').$item;
            $used += $len;
        }

        $lines = [
            Ansi::fitAnsi($strip, $cols, Theme::BG),
            UiBox::rule($cols),
        ];

        $previewH = 3; // 1 header + 2 lines
        $tableH = max(5, $height - 2 - $previewH - 1); // 1 rule before preview
        $listH = max(2, $tableH - 2); // 1 section header + 1 col header

        $this->cursor = $count > 0 ? max(0, min($this->cursor, $count - 1)) : 0;
        $this->scroll = max(0, min($this->scroll, max(0, $count - $listH)));
        if ($this->cursor < $this->scroll) {
            $this->scroll = $this->cursor;
        } elseif ($this->cursor >= $this->scroll + $listH) {
            $this->scroll = $this->cursor - $listH + 1;
        }

        $rightTag = null !== $this->baseline
            ? 'baseline: '.Format::truncate($this->baseline->displayScript(), 24)
            : 'enter inspect';
        $lines[] = UiBox::sectionHeader('Live Requests', $cols, $rightTag, Theme::TEXT_BRIGHT);

        $compact = $cols < 96;
        $timeW = 8;
        $appW = $showAppCol ? ($compact ? 9 : 13) : 0;
        $statW = $compact ? 4 : 6;
        $methW = $compact ? 4 : 6;
        $wallW = $compact ? 8 : 10;
        $memW = $compact ? 7 : 9;
        $sqlW = $compact ? 5 : 6;
        $issW = 8;
        $fixedW = 2 + $timeW + ($appW > 0 ? 1 + $appW : 0) + 1 + $statW + 1 + $methW + 1 + 1 + $wallW + 1 + $memW + 1 + $sqlW + 1 + $issW;
        $uriW = max(10, $cols - $fixedW);

        $lines[] = Ansi::style(Theme::SUBTLE, Theme::BG, true)
            .'  '.Ansi::pad('Time', $timeW)
            .($appW > 0 ? ' '.Ansi::pad('App', $appW) : '')
            .' '.Ansi::pad($compact ? 'Code' : 'Status', $statW)
            .' '.Ansi::pad($compact ? 'Mth' : 'Method', $methW)
            .' '.Ansi::pad('Endpoint / Script', $uriW)
            .' '.sprintf('%'.$wallW.'s', 'Wall')
            .' '.sprintf('%'.$memW.'s', $compact ? 'RAM' : 'Peak RAM')
            .' '.sprintf('%'.$sqlW.'s', 'SQL')
            .' '.Ansi::pad('Issues', $issW);

        if (0 === $count) {
            $emptyLines = [
                '',
                '  '.Ansi::style(Theme::TEXT_BRIGHT, Theme::BG, true).'Waiting for requests...',
                '',
            ];
            foreach (explode("\n", $this->emptyHint) as $hintLine) {
                $emptyLines[] = '  '.Ansi::style(Theme::MUTED, Theme::BG).Format::truncate($hintLine, max(12, $cols - 2));
            }
            for ($i = 0; $i < $listH; $i++) {
                $lines[] = $emptyLines[$i] ?? '';
            }
        } else {
            $dupCounts = [];
            foreach ($visible as $vp) {
                $ep = '' !== $vp->label ? $vp->label : ($vp->isHttp() ? $vp->httpUri : $vp->displayScript());
                $k = $vp->startedAt."\0".$ep;
                $dupCounts[$k] = ($dupCounts[$k] ?? 0) + 1;
            }
            for ($i = 0; $i < $listH; $i++) {
                $idx = $this->scroll + $i;
                if (!isset($visible[$idx])) {
                    $lines[] = '';
                    continue;
                }
                $p = $visible[$idx];
                $sel = ($idx === $this->cursor);
                $isBase = ($this->baseline === $p);
                $rowBg = $sel ? Theme::SELECT_BG : Theme::BG;
                $gutter = $sel ? Ansi::style(Theme::CRIMSON, $rowBg, true).'▌' : ($isBase ? Ansi::style(Theme::AMBER, $rowBg, true).'B' : Ansi::bgRgb($rowBg).' ');

                $timeStr = $p->startedAt > 0 ? date('H:i:s', $p->startedAt) : '--:--:--';
                $status = $p->isHttp() ? (string) ($p->httpStatus ?: 200) : 'CLI';
                $statusColor = match (true) {
                    $p->httpStatus >= 500 => Theme::RED,
                    $p->httpStatus >= 400 => Theme::AMBER,
                    $p->isHttp() => Theme::GREEN,
                    default => $sel ? Theme::TEXT : Theme::MUTED,
                };
                $method = $p->isHttp() ? $p->httpMethod : 'CLI';
                $endpoint = '' !== $p->label ? $p->label : ($p->isHttp() ? $p->httpUri : $p->displayScript());
                $seq = $this->seqByPath[$p->sourcePath] ?? null;
                if (null !== $seq && ($dupCounts[$p->startedAt."\0".$endpoint] ?? 0) > 1) {
                    $endpoint = '#'.$seq.' '.$endpoint;
                }

                $loops = $p->nPlusOneCount + $p->httpLoops + $p->redisLoops;
                if ($loops > 0) {
                    $issueCell = Ansi::style(Theme::RED, $rowBg, true).Ansi::pad(sprintf(($p->httpLoops > 0 || $p->redisLoops > 0) ? 'Loop(%d)' : 'N+1(%d)', $loops), $issW);
                } elseif ($p->txHttpCount > 0) {
                    $issueCell = Ansi::style(Theme::RED, $rowBg, true).Ansi::pad('TX('.$p->txHttpCount.')', $issW);
                } elseif ($p->isHttp() && $p->httpStatus >= 500) {
                    $issueCell = Ansi::style(Theme::RED, $rowBg, true).Ansi::pad('ERR '.$p->httpStatus, $issW);
                } elseif ($p->sqlPlanIssues > 0) {
                    $planRgb = $p->sqlFullScans > 0 ? Theme::RED : Theme::AMBER;
                    $issueCell = Ansi::style($planRgb, $rowBg, true).Ansi::pad('Plan('.$p->sqlPlanIssues.')', $issW);
                } elseif ($p->isHttp() && $p->httpStatus >= 400) {
                    $issueCell = Ansi::style(Theme::AMBER, $rowBg, true).Ansi::pad('HTTP '.$p->httpStatus, $issW);
                } elseif ($p->hasSessionFinding) {
                    $issueCell = Ansi::style(Theme::AMBER, $rowBg, true).Ansi::pad('SESS', $issW);
                } elseif ($p->gcNs >= 5_000_000) {
                    $issueCell = Ansi::style(Theme::PURPLE, $rowBg, true).Ansi::pad('GC', $issW);
                } elseif ($p->totalHttp > 0) {
                    $issueCell = Ansi::style(Theme::HTTP, $rowBg).Ansi::pad('HTTP('.$p->totalHttp.')', $issW);
                } elseif ($p->totalRedis > 0) {
                    $issueCell = Ansi::style(Theme::AMBER, $rowBg).Ansi::pad('RDS('.$p->totalRedis.')', $issW);
                } else {
                    $issueCell = Ansi::style(Theme::GREEN, $rowBg).Ansi::pad('OK', $issW);
                }

                $wallColor = $p->wallNs >= 100_000_000 ? Theme::RED : ($p->wallNs >= 20_000_000 ? Theme::AMBER : Theme::TEXT_BRIGHT);
                $memStr = $compact ? self::compactBytes($p->peakMemBytes) : Format::bytes($p->peakMemBytes);

                $lines[] = $gutter.' '
                    .Ansi::style($sel ? Theme::TEXT : Theme::SUBTLE, $rowBg).Ansi::pad($timeStr, $timeW)
                    .($appW > 0 ? ' '.Ansi::style($sel ? Theme::TEXT_BRIGHT : Theme::TEAL, $rowBg).Ansi::pad(Format::truncate('' !== $p->app ? $p->app : '-', $appW), $appW) : '')
                    .' '.Ansi::style($statusColor, $rowBg, true).Ansi::pad(Format::truncate($status, $statW), $statW)
                    .' '.Ansi::style(Theme::BRAND, $rowBg, $sel).Ansi::pad(Format::truncate($method, $methW), $methW)
                    .' '.Ansi::style($sel ? Theme::TEXT_BRIGHT : Theme::TEXT, $rowBg, $sel).Ansi::pad(Format::truncate($endpoint, $uriW), $uriW)
                    .' '.Ansi::style($wallColor, $rowBg, $sel || $p->wallNs >= 20_000_000).sprintf('%'.$wallW.'s', Format::ns($p->wallNs))
                    .' '.Ansi::style(Theme::PURPLE, $rowBg).sprintf('%'.$memW.'s', $memStr)
                    .' '.Ansi::style($p->totalSql > 20 ? Theme::TEAL : ($sel ? Theme::TEXT : Theme::MUTED), $rowBg).sprintf('%'.$sqlW.'s', Format::count($p->totalSql))
                    .' '.$issueCell;
            }
        }

        $lines[] = UiBox::rule($cols);

        // Compact selected request preview
        $selProfile = $visible[$this->cursor] ?? null;
        $selSeq = null !== $selProfile ? ($this->seqByPath[$selProfile->sourcePath] ?? null) : null;
        $selRight = null !== $selProfile
            ? (null !== $selSeq ? '#'.$selSeq.' · ' : '').Format::ns($selProfile->wallNs)
            : null;
        $lines[] = UiBox::sectionHeader('Selected Request', $cols, $selRight);

        if (null !== $selProfile) {
            $extras = [
                'calls '.Format::count($selProfile->totalCalls),
                sprintf('sql %d (%s)', $selProfile->totalSql, Format::ns($selProfile->totalSqlNs)),
            ];
            if ($selProfile->totalHttp > 0) {
                $extras[] = 'http '.$selProfile->totalHttp;
            }
            if ($selProfile->totalRedis > 0) {
                $extras[] = sprintf('redis %d (%s)', $selProfile->totalRedis, Format::ns($selProfile->totalRedisNs));
            }
            if ($selProfile->sessionNs >= 10_000_000) {
                $extras[] = 'sess '.Format::ns($selProfile->sessionNs);
            }
            if ($selProfile->gcRuns > 0) {
                $extras[] = sprintf('gc %dx (%s)', $selProfile->gcRuns, Format::ns($selProfile->gcNs));
            }
            if ($selProfile->compileCount > 0) {
                $extras[] = 'cmp '.$selProfile->compileCount;
            }
            $metaLine = implode(' · ', $extras);
            $scriptMax = max(12, $cols - Format::strLen($metaLine) - 3);
            $lines[] = Ansi::style(Theme::TEXT_BRIGHT, Theme::BG, true).Format::truncate($selProfile->displayScript(), $scriptMax)
                .'   '.Ansi::style(Theme::MUTED, Theme::BG).$metaLine;

            if (null !== $selProfile->topFinding) {
                $lines[] = Ansi::style(Theme::BRAND, Theme::BG, true).'top finding  '
                    .Ansi::style(Theme::TEXT, Theme::BG).Format::truncate($selProfile->topFinding, max(10, $cols - 13));
            } else {
                $lines[] = Ansi::style(Theme::GREEN, Theme::BG).'no issues';
            }
        } else {
            $lines[] = Ansi::style(Theme::MUTED, Theme::BG).Format::truncate('Select a request and press enter to inspect.', $cols);
            $lines[] = '';
        }

        return $lines;
    }

    private function renderFooter(int $cols): string
    {
        $bg = Theme::BAR_BG;
        if (null !== $this->flashMessage) {
            return Ansi::fitAnsi(Ansi::style(Theme::TEXT_BRIGHT, $bg).' '.$this->flashMessage, $cols, $bg);
        }

        $items = [
            ['↑↓', 'select'],
            ['enter', 'inspect'],
            ['b', 'baseline'],
            ['d', 'diff'],
        ];
        if ([] !== $this->distinctApps()) {
            $items[] = ['a', null !== $this->appFilter ? 'app: '.$this->appFilter : 'app'];
        }
        if (null !== $this->onWebAction || null !== $this->webUiUrl) {
            $items[] = ['w', 'web'];
        }
        $items[] = ['c', 'clear'];
        $items[] = ['q', 'quit'];
        $sep = $cols < 92 ? '  ' : '   ';
        $line = Ansi::bgRgb($bg).' ';
        foreach ($items as [$key, $label]) {
            $line .= Ansi::style(Theme::TEXT_BRIGHT, $bg, true).$key
                .Ansi::style(Theme::MUTED, $bg).' '.$label.$sep;
        }

        return Ansi::fitAnsi($line, $cols, $bg);
    }

    private static function compactBytes(int $b): string
    {
        $abs = abs($b);
        $sign = $b < 0 ? '-' : '';
        if ($abs >= 1024 * 1024) {
            return sprintf('%s%.2fM', $sign, $abs / (1024 * 1024));
        }
        if ($abs >= 1024) {
            return sprintf('%s%.0fK', $sign, $abs / 1024);
        }

        return $sign.$abs.'B';
    }
}
