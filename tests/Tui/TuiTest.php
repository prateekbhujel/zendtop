<?php

declare(strict_types=1);

namespace ZendTop\Tests\Tui;

use ZendTop\Profile\ProfileDiff;
use ZendTop\Terminal\WindowsTerminalDriver;
use ZendTop\Tests\TestCase;
use ZendTop\Tui\Ansi;
use ZendTop\Tui\App;
use ZendTop\Tui\AppState;
use ZendTop\Tui\DashboardRenderer;
use ZendTop\Tui\FlamegraphLayout;
use ZendTop\Tui\WatchApp;

final class TuiTest extends TestCase
{
    public function testFlamegraphLayoutDashboardTabsAndKeyNavigation(): void
    {
        $demo = self::demoProfiles();
        $slow = $demo['slow'];
        $diff = ProfileDiff::compare($slow, $demo['fast']);

        $layout = FlamegraphLayout::build($slow->roots, 'time', 120, 14);
        $this->assertTrue([] !== $layout && isset($layout[0][0]));

        $state = new AppState($slow, $diff, 'ext-terminal');
        foreach ([AppState::TAB_OVERVIEW, AppState::TAB_FLAME, AppState::TAB_SQL, AppState::TAB_DIFF] as $tab) {
            $state->tab = $tab;
            $frame = DashboardRenderer::renderFrame($state, 128, 32);
            $this->assertStringContainsString('zendtop', $frame);
            $this->assertGreaterThan(500, \strlen($frame));
        }

        $app = new App(self::dummyDriver());
        $state->tab = AppState::TAB_OVERVIEW;
        $state->overviewCursor = 0;

        $this->assertTrue($app->handleKey($state, 's', 128, 32));
        $this->assertSame('incl_ns', $state->sortBy);

        $this->assertTrue($app->handleKey($state, 'v', 128, 32));
        $this->assertTrue($state->hideVendor);
        $this->assertTrue($app->handleKey($state, 'v', 128, 32));
        $this->assertFalse($state->hideVendor);

        $this->assertTrue($app->handleKey($state, 'enter', 128, 32));
        $this->assertSame(AppState::TAB_SQL, $state->tab);

        $state->tab = AppState::TAB_FLAME;
        $this->assertTrue($app->handleKey($state, 'enter', 128, 32));
        $this->assertCount(1, $state->zoomStack);
        $this->assertTrue($app->handleKey($state, 'm', 128, 32));
        $this->assertSame('memory', $state->metricMode);
        $this->assertFalse($app->handleKey($state, 'q', 128, 32));

        $state->tab = AppState::TAB_OVERVIEW;
        $state->overviewCursor = 10;
        $state->overviewFuncScroll = 10;
        $app->handleKey($state, '/', 120, 36);
        $app->handleKey($state, 'o', 120, 36);
        $this->assertSame(0, $state->overviewCursor);
        $this->assertSame(0, $state->overviewFuncScroll);
        $app->handleKey($state, 'escape', 120, 36);
        $app->handleKey($state, 'backtab', 120, 36);
        $this->assertSame(AppState::TAB_DIFF, $state->tab);
    }

    public function testSmallTerminalSynchronizedOutputAndStrict80x22Fit(): void
    {
        $demo = self::demoProfiles();
        $state = new AppState($demo['slow'], ProfileDiff::compare($demo['slow'], $demo['fast']), 'ext-terminal');

        $tooSmall = DashboardRenderer::renderFrame($state, 65, 18);
        $this->assertStringContainsString('terminal too small (65x18)', $tooSmall);
        $this->assertStringContainsString("\e[?2026h", $tooSmall);
        $this->assertStringContainsString("\e[?2026l", $tooSmall);
        $this->assertStringContainsString("\e[J", $tooSmall);

        foreach ([AppState::TAB_OVERVIEW, AppState::TAB_FLAME, AppState::TAB_SQL, AppState::TAB_DIFF] as $tab) {
            $state->tab = $tab;
            $f80 = DashboardRenderer::renderFrame($state, 80, 22);
            preg_match_all('/\e\[(\d+);1H([^\e]*(?:\e\[[^HJK]*)*)\e\[K/', $f80, $rowsMatch, \PREG_SET_ORDER);
            $this->assertLessThan(23, \count($rowsMatch), "Tab {$tab} exceeded 22 rows");
            foreach ($rowsMatch as $rm) {
                $this->assertLessThan(81, Ansi::visibleLen($rm[2]), "Tab {$tab} row {$rm[1]} exceeded 80 cols");
            }
        }
    }

    public function testColor256FallbackAnd80x24VisibilityAcrossAllScreens(): void
    {
        $demo = self::demoProfiles();
        $state = new AppState($demo['slow'], ProfileDiff::compare($demo['slow'], $demo['fast']), 'ext-terminal');

        Ansi::setTrueColor(false);
        $state->tab = AppState::TAB_OVERVIEW;
        $frame256 = DashboardRenderer::renderFrame($state, 120, 34);
        Ansi::setTrueColor(true);

        $this->assertStringContainsString("\e[38;5;", $frame256);
        $this->assertStringContainsString("\e[48;5;", $frame256);
        $this->assertStringNotContainsString('38;2;', $frame256);
        $this->assertStringNotContainsString('48;2;', $frame256);

        $bulkDir = $this->tmpDir().'/bulk-watch';
        mkdir($bulkDir, 0777, true);
        $sampleBytes = (string) file_get_contents($demo['slowFile']);
        for ($i = 0; $i < 600; $i++) {
            file_put_contents(sprintf('%s/%04d-req.ztp', $bulkDir, $i), $sampleBytes);
        }
        $memBefore = memory_get_usage(false);
        $bulkWatch = new WatchApp(self::dummyDriver(), $bulkDir, 'watch', $bulkDir, 'hint');
        $added = $bulkWatch->pollDirectory();
        $memDeltaMb = (memory_get_usage(false) - $memBefore) / (1024 * 1024);
        $inspected = $bulkWatch->loadFullProfile($bulkWatch->profiles[0]);

        $this->assertSame(200, $added);
        $this->assertCount(200, $bulkWatch->profiles);
        $this->assertLessThan(20.0, $memDeltaMb);
        $this->assertNotNull($inspected);
        $this->assertGreaterThan(0, $inspected->totalSql);

        $state->tab = AppState::TAB_OVERVIEW;
        $state->overviewCursor = 0;
        $ov80 = Ansi::strip(DashboardRenderer::renderFrame($state, 80, 24));
        $state->tab = AppState::TAB_FLAME;
        $fl80 = Ansi::strip(DashboardRenderer::renderFrame($state, 80, 24));
        $state->tab = AppState::TAB_SQL;
        $sq80 = Ansi::strip(DashboardRenderer::renderFrame($state, 80, 24));
        $state->tab = AppState::TAB_DIFF;
        $df80 = Ansi::strip(DashboardRenderer::renderFrame($state, 80, 24));
        $wa80 = Ansi::strip($bulkWatch->renderFrame(80, 24));

        $this->assertStringContainsString('Executed 300x', $ov80);
        $this->assertStringContainsString('Quit', $ov80);
        $this->assertStringContainsString('Quit', $fl80);
        $this->assertStringContainsString('N+1 loop:', $sq80);
        $this->assertStringContainsString('Quit', $sq80);
        $this->assertStringContainsString('Alloc Δ', $df80);
        $this->assertStringContainsString('Quit', $df80);
        $this->assertStringContainsString('Issues', $wa80);
        $this->assertStringContainsString('N+1(2)', $wa80);
        $this->assertStringContainsString('Quit', $wa80);
    }

    public function testWatchAppPrunesDeletedSeenFiles(): void
    {
        $demo = self::demoProfiles();
        $rotDir = $this->tmpDir().'/rot-watch';
        mkdir($rotDir, 0700, true);
        $sampleBytes = (string) file_get_contents($demo['slowFile']);
        file_put_contents($rotDir.'/001.ztp', $sampleBytes);
        file_put_contents($rotDir.'/002.ztp', $sampleBytes);

        $watch = new WatchApp(self::dummyDriver(), $rotDir, 'watch', $rotDir, 'hint');
        $watch->pollDirectory();
        unlink($rotDir.'/001.ztp');
        $watch->pollDirectory();

        $seenProp = new \ReflectionProperty(WatchApp::class, 'seenFiles');
        /** @var array<string, true> $seen */
        $seen = $seenProp->getValue($watch);
        $this->assertCount(1, $seen);
        $this->assertFalse(isset($seen[$rotDir.'/001.ztp']));
    }

    public function testWindowsModeConSizeParsingAndScrollbackClamp(): void
    {
        $normal = WindowsTerminalDriver::parseModeConSize("Status for device CON:\n    Lines:          40\n    Columns:        140\n");
        $this->assertSame(['cols' => 140, 'rows' => 40], $normal);

        $clamped = WindowsTerminalDriver::parseModeConSize("Lines: 9001\nColumns: 120\n");
        $this->assertSame(['cols' => 120, 'rows' => 30], $clamped);
    }
}
