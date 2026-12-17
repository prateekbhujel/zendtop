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

    /** @var array<string, true> */
    private array $seenFiles = [];

    /** @var list<WatchEntry> Newest request first */
    public array $profiles = [];

    public int $cursor = 0;
    public int $scroll = 0;
    public ?WatchEntry $baseline = null;
    public ?string $flashMessage = null;

    public function __construct(
        private readonly TerminalDriver $driver,
        private readonly string $watchDir,
        private readonly string $modeTitle,
        private readonly string $targetLabel,
        private readonly string $emptyHint,
    ) {}

    public function run(): void
    {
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
                    if ($this->pollDirectory() > 0) {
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
                if ('inspect' === $action && isset($this->profiles[$this->cursor])) {
                    $profile = $this->loadFullProfile($this->profiles[$this->cursor]);
                    if (null !== $profile) {
                        $app = new App($this->driver);
                        $app->run($profile, null, AppState::TAB_OVERVIEW, false);
                        unset($profile);
                        $this->driver->setTitle('zendtop '.$this->modeTitle.' - '.$this->targetLabel);
                        $clearNext = true;
                    }
                } elseif ('diff' === $action && null !== $this->baseline && isset($this->profiles[$this->cursor])) {
                    $baseProfile = $this->loadFullProfile($this->baseline);
                    $selProfile = null !== $baseProfile ? $this->loadFullProfile($this->profiles[$this->cursor]) : null;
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
        if (!is_dir($this->watchDir)) {
            return 0;
        }

        $files = glob(rtrim($this->watchDir, '/\\').'/*.ztp') ?: [];
        sort($files);

        $unseen = [];
        foreach ($files as $file) {
            if (!isset($this->seenFiles[$file])) {
                $unseen[] = $file;
            }
        }
        if ([] === $unseen) {
            return 0;
        }

        // If a directory already has hundreds/thousands of .ztp files, skip older ones
        // beyond MAX_ENTRIES without opening or parsing them.
        if (\count($unseen) > self::MAX_ENTRIES) {
            $skipCount = \count($unseen) - self::MAX_ENTRIES;
            for ($i = 0; $i < $skipCount; $i++) {
                $this->seenFiles[$unseen[$i]] = true;
            }
            $unseen = \array_slice($unseen, $skipCount);
        }

        $added = 0;
        foreach ($unseen as $file) {
            $this->seenFiles[$file] = true;
            try {
                $profile = ProfileLoader::loadFile($file);
                $entry = WatchEntry::fromProfile($profile);
                unset($profile);

                array_unshift($this->profiles, $entry);
                if ($this->cursor > 0) {
                    $this->cursor++;
                }
                $added++;
            } catch (\Throwable) {
                // Skip unreadable or incomplete files
            }
        }

        if (\count($this->profiles) > self::MAX_ENTRIES) {
            $this->profiles = \array_slice($this->profiles, 0, self::MAX_ENTRIES);
        }

        return $added;
    }

    public function loadFullProfile(WatchEntry $entry): ?Profile
    {
        try {
            return ProfileLoader::loadFile($entry->sourcePath);
        } catch (\Throwable $e) {
            $this->flashMessage = 'Unable to open profile on disk: '.$e->getMessage();

            return null;
        }
    }

    public function handleKey(string $key): string
    {
        $this->flashMessage = null;

        if ('q' === $key || "\x03" === $key) {
            return 'quit';
        }
        if ('down' === $key || 'j' === $key) {
            if ($this->cursor + 1 < \count($this->profiles)) {
                $this->cursor++;
            }
        } elseif ('up' === $key || 'k' === $key) {
            $this->cursor = max(0, $this->cursor - 1);
        } elseif ('pagedown' === $key) {
            $this->cursor = min(max(0, \count($this->profiles) - 1), $this->cursor + 8);
        } elseif ('pageup' === $key) {
            $this->cursor = max(0, $this->cursor - 8);
        } elseif ('home' === $key) {
            $this->cursor = 0;
            $this->scroll = 0;
        } elseif ('end' === $key) {
            $this->cursor = max(0, \count($this->profiles) - 1);
        } elseif ('enter' === $key) {
            if (isset($this->profiles[$this->cursor])) {
                return 'inspect';
            }
        } elseif ('b' === $key) {
            if (isset($this->profiles[$this->cursor])) {
                $this->baseline = $this->profiles[$this->cursor];
                $this->flashMessage = 'Marked baseline: '.$this->baseline->displayScript().' ('.Format::ns($this->baseline->wallNs).') - select another request and press d to diff';
            }
        } elseif ('d' === $key) {
            if (null === $this->baseline) {
                $this->flashMessage = 'Press b on a request first to mark a baseline, then press d on another request to diff.';
            } elseif (isset($this->profiles[$this->cursor])) {
                return 'diff';
            }
        } elseif ('c' === $key) {
            $this->profiles = [];
            $this->cursor = 0;
            $this->scroll = 0;
            $this->baseline = null;
            $this->flashMessage = 'Cleared request history.';
        }

        return 'stay';
    }

    public function renderFrame(int $cols, int $rows, bool $clearScreen = false): string
    {
        $cols = max(1, $cols);
        $rows = max(1, $rows);

        $out = "\e[?2026h".($clearScreen ? "\e[2J" : '')."\e[H".Ansi::style(Theme::TEXT, Theme::BG);
        if ($cols < 80 || $rows < 22) {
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
            $out .= "\e[{$rowNum};1H".$line."\e[K";
        }

        return $out."\e[J".Ansi::RESET."\e[?2026l";
    }

    private function renderTopBar(int $cols): string
    {
        $bg = Theme::BAR_BG;
        $left = Ansi::style(Theme::BRAND, $bg, true).' ◆ zendtop '.$this->modeTitle.' '
            .Ansi::style(Theme::BORDER, $bg).'│ '
            .Ansi::style(Theme::GREEN, $bg, true).'● Live '
            .Ansi::style(Theme::TEXT_BRIGHT, $bg).$this->targetLabel.' ';

        $right = Ansi::style(Theme::MUTED, $bg).sprintf('%d captured · PHP %s · %s ', \count($this->profiles), PHP_VERSION, $this->driver->backendName());
        $gap = max(1, $cols - Ansi::visibleLen($left) - Ansi::visibleLen($right));

        return Ansi::fitAnsi($left.Ansi::bgRgb($bg).str_repeat(' ', $gap).$right, $cols, $bg);
    }

    /** @return list<string> */
    private function renderBody(int $cols, int $height): array
    {
        $count = \count($this->profiles);
        $slowest = 0;
        $maxMem = 0;
        $totalN1Reqs = 0;
        $sumWall = 0;
        foreach ($this->profiles as $p) {
            $sumWall += $p->wallNs;
            if ($p->wallNs > $slowest) {
                $slowest = $p->wallNs;
            }
            if ($p->peakMemBytes > $maxMem) {
                $maxMem = $p->peakMemBytes;
            }
            if ($p->nPlusOneCount > 0) {
                $totalN1Reqs++;
            }
        }
        $avgWall = $count > 0 ? intdiv($sumWall, $count) : 0;

        // 1. Top 4 KPI cards (height 4)
        $cw = UiBox::splitWidths($cols, 4, 1);
        $cards = [
            $this->kpiCard('Requests', Format::count($count), $count > 0 ? 'Newest at top · live stream' : 'Waiting for traffic...', Theme::ACCENT, $cw[0]),
            $this->kpiCard('Slowest / Avg', $count > 0 ? Format::ns($slowest) : '—', $count > 0 ? 'Avg '.Format::ns($avgWall) : 'No requests yet', $slowest >= 50_000_000 ? Theme::AMBER : Theme::TEXT_BRIGHT, $cw[1]),
            $this->kpiCard('Max Peak RAM', $count > 0 ? Format::bytes($maxMem) : '—', 'Highest Zend heap peak', Theme::PURPLE, $cw[2]),
            $this->kpiCard('N+1 Alerts', $totalN1Reqs > 0 ? sprintf('%d %s', $totalN1Reqs, 1 === $totalN1Reqs ? 'request' : 'requests') : '0 alerts', $totalN1Reqs > 0 ? 'Press Enter to inspect SQL' : 'Clean so far', $totalN1Reqs > 0 ? Theme::RED : Theme::GREEN, $cw[3], $totalN1Reqs > 0 ? [95, 42, 48] : Theme::BORDER),
        ];
        $lines = UiBox::hstack($cards, 1);

        // 2. Main Live Requests Table + Bottom Selected Preview
        $previewH = 5;
        $tableH = max(6, $height - 4 - $previewH);
        $listH = max(2, $tableH - 3);
        $innerW = $cols - 2;

        $this->cursor = $count > 0 ? max(0, min($this->cursor, $count - 1)) : 0;
        $this->scroll = max(0, min($this->scroll, max(0, $count - $listH)));
        if ($this->cursor < $this->scroll) {
            $this->scroll = $this->cursor;
        } elseif ($this->cursor >= $this->scroll + $listH) {
            $this->scroll = $this->cursor - $listH + 1;
        }

        $uriW = max(18, $innerW - 2 - 9 - 7 - 7 - 10 - 10 - 8 - 11 - 7);
        $tableRows = [];
        $tableRows[] = Ansi::style(Theme::MUTED, Theme::BG, true)
            .'  '.Ansi::pad('Time', 9)
            .' '.Ansi::pad('Status', 6)
            .' '.Ansi::pad('Method', 6)
            .' '.Ansi::pad('Endpoint / Script', $uriW)
            .' '.sprintf('%10s', 'Wall')
            .' '.sprintf('%10s', 'Peak RAM')
            .' '.sprintf('%8s', 'SQL')
            .' '.Ansi::pad('Issues', 11);

        if (0 === $count) {
            $tableRows[] = '';
            $tableRows[] = '  '.Ansi::style(Theme::TEXT_BRIGHT, Theme::BG, true).'Listening for PHP requests...';
            $tableRows[] = '';
            foreach (explode("\n", $this->emptyHint) as $hintLine) {
                $tableRows[] = '  '.Ansi::style(Theme::MUTED, Theme::BG).$hintLine;
            }
        } else {
            for ($i = 0; $i < $listH; $i++) {
                $idx = $this->scroll + $i;
                if (!isset($this->profiles[$idx])) {
                    $tableRows[] = '';
                    continue;
                }
                $p = $this->profiles[$idx];
                $sel = ($idx === $this->cursor);
                $isBase = ($this->baseline === $p);
                $rowBg = $sel ? Theme::SELECT_BG : Theme::BG;
                $gutter = $sel ? Ansi::style(Theme::ACCENT, $rowBg, true).'┃' : ($isBase ? Ansi::style(Theme::AMBER, $rowBg, true).'B' : Ansi::bgRgb($rowBg).' ');

                $timeStr = $p->startedAt > 0 ? date('H:i:s', $p->startedAt) : '--:--:--';
                $status = $p->isHttp() ? (string) ($p->httpStatus ?: 200) : 'CLI';
                $statusColor = match (true) {
                    $p->httpStatus >= 500 => Theme::RED,
                    $p->httpStatus >= 400 => Theme::AMBER,
                    $p->isHttp() => Theme::GREEN,
                    default => Theme::MUTED,
                };
                $method = $p->isHttp() ? $p->httpMethod : 'CLI';
                $endpoint = $p->isHttp() ? $p->httpUri : $p->displayScript();

                $n1 = $p->nPlusOneCount;
                $issueCell = $n1 > 0
                    ? Ansi::style(Theme::PILL_RED_FG, Theme::PILL_RED_BG, true).sprintf(' N+1 (%d) ', $n1).Ansi::bgRgb($rowBg)
                    : Ansi::style(Theme::PILL_GREEN_FG, Theme::PILL_GREEN_BG, true).'   OK    '.Ansi::bgRgb($rowBg);

                $wallColor = $p->wallNs >= 100_000_000 ? Theme::RED : ($p->wallNs >= 20_000_000 ? Theme::AMBER : Theme::TEXT_BRIGHT);

                $tableRows[] = $gutter.' '
                    .Ansi::style(Theme::MUTED, $rowBg).Ansi::pad($timeStr, 9)
                    .' '.Ansi::style($statusColor, $rowBg, true).Ansi::pad($status, 6)
                    .' '.Ansi::style(Theme::ACCENT, $rowBg, $sel).Ansi::pad(Format::truncate($method, 6), 6)
                    .' '.Ansi::style($sel ? Theme::TEXT_BRIGHT : Theme::TEXT, $rowBg, $sel).Ansi::pad(Format::truncate($endpoint, $uriW), $uriW)
                    .' '.Ansi::style($wallColor, $rowBg, $sel || $p->wallNs >= 20_000_000).sprintf('%10s', Format::ns($p->wallNs))
                    .' '.Ansi::style(Theme::PURPLE, $rowBg).sprintf('%10s', Format::bytes($p->peakMemBytes))
                    .' '.Ansi::style($p->totalSql > 20 ? Theme::TEAL : Theme::MUTED, $rowBg).sprintf('%8s', Format::count($p->totalSql))
                    .' '.$issueCell;
            }
        }

        $rightTag = null !== $this->baseline
            ? 'Baseline: '.Format::truncate($this->baseline->displayScript(), 24)
            : 'Enter to inspect';

        $lines = array_merge($lines, UiBox::render('Live Requests', $tableRows, $cols, $tableH, Theme::BORDER_ACTIVE, $rightTag));

        // 3. Bottom Selected Request Preview (height 5)
        $selProfile = $this->profiles[$this->cursor] ?? null;
        $previewRows = [];
        if (null !== $selProfile) {
            $previewRows[] = ' '.Ansi::style(Theme::TEXT_BRIGHT, Theme::BG, true).Format::truncate($selProfile->displayScript(), $innerW - 32)
                .'  '.Ansi::style(Theme::MUTED, Theme::BG).sprintf('Calls: %s · SQL: %d (%s)', Format::count($selProfile->totalCalls), $selProfile->totalSql, Format::ns($selProfile->totalSqlNs));
            if (null !== $selProfile->topFinding) {
                $previewRows[] = ' '.Ansi::style(Theme::AMBER, Theme::BG, true).'Top finding: '
                    .Ansi::style(Theme::TEXT, Theme::BG).Format::truncate($selProfile->topFinding, $innerW - 16);
            } else {
                $previewRows[] = ' '.Ansi::style(Theme::GREEN, Theme::BG).'No N+1 queries or major spikes detected in this request.';
            }
            $previewRows[] = ' '.Ansi::style(Theme::MUTED, Theme::BG).'Press Enter for full Overview / Flamegraph / SQL / Source · Press b to mark baseline, d to diff.';
        } else {
            $previewRows[] = ' '.Ansi::style(Theme::MUTED, Theme::BG).'Select any incoming request to inspect its flamegraph, SQL N+1s, and highlighted PHP source.';
        }

        return array_merge($lines, UiBox::render('Selected Request', $previewRows, $cols, $previewH));
    }

    private function renderFooter(int $cols): string
    {
        $bg = Theme::BAR_BG;
        if (null !== $this->flashMessage) {
            return Ansi::fitAnsi(Ansi::style(Theme::GREEN, $bg, true).' ✓ '.Ansi::style(Theme::TEXT_BRIGHT, $bg).$this->flashMessage, $cols, $bg);
        }

        $items = [
            ['↑↓', 'Select'],
            ['Enter', 'Inspect'],
            ['b', 'Baseline'],
            ['d', 'Diff'],
            ['c', 'Clear'],
            ['q', 'Quit'],
        ];
        $line = Ansi::bgRgb($bg).' ';
        foreach ($items as [$key, $label]) {
            $line .= Ansi::style(Theme::TEXT_BRIGHT, Theme::SELECT_BG, true).' '.$key.' '
                .Ansi::style(Theme::MUTED, $bg).' '.$label.'  ';
        }

        return Ansi::fitAnsi($line, $cols, $bg);
    }

    /**
     * @param array{0: int, 1: int, 2: int} $valueRgb
     * @param array{0: int, 1: int, 2: int} $borderRgb
     * @return list<string>
     */
    private function kpiCard(string $label, string $value, string $sub, array $valueRgb, int $width, array $borderRgb = Theme::BORDER): array
    {
        $inner = max(4, $width - 2);
        $rows = [
            ' '.Ansi::style($valueRgb, Theme::BG, true).Format::truncate($value, $inner - 1),
            ' '.Ansi::style(Theme::MUTED, Theme::BG).Format::truncate($sub, $inner - 1),
        ];

        return UiBox::render($label, $rows, $width, 4, $borderRgb);
    }
}
