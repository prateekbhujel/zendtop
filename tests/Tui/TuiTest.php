<?php

declare(strict_types=1);

namespace ZendTop\Tests\Tui;

use ZendTop\Profile\Profile;
use ZendTop\Profile\ProfileDiff;
use ZendTop\Profile\ProfileLoader;
use ZendTop\Terminal\WindowsTerminalDriver;
use ZendTop\Tests\TestCase;
use ZendTop\Tui\Ansi;
use ZendTop\Tui\App;
use ZendTop\Tui\AppState;
use ZendTop\Tui\DashboardRenderer;
use ZendTop\Tui\FlamegraphLayout;
use ZendTop\Tui\Theme;
use ZendTop\Tui\WatchApp;
use ZendTop\Tui\WatchEntry;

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
            $this->assertStringContainsString('zendtop', Ansi::strip($frame));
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

        $app = new App(self::dummyDriver());
        $app->handleKey($state, 'end', 65, 18);
        $app->handleKey($state, 'down', 65, 18);
        $this->assertSame(0, $state->diffCursor);
        $this->assertFalse($app->handleKey($state, 'q', 65, 18));

        foreach ([AppState::TAB_OVERVIEW, AppState::TAB_FLAME, AppState::TAB_SQL, AppState::TAB_DIFF] as $tab) {
            $state->tab = $tab;
            $f80 = DashboardRenderer::renderFrame($state, 80, 22);
            preg_match_all('/\e\[(\d+);1H(.*?)\e\[K/s', $f80, $rowsMatch, \PREG_SET_ORDER);
            $this->assertSame(22, \count($rowsMatch), "Tab {$tab} did not render 22 rows");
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
        $frame256Overview = DashboardRenderer::renderFrame($state, 120, 34);
        $state->tab = AppState::TAB_FLAME;
        $frame256Flame = DashboardRenderer::renderFrame($state, 120, 34);
        Ansi::setTrueColor(true);

        // Overview respects the user's terminal background (no solid background fills) while Flame bars use 256-color fills.
        $this->assertStringContainsString('38;5;', $frame256Overview);
        $this->assertStringNotContainsString('48;5;', $frame256Overview);
        $this->assertStringNotContainsString('38;2;', $frame256Overview);
        $this->assertStringNotContainsString('48;2;', $frame256Overview);
        $this->assertStringContainsString('38;5;', $frame256Flame);
        $this->assertStringContainsString('48;5;', $frame256Flame);
        $this->assertStringNotContainsString('38;2;', $frame256Flame);
        $this->assertStringNotContainsString('48;2;', $frame256Flame);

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

        $this->assertStringContainsString('300x', $ov80);
        $this->assertStringContainsString('quit', $ov80);
        $this->assertStringContainsString('quit', $fl80);
        $this->assertStringContainsString('N+1 loop', $sq80);
        $this->assertStringContainsString('quit', $sq80);
        $this->assertStringContainsString('Alloc Δ', $df80);
        $this->assertStringContainsString('quit', $df80);
        $this->assertStringContainsString('Issues', $wa80);
        $this->assertStringContainsString('N+1(2)', $wa80);
        $this->assertStringContainsString('quit', $wa80);
    }

    public function testCompactOverviewKeepsUnitsOnLargeSignedValues(): void
    {
        $p = ProfileLoader::fromJson(json_encode([
            'version' => 1,
            'meta' => ['sql_dropped' => 2, 'http_dropped' => 3],
            'funcs' => [
                ['id' => 1, 'name' => 'fill', 'calls' => 101000, 'self_net_alloc' => 110 * 1024 ** 2],
                ['id' => 2, 'name' => 'clear', 'calls' => 1000000000, 'self_net_alloc' => -(1024 ** 3)],
            ],
        ], \JSON_THROW_ON_ERROR));
        $state = new AppState($p, null, 'test');
        $state->sortBy = 'self_net';
        $frame = Ansi::strip(DashboardRenderer::renderFrame($state, 80, 22));
        foreach (['101.0k', '+110.0M', '-1.0G', '1.0B', '5 dropped'] as $text) {
            $this->assertStringContainsString($text, $frame);
        }
    }

    public function testSelfNetSortAndHttpDiagnosticJumpToIoTab(): void
    {
        $httpEvents = [];
        for ($i = 1; $i <= 4; $i++) {
            $httpEvents[] = new \ZendTop\Profile\HttpEvent(
                url: 'https://api.example.com/v1/orders/'.$i,
                ns: 2_000_000,
                alloc: 1024,
                caller: 'OrderSync::fetch',
                file: __FILE__,
                line: __LINE__,
                startNs: $i * 2_000_000,
            );
        }
        $sqlEvents = [
            new \ZendTop\Profile\SqlEvent(
                sql: 'SELECT id FROM orders WHERE id = 1',
                ns: 500_000,
                alloc: 256,
                caller: 'OrderSync::fetch',
                file: __FILE__,
                line: __LINE__,
                startNs: 100_000,
            ),
        ];
        $fn = new \ZendTop\Profile\FunctionStat(1, 'OrderSync::fetch', __FILE__, __LINE__, false, 1, 1_000_000, 9_500_000, 1_048_576, 1_048_576, 786_432, 786_432);
        $node = new \ZendTop\Profile\CallNode(0, -1, 1, $fn, 1, 1_000_000, 9_500_000, 1_048_576, 1_048_576, 786_432, 786_432);

        $profile = new \ZendTop\Profile\Profile(
            sourcePath: '/tmp/http-test.ztp',
            phpVersion: PHP_VERSION,
            sapi: 'cli',
            script: '/app/sync.php',
            startedAt: time(),
            wallNs: 12_000_000,
            peakMemBytes: 4_194_304,
            totalCalls: 40,
            totalSql: 1,
            totalSqlNs: 500_000,
            sqlDropped: 0,
            funcs: [1 => $fn],
            nodes: [0 => $node],
            roots: [$node],
            sqlEvents: $sqlEvents,
            cpuNs: 3_000_000,
            gcRuns: 2,
            gcCollected: 120,
            gcNs: 1_500_000,
            gcFreedBytes: 262_144,
            compileCount: 12,
            compileNs: 800_000,
            totalHttp: 4,
            totalHttpNs: 8_000_000,
            httpDropped: 0,
            httpEvents: $httpEvents,
        );

        $state = new AppState($profile);
        $app = new App(self::dummyDriver());

        // Cycle sort until self_net and verify Net column renders
        while ('self_net' !== $state->sortBy) {
            $app->handleKey($state, 's', 120, 32);
        }
        $ov = Ansi::strip(DashboardRenderer::renderFrame($state, 120, 32));
        $this->assertStringContainsString('Net Mem', $ov);
        $this->assertStringContainsString('http 8.00ms (4)', $ov);
        $this->assertStringContainsString('gc 1.50ms (2)', $ov);
        $this->assertStringContainsString('cmp 800.0us (12)', $ov);
        $this->assertStringContainsString('1-3 tabs', $ov);

        // Diagnostic 0 is the HTTP N+1 loop -> Enter jumps to Tab 3 pointing at index 1 (after 1 SQL group)
        $state->overviewCursor = 0;
        $app->handleKey($state, 'enter', 120, 32);
        $this->assertSame(AppState::TAB_SQL, $state->tab);
        $this->assertSame(1, $state->sqlCursor);

        $ioFrame = Ansi::strip(DashboardRenderer::renderFrame($state, 120, 32));
        $this->assertStringContainsString('HTTP Details', $ioFrame);
        $this->assertStringContainsString('LOOP', $ioFrame);
        $this->assertStringContainsString('https://api.example.com/v1/orders/{id}', $ioFrame);
        $state->searchQuery = 'missing';
        $filtered = Ansi::strip(DashboardRenderer::renderFrame($state, 80, 22));
        $this->assertStringContainsString('No matches.', $filtered);
        $this->assertStringNotContainsString('No SQL or HTTP calls captured.', $filtered);
    }

    public function testAllFindingsAreVisibleAndGcOpensInTimeModeAfterMemory(): void
    {
        $sql = [];
        foreach (['customers', 'orders', 'products'] as $table) {
            $sql[] = ['sql' => "SELECT id FROM $table", 'ns' => 11_000_000];
        }
        $profile = ProfileLoader::fromJson(json_encode([
            'version' => 1,
            'meta' => ['wall_ns' => 100_000_000, 'gc_runs' => 3, 'gc_ns' => 5_000_000, 'compile_count' => 12, 'compile_ns' => 8_000_000],
            'funcs' => [
                ['id' => 1, 'name' => 'reserveStock', 'self_alloc' => 1_000_000],
                ['id' => 2, 'name' => '{gc}', 'internal' => true],
            ],
            'nodes' => [
                ['id' => 0, 'parent' => -1, 'func' => 1, 'incl_alloc' => 1_000_000, 'incl_ns' => 100_000_000],
                ['id' => 1, 'parent' => 0, 'func' => 2, 'incl_ns' => 5_000_000],
            ],
            'sql' => $sql,
            'http' => array_fill(0, 3, ['url' => 'https://example.org/orders/1', 'ns' => 500_000]),
        ], \JSON_THROW_ON_ERROR));
        $app = new App(self::dummyDriver());
        $state = new AppState($profile);
        $state->overviewCursor = 6;
        $frame = Ansi::strip(DashboardRenderer::renderFrame($state, 80, 22));
        $this->assertStringContainsString('▌ MEM  reserveStock', $frame);
        $app->handleKey($state, 'enter', 80, 22);
        $this->assertSame('memory', $state->metricMode);
        foreach (['1', 'up', 'up', 'enter'] as $key) {
            $app->handleKey($state, $key, 80, 22);
        }
        $this->assertSame('time', $state->metricMode);
        $this->assertStringContainsString('{gc} 100%', Ansi::strip(DashboardRenderer::renderFrame($state, 80, 22)));
    }

    public function testFlameKeyboardReachesLastVisibleFrame(): void
    {
        $data = ['version' => 1];
        for ($i = 0; $i < 24; $i++) {
            $data['funcs'][] = ['id' => $i, 'name' => "depth$i"];
            $data['nodes'][] = ['id' => $i, 'parent' => $i - 1, 'func' => $i, 'incl_ns' => 1000];
        }
        $state = new AppState(ProfileLoader::fromJson(json_encode($data, \JSON_THROW_ON_ERROR)), initialTab: AppState::TAB_FLAME);
        $app = new App(self::dummyDriver());
        foreach ([[80, 22], [120, 32]] as [$cols, $rows]) {
            $depth = \count(DashboardRenderer::flameLayout($state, $cols, $rows));
            for ($i = 0; $i < $depth; $i++) {
                $app->handleKey($state, 'down', $cols, $rows);
            }
            $frame = Ansi::strip(DashboardRenderer::renderFrame($state, $cols, $rows));
            $this->assertSame($depth, preg_match_all('/ depth\d+ 100% /', $frame));
            $this->assertStringContainsString('▸ depth'.($depth - 1), $frame);
        }
    }

    public function testDiffKeepsRawCallsWhenTracingChanges(): void
    {
        $before = ProfileLoader::fromJson('{"version":1,"meta":{"total_calls":13,"internals_mode":"default"}}');
        $after = ProfileLoader::fromJson('{"version":1,"meta":{"total_calls":37,"internals_mode":"custom","extra_internals":["ob_*"]}}');
        $state = new AppState($after, ProfileDiff::compare($before, $after));
        $frame = Ansi::strip(DashboardRenderer::renderFrame($state, 80, 22));
        $this->assertStringContainsString('Tracing settings differ', $frame);
        $this->assertMatchesRegularExpression('/Calls +13 .*? 37 .*?n\/a/', $frame);
        $this->assertStringNotContainsString('+184.6%', $frame);

        $state = new AppState($before, ProfileDiff::compare($before, $before));
        $frame = Ansi::strip(DashboardRenderer::renderFrame($state, 80, 22));
        $this->assertStringNotContainsString('Tracing settings differ', $frame);
        $this->assertMatchesRegularExpression('/Calls +13 .*? 13 .*?0\.0%/', $frame);
    }

    public function testActiveTabAndTimingBarsKeepTheirWidthWithoutFillingTheBackground(): void
    {
        $profile = ProfileLoader::fromJson('{"version":1,"meta":{"wall_ns":1000000}}');
        $state = new AppState($profile);
        try {
            foreach ([true, false] as $trueColor) {
                Ansi::setTrueColor($trueColor);
                foreach ([AppState::TAB_OVERVIEW => '1 Overview', AppState::TAB_SQL => '3 SQL'] as $tab => $label) {
                    $state->tab = $tab;
                    $frame = DashboardRenderer::renderFrame($state, 80, 22);
                    $this->assertSame(1, substr_count($frame, "\e[4m"));
                    $this->assertStringContainsString(Ansi::style(Theme::CRIMSON, null, true)."▸ \e[4m".$label.Ansi::RESET, $frame);
                    $this->assertStringNotContainsString('48;2;', $frame);
                    $this->assertStringNotContainsString('48;5;', $frame);
                }
                $bar = Ansi::slimBar(0.4, 5, Theme::CRIMSON);
                $this->assertSame('▓▓╱╱╱', Ansi::strip($bar));
                $this->assertSame(5, Ansi::visibleLen($bar));
            }
        } finally {
            Ansi::setTrueColor(true);
        }
    }

    public function testCompactDiffSeparatesExecutionFromCompileTime(): void
    {
        $before = ProfileLoader::fromJson('{"version":1,"meta":{"wall_ns":12000000,"compile_count":2,"compile_ns":9000000}}');
        $after = ProfileLoader::fromJson('{"version":1,"meta":{"wall_ns":5000000,"compile_count":1,"compile_ns":1000000}}');
        $legacy = ProfileLoader::fromJson('{"version":1,"meta":{"wall_ns":8000000,"internals_mode":"all"}}');
        $merged = ProfileLoader::fromJson('{"version":1,"meta":{"wall_ns":8000000,"compile_count":3,"compile_ns":6000000,"processes":2}}');
        $render = static function (Profile $b, Profile $a): string {
            $state = new AppState($a, ProfileDiff::compare($b, $a));

            return Ansi::strip(DashboardRenderer::renderFrame($state, 80, 22));
        };
        $this->assertStringContainsString('Exec 3.00ms → 4.00ms · Compile 9.00ms → 1.00ms', $render($before, $after));
        $mixed = $render($legacy, $after);
        $this->assertStringContainsString('Exec n/a → 4.00ms · Compile n/a → 1.00ms', $mixed);
        $this->assertStringContainsString('Tracing settings differ', $mixed);
        $this->assertStringContainsString('Exec 3.00ms → n/a · Compile 9.00ms → n/a', $render($before, $legacy));
        $this->assertStringContainsString('Exec n/a → 4.00ms · Compile 6.00ms → 1.00ms', $render($merged, $after));
        $this->assertStringNotContainsString('Exec ', $render($legacy, $legacy));
    }

    public function testCompactDiffAndWatchIncludeGcAndHttp(): void
    {
        $before = ProfileLoader::fromJson('{"version":1}');
        $after = ProfileLoader::fromJson(json_encode([
            'version' => 1,
            'meta' => ['wall_ns' => 10_000_000, 'gc_runs' => 2, 'gc_ns' => 1_500_000, 'total_http_ns' => 6_000_000],
            'http' => array_fill(0, 3, ['url' => 'https://example.org/orders/1', 'ns' => 2_000_000]),
        ], \JSON_THROW_ON_ERROR));
        $state = new AppState($after, ProfileDiff::compare($before, $after));
        $frame = Ansi::strip(DashboardRenderer::renderFrame($state, 80, 22));
        $this->assertStringContainsString('1-4 tabs', $frame);
        $this->assertStringContainsString('loops 0 → 1', $frame);
        $this->assertMatchesRegularExpression('/GC Runs +0 .*? 2 /', $frame);
        $this->assertMatchesRegularExpression('/GC Time +0ns .*? 1\.50ms /', $frame);
        $this->assertMatchesRegularExpression('/HTTP Calls +0 .*? 3 /', $frame);
        $this->assertMatchesRegularExpression('/HTTP Time +0ns .*? 6\.00ms /', $frame);
        $this->assertStringNotContainsString('10000.00x slower', $frame);
        $watch = new WatchApp(self::dummyDriver(), $this->tmpDir(), 'watch', '.', '');
        $watch->profiles[] = WatchEntry::fromProfile($after);
        $this->assertStringContainsString('Loop(1)', Ansi::strip($watch->renderFrame(80, 22)));
    }

    public function testHtmlExportWritesDistinctFilesAndIncludesDiffComparison(): void
    {
        $before = ProfileLoader::fromJson(json_encode([
            'version' => 1,
            'meta' => ['script' => 'before.php', 'wall_ns' => 20_000_000, 'peak_mem_bytes' => 2_000_000, 'total_sql' => 2],
            'sql' => [
                ['sql' => 'INSERT INTO audit_log VALUES (1)', 'ns' => 1000, 'caller' => 'save', 'file' => 'app.php', 'line' => 5],
                ['sql' => 'UPDATE orders SET status = 1', 'ns' => 1000, 'caller' => 'save', 'file' => 'app.php', 'line' => 6],
            ],
        ], \JSON_THROW_ON_ERROR));
        $after = ProfileLoader::fromJson(json_encode([
            'version' => 1,
            'meta' => ['script' => 'after.php', 'wall_ns' => 5_000_000, 'peak_mem_bytes' => 1_000_000, 'total_sql' => 1],
            'sql' => [
                ['sql' => 'UPDATE orders SET status = 1', 'ns' => 1000, 'caller' => 'save', 'file' => 'app.php', 'line' => 6],
            ],
        ], \JSON_THROW_ON_ERROR));
        $diff = ProfileDiff::compare($before, $after);
        $state = new AppState($after, $diff, 'test', AppState::TAB_DIFF);
        $app = new App(self::dummyDriver());
        $exportDir = $this->tmpDir().'/exports';
        mkdir($exportDir, 0777, true);
        $cwd = getcwd();
        try {
            chdir($exportDir);
            $app->handleKey($state, 'e', 80, 22);
            $firstMsg = (string) $state->flashMessage;
            $app->handleKey($state, 'e', 80, 22);
            $secondMsg = (string) $state->flashMessage;

            $files = glob($exportDir.'/zendtop-diff-*.html') ?: [];
            $this->assertCount(2, $files);
            $this->assertNotSame($firstMsg, $secondMsg);
            $html = (string) file_get_contents($files[0]);
            $this->assertStringContainsString('Comparison:', $html);
            $this->assertStringContainsString('INSERT audit_log', $html);
        } finally {
            chdir($cwd);
        }

        if ('Windows' !== \PHP_OS_FAMILY && (!\function_exists('posix_geteuid') || 0 !== posix_geteuid())) {
            $roDir = $this->tmpDir().'/ro-exports';
            mkdir($roDir, 0555, true);
            $fallback = null;
            try {
                chdir($roDir);
                $app->handleKey($state, 'e', 80, 22);
                $this->assertStringStartsWith('Exported HTML -> ', (string) $state->flashMessage);
                $fallback = substr((string) $state->flashMessage, 17);
                $this->assertFileExists($fallback);
            } finally {
                chdir($cwd);
                chmod($roDir, 0755);
                if (null !== $fallback) {
                    @unlink($fallback);
                }
            }
        }
    }

    public function testWatchAppPreservesSelectionAndDisambiguatesSameSecondRequests(): void
    {
        $dir = $this->tmpDir().'/watch-sel';
        mkdir($dir, 0777, true);
        $ts = 1766000000;
        $write = static function (string $file, string $uri, int $wallNs) use ($ts): void {
            file_put_contents($file, json_encode([
                'version' => 1,
                'meta' => ['http_method' => 'GET', 'http_uri' => $uri, 'http_status' => 200, 'started_at' => $ts, 'wall_ns' => $wallNs],
            ], \JSON_THROW_ON_ERROR));
        };

        $watch = new WatchApp(self::dummyDriver(), $dir, 'serve', 'http://127.0.0.1:8000', '');
        $write($dir.'/1001-orders.ztp', '/orders', 15_000_000);
        $this->assertSame(1, $watch->pollDirectory());
        $this->assertSame(0, $watch->cursor);
        $this->assertSame('/orders', $watch->profiles[$watch->cursor]->httpUri);

        // Two identical same-second /api/health requests arrive: cursor stays on /orders, duplicates get #2/#3
        $write($dir.'/1002-health.ztp', '/api/health', 200_000);
        $write($dir.'/1003-health.ztp', '/api/health', 250_000);
        $this->assertSame(2, $watch->pollDirectory());
        $this->assertSame('/orders', $watch->profiles[$watch->cursor]->httpUri);

        $frame = Ansi::strip($watch->renderFrame(120, 26));
        $this->assertStringContainsString('#2 /api/health', $frame);
        $this->assertStringContainsString('#3 /api/health', $frame);
    }

    public function testWatchRetriesIncompleteCopiesWhenTheyChange(): void
    {
        $dir = $this->tmpDir();
        $watch = new WatchApp(self::dummyDriver(), $dir, 'watch', $dir, '');
        $file = $dir.'/copy.ztp';
        file_put_contents($file, '{');
        $this->assertSame(0, $watch->pollDirectory());
        $this->assertSame('Cannot read copy.ztp', $watch->flashMessage);
        $watch->handleKey('j');
        $this->assertSame(0, $watch->pollDirectory());
        $this->assertNull($watch->flashMessage);
        file_put_contents($file, '{"version":1}');
        $this->assertSame(1, $watch->pollDirectory());
        $this->assertSame(0, $watch->pollDirectory());
        $this->assertCount(1, $watch->profiles);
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

    public function testWatchAppSupportsMultipleDirectoriesAndAppFilter(): void
    {
        $dirA = $this->tmpDir().'/app-a';
        $dirB = $this->tmpDir().'/app-b';
        mkdir($dirA, 0700, true);
        mkdir($dirB, 0700, true);

        file_put_contents($dirA.'/1000000001-1-000001.ztp', json_encode([
            'version' => 1,
            'meta' => ['app' => 'shop-api', 'http_method' => 'GET', 'http_uri' => '/orders', 'http_status' => 200, 'wall_ns' => 15_000_000, 'peak_mem_bytes' => 2_097_152],
        ], \JSON_THROW_ON_ERROR));
        file_put_contents($dirB.'/1000000002-2-000001.ztp', json_encode([
            'version' => 1,
            'meta' => ['app' => 'billing', 'http_method' => 'POST', 'http_uri' => '/charge', 'http_status' => 200, 'wall_ns' => 25_000_000, 'peak_mem_bytes' => 4_194_304],
        ], \JSON_THROW_ON_ERROR));

        $watch = new WatchApp(self::dummyDriver(), [$dirA, $dirB], 'watch', '2 dirs', 'hint');
        $this->assertSame(2, $watch->pollDirectory());
        $this->assertCount(2, $watch->profiles);

        // Strict 80x22 fit with the App column visible
        $f80 = $watch->renderFrame(80, 22);
        preg_match_all('/\e\[(\d+);1H(.*?)\e\[K/s', $f80, $rowsMatch, \PREG_SET_ORDER);
        $this->assertSame(22, \count($rowsMatch));
        foreach ($rowsMatch as $rm) {
            $this->assertLessThan(81, Ansi::visibleLen($rm[2]), "WatchApp row {$rm[1]} exceeded 80 cols");
        }
        $plainAll = Ansi::strip($f80);
        $this->assertStringContainsString('shop-api', $plainAll);
        $this->assertStringContainsString('billing', $plainAll);

        // Press 'a' to cycle app filter: null -> billing -> shop-api -> null
        $watch->handleKey('a');
        $this->assertSame('billing', $watch->appFilter);
        $plainBilling = Ansi::strip($watch->renderFrame(120, 28));
        $this->assertStringContainsString('/charge', $plainBilling);
        $this->assertStringNotContainsString('/orders', $plainBilling);

        $watch->handleKey('a');
        $this->assertSame('shop-api', $watch->appFilter);
        $plainShop = Ansi::strip($watch->renderFrame(120, 28));
        $this->assertStringContainsString('/orders', $plainShop);
        $this->assertStringNotContainsString('/charge', $plainShop);

        $watch->handleKey('a');
        $this->assertNull($watch->appFilter);
    }

    public function testWatchAppPinsImmutableBaselineSnapshotAcrossReplaceDeleteClearAndRepin(): void
    {
        $dir = $this->tmpDir().'/watch-pin';
        mkdir($dir, 0700, true);
        $fileA = $dir.'/A.ztp';
        $fileB = $dir.'/B.ztp';
        $write = static function (string $path, string $label, int $wallNs): void {
            file_put_contents($path, json_encode([
                'version' => 1,
                'meta' => ['label' => $label, 'script' => $label.'.php', 'wall_ns' => $wallNs, 'peak_mem_bytes' => 1_000_000],
            ], \JSON_THROW_ON_ERROR));
        };
        $write($fileA, 'A', 1_000_000);
        $write($fileB, 'B', 6_000_000);

        $watch = new WatchApp(self::dummyDriver(), $dir, 'watch', $dir, '');
        $this->assertSame(2, $watch->pollDirectory());
        // Newest-first by sorted filename: B is index 0, A is index 1
        $watch->handleKey('down');
        $this->assertSame('A', $watch->profiles[$watch->cursor]->label);

        // Pin A
        $this->assertSame('stay', $watch->handleKey('b'));
        $this->assertNotNull($watch->baseline);
        $this->assertNotNull($watch->baselineProfile);
        $this->assertSame('A', $watch->baselineProfile->label);
        $this->assertSame(1_000_000, $watch->baselineProfile->wallNs);

        // Atomically replace A.ztp on disk with B.ztp's contents: pinned baseline MUST stay A!
        $tmpReplace = $dir.'/replace.tmp';
        file_put_contents($tmpReplace, (string) file_get_contents($fileB));
        rename($tmpReplace, $fileA);
        $watch->pollDirectory();

        $watch->handleKey('up');
        $this->assertSame('diff', $watch->handleKey('d'));
        $base = $watch->resolveBaselineProfile();
        $sel = $watch->loadFullProfile($watch->profiles[$watch->cursor]);
        $this->assertNotNull($base);
        $this->assertNotNull($sel);
        $this->assertSame('A', $base->label);
        $this->assertSame(1_000_000, $base->wallNs);
        $this->assertSame('B', $sel->label);
        $this->assertSame(6_000_000, $sel->wallNs);

        // Delete A.ztp completely: pinned baseline STILL resolves cleanly to A!
        unlink($fileA);
        $baseAfterDelete = $watch->resolveBaselineProfile();
        $this->assertNotNull($baseAfterDelete);
        $this->assertSame('A', $baseAfterDelete->label);

        // Trying to repin deleted A must fail gracefully and keep existing pinned baseline
        $watch->handleKey('down');
        $this->assertSame('stay', $watch->handleKey('b'));
        $this->assertStringContainsString('Cannot open profile', (string) $watch->flashMessage);
        $this->assertSame('A', $watch->baselineProfile->label);

        // Repin on B updates both baseline entry and pinned snapshot
        $watch->handleKey('up');
        $this->assertSame('stay', $watch->handleKey('b'));
        $this->assertSame('B', $watch->baseline->label);
        $this->assertSame('B', $watch->baselineProfile->label);
        $this->assertSame(6_000_000, $watch->baselineProfile->wallNs);

        // Clear drops both baseline entry and pinned snapshot
        $this->assertSame('stay', $watch->handleKey('c'));
        $this->assertNull($watch->baseline);
        $this->assertNull($watch->baselineProfile);
        $this->assertNull($watch->resolveBaselineProfile());
    }

    public function testWatchAppMultiProjectFallbackAppNamesBreakdownAndCrossAppDiff(): void
    {
        $dirApi = $this->tmpDir().'/mp-api';
        $dirBill = $this->tmpDir().'/mp-billing';
        $dirWorker = $this->tmpDir().'/mp-worker';
        mkdir($dirApi, 0700, true);
        mkdir($dirBill, 0700, true);
        mkdir($dirWorker, 0700, true);

        // No meta.app -> must derive 'api' from configured directory mapping
        file_put_contents($dirApi.'/1000-01.ztp', json_encode([
            'version' => 1,
            'meta' => ['script' => 'orders.php', 'http_method' => 'GET', 'http_uri' => '/orders', 'http_status' => 200, 'wall_ns' => 12_000_000, 'peak_mem_bytes' => 2_000_000, 'total_sql' => 4],
        ], \JSON_THROW_ON_ERROR));

        // Explicit meta.app takes priority over directory mapping
        file_put_contents($dirBill.'/1000-02.ztp', json_encode([
            'version' => 1,
            'meta' => ['app' => 'billing-v2', 'script' => 'charge.php', 'http_method' => 'POST', 'http_uri' => '/charge', 'http_status' => 200, 'wall_ns' => 25_000_000, 'peak_mem_bytes' => 3_000_000, 'total_sql' => 8],
        ], \JSON_THROW_ON_ERROR));

        $watch = new WatchApp(
            self::dummyDriver(),
            ['api' => $dirApi, 'billing' => $dirBill, 'worker' => $dirWorker],
            'watch',
            'api, billing, worker',
            'hint',
        );
        $this->assertSame(2, $watch->pollDirectory());

        // Newest-first: billing-v2 (index 0), api (index 1)
        $this->assertSame('billing-v2', $watch->profiles[0]->app);
        $this->assertSame('api', $watch->profiles[1]->app);

        // Strict 80x22 fit with multi-app header and App column
        $f80 = $watch->renderFrame(80, 22);
        preg_match_all('/\e\[(\d+);1H(.*?)\e\[K/s', $f80, $rowsMatch, \PREG_SET_ORDER);
        $this->assertSame(22, \count($rowsMatch));
        foreach ($rowsMatch as $rm) {
            $this->assertLessThan(81, Ansi::visibleLen($rm[2]), "WatchApp row {$rm[1]} exceeded 80 cols");
        }

        // Wide frame shows per-app counts or app summary cleanly
        $wide = Ansi::strip($watch->renderFrame(132, 30));
        $this->assertStringContainsString('api, billing, worker', $wide);
        $this->assertStringContainsString('billing-v2', $wide);

        // Pin baseline on api, cycle filter to billing-v2, and diff across apps
        $watch->handleKey('down');
        $this->assertSame('api', $watch->profiles[$watch->cursor]->app);
        $this->assertSame('stay', $watch->handleKey('b'));

        // Cycle 'a': api -> billing -> billing-v2
        $watch->handleKey('a');
        $this->assertSame('api', $watch->appFilter);
        $watch->handleKey('a');
        $this->assertSame('billing', $watch->appFilter);
        $watch->handleKey('a');
        $this->assertSame('billing-v2', $watch->appFilter);

        $this->assertSame('diff', $watch->handleKey('d'));
        $base = $watch->resolveBaselineProfile();
        $this->assertNotNull($base);
        $this->assertSame('/orders', $base->httpUri);

        // Cycle through worker and back to all
        $watch->handleKey('a');
        $this->assertSame('worker', $watch->appFilter);
        $watch->handleKey('a');
        $this->assertNull($watch->appFilter);
    }

    public function testWatchAppSurfacesRedisLoopsAndBatchCountsWithin80x22(): void
    {
        $dir = $this->tmpDir().'/watch-redis';
        mkdir($dir, 0700, true);

        $loopEvents = [];
        for ($i = 0; $i < 6; $i++) {
            $loopEvents[] = ['cmd' => 'GET', 'mode' => 'direct', 'cmds' => 1, 'keys' => 1, 'ns' => 300_000, 'alloc' => 0, 'caller' => 'Catalog::load', 'file' => '/app/Catalog.php', 'line' => 22];
        }
        file_put_contents($dir.'/1000-01.ztp', json_encode([
            'version' => 1,
            'meta' => ['script' => 'loop.php', 'wall_ns' => 5_000_000, 'peak_mem_bytes' => 1_000_000, 'total_redis' => 6, 'total_redis_ns' => 1_800_000],
            'redis' => $loopEvents,
        ], \JSON_THROW_ON_ERROR));

        file_put_contents($dir.'/1000-02.ztp', json_encode([
            'version' => 1,
            'meta' => ['script' => 'pipe.php', 'wall_ns' => 3_000_000, 'peak_mem_bytes' => 1_000_000, 'total_redis' => 1, 'total_redis_ns' => 400_000],
            'redis' => [
                ['cmd' => 'PIPELINE', 'ops' => 'GET', 'mode' => 'pipeline', 'cmds' => 6, 'keys' => 6, 'ns' => 400_000, 'alloc' => 0, 'caller' => 'Catalog::load', 'file' => '/app/Catalog.php', 'line' => 22],
            ],
        ], \JSON_THROW_ON_ERROR));

        $watch = new WatchApp(self::dummyDriver(), $dir, 'watch', $dir, '');
        $this->assertSame(2, $watch->pollDirectory());

        $plain = Ansi::strip($watch->renderFrame(120, 26));
        $this->assertStringContainsString('1 with loops', $plain);
        $this->assertStringContainsString('Loop(1)', $plain);
        $this->assertStringContainsString('RDS(1)', $plain);
        $this->assertStringContainsString('redis 1 (400.0us)', $plain);

        $f80 = $watch->renderFrame(80, 22);
        preg_match_all('/\e\[(\d+);1H(.*?)\e\[K/s', $f80, $rowsMatch, \PREG_SET_ORDER);
        $this->assertSame(22, \count($rowsMatch));
        foreach ($rowsMatch as $rm) {
            $this->assertLessThan(81, Ansi::visibleLen($rm[2]), "WatchApp Redis row {$rm[1]} exceeded 80 cols");
        }
    }

    public function testTransparentBackgroundCrimsonAlertsHttp500AndBracketedWatchDir(): void
    {
        $profile = ProfileLoader::fromJson(json_encode([
            'version' => 1,
            'meta' => [
                'script' => 'C:\\srv\\app\\index.php',
                'http_method' => 'GET',
                'http_uri' => '/report',
                'http_status' => 200,
                'wall_ns' => 12_000_000,
                'peak_mem_bytes' => 2_000_000,
                'total_sql' => 2,
                'total_sql_ns' => 4_000_000,
            ],
            'funcs' => [
                ['id' => 0, 'name' => 'ReportController::show', 'file' => '/app/ReportController.php', 'line' => 10, 'calls' => 1, 'self_ns' => 8_000_000, 'incl_ns' => 12_000_000],
            ],
            'nodes' => [
                ['id' => 0, 'parent' => -1, 'func' => 0, 'calls' => 1, 'self_ns' => 8_000_000, 'incl_ns' => 12_000_000],
            ],
            'sql_plans' => [
                ['driver' => 'sqlite', 'steps' => [['id' => 1, 'parent' => 0, 'detail' => 'SCAN orders']]],
                ['driver' => 'sqlite', 'steps' => [['id' => 1, 'parent' => 0, 'detail' => 'CORRELATED SCALAR SUBQUERY 1']]],
            ],
            'sql' => [
                ['sql' => 'SELECT id FROM orders WHERE note LIKE ?', 'driver' => 'sqlite', 'ns' => 2_000_000, 'caller' => 'ReportController::show', 'file' => '/app/ReportController.php', 'line' => 14, 'node' => 0, 'plan' => 0],
                ['sql' => 'SELECT id, (SELECT COUNT(*) FROM items WHERE items.order_id = orders.id) FROM orders', 'driver' => 'sqlite', 'ns' => 2_000_000, 'caller' => 'ReportController::show', 'file' => '/app/ReportController.php', 'line' => 18, 'node' => 0, 'plan' => 1],
            ],
        ], \JSON_THROW_ON_ERROR));

        $state = new AppState($profile, ProfileDiff::compare($profile, $profile), 'test');
        Ansi::setTrueColor(true);

        foreach ([AppState::TAB_OVERVIEW, AppState::TAB_SQL, AppState::TAB_DIFF] as $tab) {
            $state->tab = $tab;
            $frame = DashboardRenderer::renderFrame($state, 120, 32);
            // Respect user's terminal background (no solid 48;2; / 48;5; fills outside flamegraph bars).
            $this->assertStringNotContainsString('48;2;', $frame, "Tab {$tab} must not emit TrueColor background fills");
            $this->assertStringNotContainsString('48;5;', $frame, "Tab {$tab} must not emit 256-color background fills");
            $this->assertStringContainsString('38;2;250;48;75', $frame, "Tab {$tab} should use #fa304b crimson ink accents");
            if (AppState::TAB_SQL === $tab) {
                $this->assertStringContainsString('38;2;250;48;75;49mSCAN', $frame);
                $this->assertStringContainsString('38;2;250;48;75;49mSUBQ', $frame);
            }
        }

        // Flamegraph bars use colored background fills, with crimson selected bar.
        $state->tab = AppState::TAB_FLAME;
        $flame = DashboardRenderer::renderFrame($state, 120, 32);
        $this->assertStringContainsString('48;2;250;48;75', $flame);

        // WatchApp handles bracketed directory names (important on Windows & POSIX), flags HTTP 500 in crimson, and has zero bg fills.
        $dir = $this->tmpDir().'/app[win]';
        mkdir($dir, 0700, true);
        file_put_contents($dir.'/001-err.ztp', json_encode([
            'version' => 1,
            'meta' => [
                'script' => 'C:\\srv\\app\\index.php',
                'http_method' => 'GET',
                'http_uri' => '/boom',
                'http_status' => 500,
                'wall_ns' => 3_000_000,
                'peak_mem_bytes' => 1_000_000,
            ],
        ], \JSON_THROW_ON_ERROR));
        file_put_contents($dir.'/002-cli.ztp', json_encode([
            'version' => 1,
            'meta' => [
                'script' => 'C:\\srv\\app\\worker.php',
                'wall_ns' => 2_000_000,
                'peak_mem_bytes' => 1_000_000,
            ],
        ], \JSON_THROW_ON_ERROR));

        $watch = new WatchApp(self::dummyDriver(), $dir, 'watch', $dir, '');
        $this->assertSame(2, $watch->pollDirectory());
        $this->assertSame('worker.php', $watch->profiles[0]->displayScript());

        $watchFrame = $watch->renderFrame(120, 26);
        $this->assertStringNotContainsString('48;2;', $watchFrame);
        $this->assertStringNotContainsString('48;5;', $watchFrame);
        $this->assertStringContainsString('38;2;250;48;75', $watchFrame);
        $watchPlain = Ansi::strip($watchFrame);
        $this->assertStringContainsString('ERR 500', $watchPlain);
    }

    public function testWatchAppRefreshesReplacedFilePrunesSeqByPathAndKeepsOtherAppInSameSecond(): void
    {
        // #61: Replacing a capture file refreshes the row before pinning while keeping an already-pinned baseline intact.
        $replaceDir = $this->tmpDir().'/watch-replace';
        mkdir($replaceDir, 0700, true);
        $latest = $replaceDir.'/latest.ztp';
        $health = json_encode([
            'version' => 1,
            'meta' => ['script' => 'health.php', 'wall_ns' => 1_000_000, 'peak_mem_bytes' => 500_000, 'total_sql' => 0],
        ], \JSON_THROW_ON_ERROR);
        $orders = json_encode([
            'version' => 1,
            'meta' => ['script' => 'orders.php', 'wall_ns' => 9_000_000, 'peak_mem_bytes' => 2_500_000, 'total_sql' => 42],
        ], \JSON_THROW_ON_ERROR);

        file_put_contents($latest, $health);
        $stamp = (int) filemtime($latest);
        $watch = new WatchApp(self::dummyDriver(), $replaceDir, 'watch', $replaceDir, '');
        $this->assertSame(1, $watch->pollDirectory());
        $this->assertSame('health.php', $watch->profiles[0]->displayScript());
        $this->assertSame(0, $watch->profiles[0]->totalSql);

        // Same-size / same-second overwrite on latest.ztp must refresh the row before pressing 'b'.
        file_put_contents($latest, $orders);
        touch($latest, $stamp);
        $this->assertSame(1, $watch->pollDirectory());
        $this->assertCount(1, $watch->profiles);
        $this->assertSame('orders.php', $watch->profiles[0]->displayScript());
        $this->assertSame(42, $watch->profiles[0]->totalSql);

        // Pin refreshed orders.php, then overwrite latest.ztp again: already-pinned baseline stays orders.php.
        $this->assertSame('stay', $watch->handleKey('b'));
        $this->assertSame('orders.php', $watch->baseline?->displayScript());
        $this->assertSame(42, $watch->baselineProfile?->totalSql);

        file_put_contents($latest, $health);
        touch($latest, $stamp);
        $this->assertSame(1, $watch->pollDirectory());
        $this->assertSame('health.php', $watch->profiles[0]->displayScript());
        $this->assertSame('orders.php', $watch->baseline?->displayScript());
        $this->assertSame(42, $watch->baselineProfile?->totalSql);

        // #62: Rotating captures must bound seqByPath to the active window (<= 200 entries).
        $rotDir = $this->tmpDir().'/watch-seq-rot';
        mkdir($rotDir, 0700, true);
        $rotWatch = new WatchApp(self::dummyDriver(), $rotDir, 'watch', $rotDir, '');
        $seqProp = new \ReflectionProperty(WatchApp::class, 'seqByPath');
        for ($batch = 0; $batch < 3; $batch++) {
            $batchFiles = [];
            for ($i = 1; $i <= 120; $i++) {
                $f = sprintf('%s/%d-1000-%06d.ztp', $rotDir, 1735450000 + $batch, $batch * 120 + $i);
                file_put_contents($f, $health);
                touch($f, 1735450000 + $batch);
                $batchFiles[] = $f;
            }
            $rotWatch->pollDirectory();
            foreach ($batchFiles as $f) {
                unlink($f);
            }
        }
        /** @var array<string, int> $seqMap */
        $seqMap = $seqProp->getValue($rotWatch);
        $this->assertCount(200, $rotWatch->profiles);
        $this->assertLessThanOrEqual(200, \count($seqMap));

        // #60: 200 captures from orders (higher PID 2002) + 1 from api (lower PID 1001) in same second
        // must keep api visible in the 200-entry window regardless of PID or directory order.
        $apiDir = $this->tmpDir().'/fair-api';
        $ordDir = $this->tmpDir().'/fair-orders';
        mkdir($apiDir, 0700, true);
        mkdir($ordDir, 0700, true);
        $ts = time();
        for ($i = 1; $i <= 200; $i++) {
            $f = sprintf('%s/%d-2002-%06d.ztp', $ordDir, $ts, $i);
            file_put_contents($f, $orders);
            touch($f, $ts);
        }
        $apiFile = sprintf('%s/%d-1001-000001.ztp', $apiDir, $ts);
        file_put_contents($apiFile, $health);
        touch($apiFile, $ts);

        foreach ([['api' => $apiDir, 'orders' => $ordDir], ['orders' => $ordDir, 'api' => $apiDir]] as $dirs) {
            $multi = new WatchApp(self::dummyDriver(), $dirs, 'watch', 'api, orders', '');
            $this->assertSame(200, $multi->pollDirectory());
            $apiRows = array_values(array_filter($multi->profiles, static fn (WatchEntry $e): bool => 'api' === $e->app));
            $this->assertCount(1, $apiRows);
            $this->assertSame('health.php', $apiRows[0]->displayScript());
        }
    }

    public function testInkBrandStampAnatomyColorAndWatchWallMeters(): void
    {
        $demo = self::demoProfiles();
        $state = new AppState($demo['slow'], null, 'test');

        $overview = DashboardRenderer::renderFrame($state, 128, 32);
        $this->assertStringContainsString("\e[7mtop\e[0m", $overview);
        $this->assertStringContainsString('38;2;250;48;75;49m', $overview);
        $this->assertStringContainsString('zendtop', Ansi::strip($overview));

        $dir = $this->tmpDir().'/watch-ink-meters';
        mkdir($dir, 0700, true);
        file_put_contents($dir.'/1-slow.ztp', json_encode(['version' => 1, 'meta' => ['script' => 'slow.php', 'wall_ns' => 40_000_000, 'peak_mem_bytes' => 2_000_000]], \JSON_THROW_ON_ERROR));
        file_put_contents($dir.'/2-fast.ztp', json_encode(['version' => 1, 'meta' => ['script' => 'fast.php', 'wall_ns' => 10_000_000, 'peak_mem_bytes' => 1_000_000]], \JSON_THROW_ON_ERROR));

        $watch = new WatchApp(self::dummyDriver(), $dir, 'watch', $dir, '');
        $watch->pollDirectory();

        $wide = $watch->renderFrame(128, 28);
        $this->assertStringContainsString("\e[7mtop\e[0m", $wide);
        $this->assertStringContainsString('▓', $wide);
        $this->assertStringContainsString('╱', $wide);

        $narrow = $watch->renderFrame(80, 22);
        preg_match_all('/\e\[(\d+);1H(.*?)\e\[K/s', $narrow, $rowsMatch, \PREG_SET_ORDER);
        $this->assertSame(22, \count($rowsMatch));
        foreach ($rowsMatch as $rm) {
            $this->assertLessThan(81, Ansi::visibleLen($rm[2]), "Watch row {$rm[1]} exceeded 80 cols");
        }
    }

    public function testWatchAppNumericAppFilterAndRefreshedOldFileOrdering(): void
    {
        // #97: numeric app names ('123', '456') must cycle cleanly on 'a' without TypeError.
        $numDir = $this->tmpDir().'/watch-num-apps';
        mkdir($numDir, 0700, true);
        file_put_contents($numDir.'/a.ztp', json_encode(['version' => 1, 'meta' => ['app' => '123', 'script' => 'health.php', 'wall_ns' => 1_000_000]], \JSON_THROW_ON_ERROR));
        file_put_contents($numDir.'/b.ztp', json_encode(['version' => 1, 'meta' => ['app' => '456', 'script' => 'health.php', 'wall_ns' => 1_000_000]], \JSON_THROW_ON_ERROR));

        $numWatch = new WatchApp(self::dummyDriver(), $numDir, 'watch', $numDir, '');
        $this->assertSame(2, $numWatch->pollDirectory());
        $handleKey = new \ReflectionMethod(WatchApp::class, 'handleKey');
        $filterProp = new \ReflectionProperty(WatchApp::class, 'appFilter');

        $handleKey->invoke($numWatch, 'a');
        $this->assertSame('123', $filterProp->getValue($numWatch));
        $handleKey->invoke($numWatch, 'a');
        $this->assertSame('456', $filterProp->getValue($numWatch));
        $handleKey->invoke($numWatch, 'a');
        $this->assertNull($filterProp->getValue($numWatch));

        // #95: replacing the oldest file (api/latest.ztp) moves it to its new position so the next worker capture does not evict it.
        $apiDir = $this->tmpDir().'/watch-refresh-api';
        $workerDir = $this->tmpDir().'/watch-refresh-worker';
        mkdir($apiDir, 0700, true);
        mkdir($workerDir, 0700, true);

        $baseTs = time() - 500;
        $latestPath = $apiDir.'/latest.ztp';
        file_put_contents($latestPath, json_encode(['version' => 1, 'meta' => ['script' => 'old.php', 'wall_ns' => 1_000_000]], \JSON_THROW_ON_ERROR));
        touch($latestPath, $baseTs);

        for ($i = 1; $i <= 199; ++$i) {
            $f = sprintf('%s/%d-2000-%06d.ztp', $workerDir, $baseTs + $i, $i);
            file_put_contents($f, json_encode(['version' => 1, 'meta' => ['script' => "job{$i}.php", 'wall_ns' => 1_000_000]], \JSON_THROW_ON_ERROR));
            touch($f, $baseTs + $i);
        }

        $watch = new WatchApp(self::dummyDriver(), ['api' => $apiDir, 'worker' => $workerDir], 'watch', 'api, worker', '');
        $this->assertSame(200, $watch->pollDirectory());

        // Replace api/latest.ztp with a newer capture, then add 1 newer worker capture.
        file_put_contents($latestPath, json_encode(['version' => 1, 'meta' => ['script' => 'orders.php', 'wall_ns' => 2_000_000]], \JSON_THROW_ON_ERROR));
        touch($latestPath, $baseTs + 300);
        $watch->pollDirectory();

        $extraWorker = sprintf('%s/%d-2000-%06d.ztp', $workerDir, $baseTs + 301, 200);
        file_put_contents($extraWorker, json_encode(['version' => 1, 'meta' => ['script' => 'job200.php', 'wall_ns' => 1_000_000]], \JSON_THROW_ON_ERROR));
        touch($extraWorker, $baseTs + 301);
        $watch->pollDirectory();

        $apiRows = array_values(array_filter($watch->profiles, static fn (WatchEntry $e): bool => 'api' === $e->app));
        $this->assertCount(1, $apiRows);
        $this->assertSame('orders.php', $apiRows[0]->displayScript());
    }
}
