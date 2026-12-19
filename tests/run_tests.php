#!/usr/bin/env php
<?php

declare(strict_types=1);

$root = dirname(__DIR__);
spl_autoload_register(static function (string $class) use ($root): void {
    if (!str_starts_with($class, 'ZendTop\\')) {
        return;
    }
    $path = $root.'/src/'.str_replace('\\', '/', substr($class, 8)).'.php';
    if (is_file($path)) {
        require $path;
    }
});

use ZendTop\Export\HtmlFlamegraphExporter;
use ZendTop\Export\MarkdownDiffExporter;
use ZendTop\Profile\ProfileDiff;
use ZendTop\Profile\ProfileLoader;
use ZendTop\Profile\SourceSnippet;
use ZendTop\Profile\SqlEvent;
use ZendTop\Profile\SqlGroup;
use ZendTop\Sql\QueryNormalizer;
use ZendTop\Terminal\WindowsTerminalDriver;
use ZendTop\Tui\App;
use ZendTop\Tui\AppState;
use ZendTop\Tui\DashboardRenderer;
use ZendTop\Tui\FlamegraphLayout;
use ZendTop\Tui\WatchApp;

$passed = 0;
$failed = 0;

function check(bool $cond, string $label): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "  PASS  {$label}\n";
    } else {
        $failed++;
        echo "  FAIL  {$label}\n";
    }
}

/** @param list<string> $cmd */
function runShell(array $cmd, array $env = []): array
{
    $fullEnv = array_merge(getenv(), $env);
    $spec = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $proc = proc_open($cmd, $spec, $pipes, null, $fullEnv);
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($proc);

    return [$code, (string) $out, (string) $err];
}

$ext = $root.'/ext/modules/'.('Windows' === \PHP_OS_FAMILY ? 'php_zendtop.dll' : 'zendtop.so');
$bin = $root.'/bin/zendtop';
$tmpDir = sys_get_temp_dir().'/zendtop-tests-'.getmypid();
mkdir($tmpDir, 0777, true);

try {
    echo "Running zendtop test suite...\n\n";

    // 1. Extension exists & loads cleanly
    check(is_file($ext), 'zendtop extension binary exists ('.basename($ext).')');
    [$code, $out, $err] = runShell([PHP_BINARY, '-d', 'extension='.$ext, '-m']);
    $loaded = 0 === $code && 1 === preg_match('/^zendtop\r?$/m', $out);
    if (!$loaded && '' !== trim($err)) {
        echo "  DEBUG stderr: ".trim($err)."\n";
    }
    check($loaded, 'zendtop extension loads in PHP '.PHP_VERSION);

    // 2. Inactive mode writes nothing when ZENDTOP_OUT is unset
    [$code, $out] = runShell([PHP_BINARY, '-d', 'extension='.$ext, '-r', 'echo "idle-ok";']);
    check(0 === $code && 'idle-ok' === $out, 'inactive mode runs cleanly with zero output file');

    // 3. Recursion, Exceptions, Generators, Fibers, Memory, PDO SQL capture
    $edgeFile = $tmpDir.'/edge.ztp';
    $edgePhp = $tmpDir.'/edge.php';
    $edgeScript = <<<'PHP'
<?php
function rec(int $n): int { return $n <= 1 ? 1 : rec($n - 1) + rec($n - 2); }
function boom(): void { throw new RuntimeException('test'); }
function gen(): Generator { yield 'a'; yield 'b'; }
function allocBig(): array { $x = []; for ($i = 0; $i < 1500; $i++) { $x[] = str_repeat('a', 128); } return $x; }
$f = new Fiber(function (): int { $k = Fiber::suspend(7); return $k + rec(8); });
$v1 = $f->start();
$f->resume(3);
$v2 = $f->getReturn();
try { boom(); } catch (RuntimeException) {}
iterator_to_array(gen());
$a = allocBig();
$pdo = new PDO('sqlite::memory:');
$pdo->exec('CREATE TABLE t (id INTEGER PRIMARY KEY, v TEXT)');
$st = $pdo->prepare('INSERT INTO t (v) VALUES (?)');
for ($i = 0; $i < 6; $i++) { $st->execute(['val_'.$i]); }
$sel = $pdo->prepare('SELECT v FROM t WHERE id = ?');
for ($i = 1; $i <= 6; $i++) { $sel->execute([$i]); $sel->fetchColumn(); }
echo "v1={$v1},v2={$v2},c=".count($a);
PHP;
    file_put_contents($edgePhp, $edgeScript);
    [$code, $out, $err] = runShell(
        [PHP_BINARY, '-d', 'extension='.$ext, $edgePhp],
        ['ZENDTOP_OUT' => $edgeFile],
    );
    check(0 === $code && 'v1=7,v2=37,c=1500' === $out, 'edge-case PHP script output matches (Fiber + recursion + exception + generator + PDO)');
    check(is_file($edgeFile), 'edge profile .ztp written');

    $edge = ProfileLoader::loadFile($edgeFile);
    $byName = [];
    foreach ($edge->funcs as $f) {
        $byName[$f->name] = $f;
    }
    check(isset($byName['rec']) && 67 === $byName['rec']->calls, 'recursive fib/rec exact call count (67)');
    check(isset($byName['rec']) && $byName['rec']->inclNs >= $byName['rec']->selfNs, 'recursive inclNs >= selfNs without double-count overflow');
    check(isset($byName['allocBig']) && $byName['allocBig']->selfAlloc > 200_000, 'allocBig Zend heap memory allocation captured (>200KB)');
    check(isset($byName['boom']) && 1 === $byName['boom']->calls, 'throwing function unwinds and records cleanly');
    check(13 === $edge->totalSql, 'all 13 PDO SQLite queries captured (1 CREATE + 6 INSERT + 6 SELECT)');
    check($edge->nPlusOneCount() >= 2, 'SQL N+1 detector flags repeated INSERT and SELECT loops');

    // 4. SQL QueryNormalizer unit checks
    check(
        'SELECT * FROM users WHERE id = ? AND email = ? AND status IN (?)' === QueryNormalizer::normalize("SELECT   * FROM users WHERE id = 42 AND email = 'a@b.com' AND status IN (1, 2, 3, 4)"),
        'QueryNormalizer collapses whitespace, literals, and IN (...) lists',
    );
    $groups = QueryNormalizer::analyze([
        new SqlEvent('SELECT * FROM p WHERE id = 1', 1000, 0, 'Repo::get', 'Repo.php', 10),
        new SqlEvent('SELECT * FROM p WHERE id = 2', 1200, 0, 'Repo::get', 'Repo.php', 10),
        new SqlEvent('SELECT * FROM p WHERE id = 3', 1100, 0, 'Repo::get', 'Repo.php', 10),
        new SqlEvent('SELECT * FROM p WHERE id = 4', 1000, 0, 'Repo::get', 'Repo.php', 10),
        new SqlEvent('SELECT * FROM p WHERE id = 5', 1300, 0, 'Repo::get', 'Repo.php', 10),
        new SqlEvent('SELECT COUNT(*) FROM p', 500, 0, 'Repo::count', 'Repo.php', 20),
    ]);
    check(2 === \count($groups) && SqlGroup::SEVERITY_N_PLUS_ONE === $groups[0]->severity && 5 === $groups[0]->count, 'QueryNormalizer sorts N+1 group first with exact count');

    // 5. End-to-end CLI run on demo_slow.php & demo_fast.php + diff + html
    $slowFile = $tmpDir.'/slow.ztp';
    $fastFile = $tmpDir.'/fast.ztp';
    $htmlFile = $tmpDir.'/slow.html';

    [$c1, $o1, $e1] = runShell([PHP_BINARY, $bin, 'run', '--summary', '-o', $slowFile, '--html='.$htmlFile, '--', PHP_BINARY, $root.'/examples/demo_slow.php']);
    check(0 === $c1 && str_contains($o1, 'N+1'), 'CLI `zendtop run` profiles demo_slow.php and detects N+1');
    check(is_file($htmlFile) && (str_contains((string) file_get_contents($htmlFile), '<svg') || str_contains((string) file_get_contents($htmlFile), 'DATA =')), 'HTML flamegraph exported cleanly');

    [$c2, $o2] = runShell([PHP_BINARY, $bin, 'run', '--summary', '-o', $fastFile, '--', PHP_BINARY, $root.'/examples/demo_fast.php']);
    check(0 === $c2 && str_contains($o2, 'Rendered 300 orders'), 'CLI `zendtop run` profiles demo_fast.php cleanly');

    $slow = ProfileLoader::loadFile($slowFile);
    $fast = ProfileLoader::loadFile($fastFile);
    check($slow->totalSql > 500 && $fast->totalSql < 20, sprintf('demo_fast slashes SQL queries (%d -> %d)', $slow->totalSql, $fast->totalSql));
    check($slow->nPlusOneCount() >= 2 && 0 === $fast->nPlusOneCount(), sprintf('demo_fast eliminates all N+1 patterns (%d -> %d)', $slow->nPlusOneCount(), $fast->nPlusOneCount()));
    check($fast->wallNs < $slow->wallNs, sprintf('demo_fast is faster than demo_slow (%.2fx)', $slow->wallNs / max(1, $fast->wallNs)));

    // 6. Diff, coalesced {main}, diagnostics, source snippet & Markdown exporter
    $diff = ProfileDiff::compare($slow, $fast);
    $diffNames = array_map(static fn ($fn): string => $fn->name, $diff->functions);
    check(\in_array('{main}', $diffNames, true) && !\in_array('{main:demo_slow.php}', $diffNames, true), 'ProfileDiff coalesces {main:script} entrypoints across files');
    check(\count($slow->diagnostics()) >= 3, 'Profile synthesizes actionable diagnostics (N+1 + memory + CPU)');
    $snippet = SourceSnippet::read($root.'/examples/demo_slow.php', 61, 2, 2);
    check(5 === \count($snippet) && true === $snippet[2]['highlight'] && 61 === $snippet[2]['line'], 'SourceSnippet reads and highlights exact PHP callsite line');
    $md = MarkdownDiffExporter::export($diff);
    check(str_contains($md, '### zendtop Performance Diff') && str_contains($md, 'SQL Queries'), 'MarkdownDiffExporter emits PR-ready Markdown table');

    [$cd, $od] = runShell([PHP_BINARY, $bin, 'diff', '--markdown', $slowFile, $fastFile]);
    check(0 === $cd && str_contains($od, 'wall speedup'), 'CLI `zendtop diff --markdown` works end-to-end');

    // 7. Flamegraph layout + TUI Renderer across all 4 tabs & key navigation
    $layout = FlamegraphLayout::build($slow->roots, 'time', 120, 14);
    check([] !== $layout && isset($layout[0][0]), 'FlamegraphLayout produces hierarchical spans');

    $state = new AppState($slow, $diff, 'ext-terminal');
    foreach ([AppState::TAB_OVERVIEW, AppState::TAB_FLAME, AppState::TAB_SQL, AppState::TAB_DIFF] as $tab) {
        $state->tab = $tab;
        $frame = DashboardRenderer::renderFrame($state, 128, 32);
        check(str_contains($frame, 'zendtop') && \strlen($frame) > 500, "DashboardRenderer renders tab {$tab} cleanly");
    }

    // Verify key handling (overview jump to SQL, flame zoom, mode toggle, overview sort, quit)
    $dummyDriver = new class implements \ZendTop\Terminal\TerminalDriver {
        public function backendName(): string { return 'test'; }
        public function enter(): void {}
        public function leave(): void {}
        public function size(): array { return ['cols' => 128, 'rows' => 32]; }
        public function supportsTrueColor(): bool { return true; }
        public function write(string $data): void {}
        public function setTitle(string $title): void {}
        public function readKey(float $timeoutSec = 0.05): ?string { return 'q'; }
    };
    $app = new App($dummyDriver);
    $state->tab = AppState::TAB_OVERVIEW;
    $state->overviewCursor = 0;
    check(true === $app->handleKey($state, 's', 128, 32) && 'incl_ns' === $state->sortBy, 's key cycles Overview Top Functions sort column');
    check(true === $app->handleKey($state, 'v', 128, 32) && true === $state->hideVendor, 'v key toggles vendor/ filter in Overview');
    check(true === $app->handleKey($state, 'v', 128, 32) && false === $state->hideVendor, 'v key restores vendor/ frames');
    check(true === $app->handleKey($state, 'enter', 128, 32) && AppState::TAB_SQL === $state->tab, 'Enter on N+1 finding jumps straight into SQL Detective');
    $state->tab = AppState::TAB_FLAME;
    check(true === $app->handleKey($state, 'enter', 128, 32) && 1 === \count($state->zoomStack), 'Enter key zooms into selected flame frame');
    check(true === $app->handleKey($state, 'm', 128, 32) && 'memory' === $state->metricMode, 'm key toggles Time/Memory flamegraph mode');
    check(false === $app->handleKey($state, 'q', 128, 32), 'q key exits cleanly');

    // 8. HTML exporter directly
    $html = HtmlFlamegraphExporter::export($slow);
    check(str_contains($html, 'Time Flamegraph') && str_contains($html, 'Memory Flamegraph'), 'HtmlFlamegraphExporter embeds interactive controls and data');

    // 9. Doctor command & Windows console parser
    [$cdoc, $odoc] = runShell([PHP_BINARY, $bin, 'doctor']);
    check(
        0 === $cdoc
        && (str_contains($odoc, 'zendtop.so') || str_contains($odoc, 'php_zendtop.dll'))
        && (
            str_contains($odoc, 'ext-terminal')
            || str_contains($odoc, 'zendtop-tty')
            || str_contains($odoc, 'zendtop-win32')
            || str_contains($odoc, 'posix-tty')
            || str_contains($odoc, 'windows-con')
        ),
        'CLI `zendtop doctor` verifies extension and TUI backend',
    );
    $winSize = WindowsTerminalDriver::parseModeConSize("Status for device CON:\n    Lines:          40\n    Columns:        140\n");
    check(['cols' => 140, 'rows' => 40] === $winSize, 'WindowsTerminalDriver parses `mode con` dimensions');

    // 10. Real HTTP server (php -S) + ZENDTOP_OUT_DIR + ZENDTOP_TRIGGER + WatchApp live stream
    $httpDir = $tmpDir.'/http-watch';
    mkdir($httpDir, 0777, true);
    $port = random_int(23000, 39000);
    $srvEnv = array_merge(getenv(), [
        'ZENDTOP_OUT_DIR' => $httpDir,
        'ZENDTOP_TRIGGER' => 'prod-secret-123',
    ]);
    $nullDev = 'Windows' === \PHP_OS_FAMILY ? 'NUL' : '/dev/null';
    $srvProc = proc_open(
        [PHP_BINARY, '-d', 'extension='.$ext, '-S', "127.0.0.1:{$port}", $root.'/examples/demo_web.php'],
        [0 => ['file', $nullDev, 'r'], 1 => ['file', $nullDev, 'w'], 2 => ['file', $nullDev, 'w']],
        $srvPipes,
        $root,
        $srvEnv,
    );
    try {
        $ready = false;
        for ($try = 0; $try < 40; $try++) {
            $sock = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.05);
            if (\is_resource($sock)) {
                fclose($sock);
                $ready = true;
                break;
            }
            usleep(50_000);
        }
        check($ready, "built-in HTTP server boots with zendtop extension on 127.0.0.1:{$port}");

        if ($ready) {
            // Request 1: NO trigger header & WRONG trigger header -> MUST NOT write any .ztp profile
            $r0 = @file_get_contents("http://127.0.0.1:{$port}/api/health");
            $wrongCtx = stream_context_create(['http' => ['header' => "X-ZendTop: wrong-secret\r\nCookie: zendtop=wrong\r\n"]]);
            $rWrong = @file_get_contents("http://127.0.0.1:{$port}/api/health", false, $wrongCtx);
            usleep(80_000);
            check(\is_string($r0) && str_contains($r0, '"ok"') && \is_string($rWrong), 'untriggered and wrong-token HTTP requests serve cleanly');
            check([] === (glob($httpDir.'/*.ztp') ?: []), 'ZENDTOP_TRIGGER blocks profiling when X-ZendTop/Cookie is missing or wrong');

            // Request 2 & 3: WITH matching X-ZendTop header AND Cookie: zendtop=<secret>
            $hdrCtx = stream_context_create(['http' => ['header' => "X-ZendTop: prod-secret-123\r\n"]]);
            $cookieCtx = stream_context_create(['http' => ['header' => "Cookie: sid=xyz; zendtop=prod-secret-123; theme=dark\r\n"]]);
            $r1 = @file_get_contents("http://127.0.0.1:{$port}/orders", false, $hdrCtx);
            $r2 = @file_get_contents("http://127.0.0.1:{$port}/orders-fast", false, $cookieCtx);
            usleep(120_000);
            check(\is_string($r1) && str_contains($r1, 'Rendered 300 orders') && \is_string($r2), 'header-triggered /orders and cookie-triggered /orders-fast respond cleanly');

            $watch = new WatchApp($dummyDriver, $httpDir, 'serve', "http://127.0.0.1:{$port}", 'hint');
            $loadedCount = $watch->pollDirectory();
            check(2 === $loadedCount && 2 === \count($watch->profiles), 'WatchApp polls exactly 2 triggered HTTP .ztp profiles (header + cookie)');

            $uris = array_map(static fn ($p): string => $p->httpMethod.' '.$p->httpUri, $watch->profiles);
            check(\in_array('GET /orders', $uris, true) && \in_array('GET /orders-fast', $uris, true), 'HTTP meta captures exact method and URI (GET /orders, GET /orders-fast)');

            $slowHttp = null;
            foreach ($watch->profiles as $hp) {
                if ('/orders' === $hp->httpUri) {
                    $slowHttp = $hp;
                }
            }
            check(null !== $slowHttp && 200 === $slowHttp->httpStatus && $slowHttp->nPlusOneCount() >= 2, 'HTTP /orders profile captures 200 status and detects 2 N+1 loops');

            $watchFrame = $watch->renderFrame(128, 34);
            check(str_contains($watchFrame, 'Live Requests') && str_contains($watchFrame, '/orders'), 'WatchApp renders live HTTP request stream TUI cleanly');
            check('stay' === $watch->handleKey('b') && null !== $watch->baseline, 'WatchApp b key marks baseline request for live diffing');
            check('diff' === $watch->handleKey('d'), 'WatchApp d key triggers diff view against marked baseline');
        }
    } finally {
        if (\is_resource($srvProc)) {
            $st = proc_get_status($srvProc);
            $pid = (int) ($st['pid'] ?? 0);
            @proc_terminate($srvProc);
            if ('Windows' === \PHP_OS_FAMILY && $pid > 0) {
                @exec('taskkill /F /T /PID '.$pid.' >NUL 2>&1');
            }
            @proc_close($srvProc);
        }
        foreach (scandir($httpDir) ?: [] as $f) {
            if ('.' !== $f && '..' !== $f) {
                @unlink($httpDir.'/'.$f);
            }
        }
        @rmdir($httpDir);
    }

    // 11. Layout overflow, narrow terminal, search scroll reset, Windows mode con clamp, and native TTY exports
    $tooSmall = DashboardRenderer::renderFrame($state, 65, 18);
    check(str_contains($tooSmall, 'terminal too small (65x18)'), 'narrow terminal (<80x22) renders clean too-small notice instead of wrapping');
    $tooSmallSync = str_contains($tooSmall, "\e[?2026h") && str_contains($tooSmall, "\e[?2026l") && str_contains($tooSmall, "\e[J");
    check($tooSmallSync, 'TUI frames wrap synchronized output (?2026h/l) and clear trailing rows');

    $allFit80 = true;
    foreach ([AppState::TAB_OVERVIEW, AppState::TAB_FLAME, AppState::TAB_SQL, AppState::TAB_DIFF] as $t) {
        $state->tab = $t;
        $f80 = DashboardRenderer::renderFrame($state, 80, 22);
        preg_match_all('/\e\[(\d+);1H([^\e]*(?:\e\[[^HJK]*)*)\e\[K/', $f80, $rowsMatch, \PREG_SET_ORDER);
        if (\count($rowsMatch) > 22) {
            $allFit80 = false;
        }
        foreach ($rowsMatch as $rm) {
            if (\ZendTop\Tui\Ansi::visibleLen($rm[2]) > 80) {
                $allFit80 = false;
            }
        }
    }
    check($allFit80, 'all 4 TUI tabs fit strictly within 80x22 without line wrapping or bottom clipping');

    $state->tab = AppState::TAB_OVERVIEW;
    $state->overviewCursor = 10;
    $state->overviewFuncScroll = 10;
    $app->handleKey($state, '/', 120, 36);
    $app->handleKey($state, 'o', 120, 36);
    check(0 === $state->overviewCursor && 0 === $state->overviewFuncScroll, 'typing in / search resets cursor and scroll to top');
    $app->handleKey($state, 'escape', 120, 36);
    $state->flashMessage = 'keep-me';
    $app->handleKey($state, 'backtab', 120, 36);
    check(AppState::TAB_DIFF === $state->tab, 'Shift+Tab (backtab) cycles tabs backward');

    $scrollbackSize = WindowsTerminalDriver::parseModeConSize("Lines: 9001\nColumns: 120\n");
    check(null !== $scrollbackSize && 120 === $scrollbackSize['cols'] && 30 === $scrollbackSize['rows'], 'WindowsTerminalDriver clamps classic 9001-line scrollback buffer to sane viewport height');

    [, $ttyFnsOut] = runShell([PHP_BINARY, '-d', 'extension='.$ext, '-r', 'echo (int)(function_exists("zendtop_tty_enter") && function_exists("zendtop_tty_leave") && function_exists("zendtop_tty_size") && function_exists("zendtop_tty_read_key") && function_exists("zendtop_discard"));']);
    check('1' === trim($ttyFnsOut), 'zendtop C extension exports native zendtop_tty_* and zendtop_discard primitives');

    // 12. Regression tests for function pointer reuse (includes, closures, same-line closure, OPcache on/off)
    $reuseDir = $tmpDir.'/reuse';
    mkdir($reuseDir, 0777, true);
    for ($i = 1; $i <= 4; $i++) {
        file_put_contents($reuseDir."/inc{$i}.php", "<?php\n\$GLOBALS['inc_sum'] = (\$GLOBALS['inc_sum'] ?? 0) + {$i};\n");
    }
    $reuseScript = $reuseDir.'/driver.php';
    file_put_contents($reuseScript, <<<'PHP'
<?php
$dir = __DIR__;
for ($i = 1; $i <= 4; $i++) {
    include $dir . "/inc{$i}.php";
}

function makeFastClosure(): Closure {
    return static function (): int { return 1 + 1; }; // FAST_CLOSURE_LINE
}
function makeSlowClosure(): Closure {
    return static function (): int { usleep(25000); return 2 + 2; }; // SLOW_CLOSURE_LINE
}
function parentSameLine(): int { return (static fn(): int => 42)(); }
function fastH(): int { return 1; }
function slowH(): int { usleep(15000); return 2; }

$c1 = makeFastClosure();
$c1();
unset($c1);
$c2 = makeSlowClosure();
$c2();
unset($c2);
parentSameLine();
$t1 = static fn(): int => fastH(); $t2 = static fn(): int => slowH();
$t1(); unset($t1); $t2(); unset($t2);

for ($i = 0; $i < 2; $i++) {
    $encode = json_encode(...);
    $json = $encode([$i]);
    unset($encode);
    $decode = json_decode(...);
    $decode($json);
    unset($decode);
}
PHP);

    $opcacheModes = [0];
    if (\extension_loaded('Zend OPcache')) {
        $opcacheModes[] = 1;
    }
    foreach ($opcacheModes as $opMode) {
        $reuseOut = $tmpDir."/reuse-op{$opMode}.ztp";
        $cmd = [PHP_BINARY, '-d', 'extension='.$ext, '-d', 'zendtop.trigger=', '-d', "opcache.enable_cli={$opMode}", $reuseScript];
        [$rcR] = runShell($cmd, ['ZENDTOP_OUT' => $reuseOut]);
        $pReuse = ProfileLoader::loadFile($reuseOut);
        $incSeen = [];
        $slowLine = null;
        $fastLine = null;
        $parentFound = false;
        $sameLineClosureFound = false;
        $twinLineClosures = 0;
        foreach ($pReuse->funcs as $fn) {
            if (preg_match('/^\{main:(inc[1-4]\.php)\}$/', $fn->name, $m)) {
                $incSeen[$m[1]] = true;
            }
            if ($fn->file === realpath($reuseScript) || basename($fn->file) === 'driver.php') {
                if ('parentSameLine' === $fn->name) {
                    $parentFound = true;
                } elseif (str_contains($fn->name, 'closure')) {
                    if ($fn->line === 8) {
                        $fastLine = $fn;
                    } elseif ($fn->line === 11) {
                        $slowLine = $fn;
                    } elseif ($fn->line === 13) {
                        $sameLineClosureFound = true;
                    } elseif ($fn->line === 24) {
                        $twinLineClosures++;
                    }
                }
            }
        }
        check(
            0 === $rcR && 4 === \count($incSeen),
            "all 4 included files stay distinct despite op_array pointer reuse (opcache={$opMode})",
        );
        check(
            null !== $fastLine && null !== $slowLine && $slowLine->inclNs >= 15_000_000 && $fastLine->inclNs < 10_000_000,
            "slow closure is blamed on its own line, not a reused closure pointer (opcache={$opMode})",
        );
        check(
            $parentFound && $sameLineClosureFound && 2 === $twinLineClosures,
            "same-line closures stay distinct from parent and from each other (opcache={$opMode})",
        );
        $calls = array_column($pReuse->funcs, 'calls', 'name');
        check(
            2 === ($calls['json_encode'] ?? 0) && 2 === ($calls['json_decode'] ?? 0),
            "first-class internal callables keep separate call counts after pointer reuse (opcache={$opMode})",
        );
    }

    // 13. Generator called once counts as 1 call, not 1,001 calls
    $genScript = $tmpDir.'/gen_test.php';
    $genOut = $tmpDir.'/gen_test.ztp';
    file_put_contents($genScript, <<<'PHP'
<?php
function genThousand(): Generator {
    for ($i = 0; $i < 1000; $i++) {
        yield $i;
    }
}
$sum = 0;
foreach (genThousand() as $v) {
    $sum += $v;
}
foreach (genThousand() as $v) {
    $sum += $v;
}
echo $sum;
PHP);
    [$rcG, $outG] = runShell([PHP_BINARY, '-d', 'extension='.$ext, '-d', 'zendtop.trigger=', $genScript], ['ZENDTOP_OUT' => $genOut]);
    $pGen = ProfileLoader::loadFile($genOut);
    $genStat = null;
    foreach ($pGen->funcs as $fn) {
        if ('genThousand' === $fn->name) {
            $genStat = $fn;
        }
    }
    check(0 === $rcG && '999000' === trim($outG) && null !== $genStat && 2 === $genStat->calls, 'generator invoked twice with 1,000 yields each counts as 2 calls (not 2,002)');

    // 14. SQL caller attribution skips vendor/ and wp-includes/ DB wrappers + double-quoted identifiers
    $sqlAppDir = $tmpDir.'/sql-app';
    mkdir($sqlAppDir.'/vendor/fake-orm', 0777, true);
    mkdir($sqlAppDir.'/wp-includes', 0777, true);
    mkdir($sqlAppDir.'/app', 0777, true);
    file_put_contents($sqlAppDir.'/vendor/fake-orm/Connection.php', <<<'PHP'
<?php
final class FakeOrmConnection {
    public function __construct(private PDO $pdo) {}
    public function select(string $sql): array {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute();
        return $stmt->fetchAll();
    }
}
PHP);
    file_put_contents($sqlAppDir.'/wp-includes/class-wpdb.php', <<<'PHP'
<?php
final class FakeWpdb {
    public function __construct(private PDO $pdo) {}
    public function get_results(string $sql): array {
        return $this->pdo->query($sql)->fetchAll();
    }
}
PHP);
    file_put_contents($sqlAppDir.'/app/OrderController.php', <<<'PHP'
<?php
require __DIR__ . '/../vendor/fake-orm/Connection.php';
require __DIR__ . '/../wp-includes/class-wpdb.php';

$pdo = new PDO('sqlite::memory:');
$pdo->exec('CREATE TABLE "users" ("id" INTEGER, "email" TEXT)');
$pdo->exec('CREATE TABLE "posts" ("id" INTEGER, "user_id" INTEGER)');
$pdo->exec("INSERT INTO \"users\" VALUES (1, 'secret-user@example.com')");
$pdo->exec('INSERT INTO "posts" VALUES (10, 1)');

$orm = new FakeOrmConnection($pdo);
$wpdb = new FakeWpdb($pdo);

function loadDashboard(FakeOrmConnection $orm, FakeWpdb $wpdb): void {
    for ($i = 1; $i <= 5; $i++) {
        $orm->select('SELECT * FROM "users" WHERE "users"."id" = ' . $i . " AND \"email\" = 'secret-user@example.com'");
    }
    for ($i = 1; $i <= 5; $i++) {
        $wpdb->get_results('SELECT * FROM "posts" WHERE "posts"."user_id" = ' . $i);
    }
}
loadDashboard($orm, $wpdb);
PHP);
    $sqlAppOut = $tmpDir.'/sql-app.ztp';
    [$rcSql] = runShell([PHP_BINARY, '-d', 'extension='.$ext, '-d', 'zendtop.trigger=', $sqlAppDir.'/app/OrderController.php'], ['ZENDTOP_OUT' => $sqlAppOut]);
    $pSqlApp = ProfileLoader::loadFile($sqlAppOut);
    $groupsApp = $pSqlApp->sqlGroups();
    $usersGroup = null;
    $postsGroup = null;
    foreach ($groupsApp as $g) {
        if (str_contains($g->normalizedSql, '"users"') && str_contains($g->normalizedSql, 'SELECT')) {
            $usersGroup = $g;
        }
        if (str_contains($g->normalizedSql, '"posts"') && str_contains($g->normalizedSql, 'SELECT')) {
            $postsGroup = $g;
        }
    }
    check(
        0 === $rcSql
        && null !== $usersGroup && null !== $postsGroup
        && 'loadDashboard' === $usersGroup->caller
        && 'OrderController.php' === basename($usersGroup->file)
        && 'loadDashboard' === $postsGroup->caller
        && 'OrderController.php' === basename($postsGroup->file),
        'SQL caller skips vendor/ and wp-includes/ DB wrappers and blames app/OrderController.php',
    );
    check(
        null !== $usersGroup && null !== $postsGroup
        && 5 === $usersGroup->count && 5 === $postsGroup->count
        && $usersGroup->normalizedSql !== $postsGroup->normalizedSql,
        'QueryNormalizer preserves double-quoted table/column identifiers and keeps "users" and "posts" distinct',
    );

    // 15. HTML export omits raw SQL samples and handles 350-deep recursion
    $htmlNoLeak = HtmlFlamegraphExporter::export($pSqlApp);
    check(
        !str_contains($htmlNoLeak, 'secret-user@example.com') && !str_contains($htmlNoLeak, '"sample"'),
        'HtmlFlamegraphExporter omits raw SQL samples and masks single-quoted literals',
    );

    $deepScript = $tmpDir.'/deep_rec.php';
    $deepOut = $tmpDir.'/deep_rec.ztp';
    file_put_contents($deepScript, <<<'PHP'
<?php
function deepRec(int $n): int {
    return $n <= 0 ? 1 : deepRec($n - 1);
}
echo deepRec(350);
PHP);
    [$rcDeep] = runShell([PHP_BINARY, '-d', 'extension='.$ext, '-d', 'zendtop.trigger=', $deepScript], ['ZENDTOP_OUT' => $deepOut]);
    $pDeep = ProfileLoader::loadFile($deepOut);
    $deepHtml = HtmlFlamegraphExporter::export($pDeep);
    check(0 === $rcDeep && str_contains($deepHtml, '"nodes":[') && str_contains($deepHtml, 'deepRec'), 'HtmlFlamegraphExporter handles 350-deep recursion without stack depth crash');

    // 16. Invalid UTF-8 bytes in SQL do not corrupt the .ztp profile
    $badUtf8Script = $tmpDir.'/bad_utf8.php';
    $badUtf8Out = $tmpDir.'/bad_utf8.ztp';
    file_put_contents($badUtf8Script, <<<'PHP'
<?php
$pdo = new PDO('sqlite::memory:');
$pdo->exec('CREATE TABLE blobs (val BLOB)');
$bad = "\x80\xff\xc0\xaf\xed\xa0\x80";
$pdo->exec("INSERT INTO blobs VALUES ('" . $bad . "')");
PHP);
    [$rcUtf] = runShell([PHP_BINARY, '-d', 'extension='.$ext, '-d', 'zendtop.trigger=', $badUtf8Script], ['ZENDTOP_OUT' => $badUtf8Out]);
    $pUtf = ProfileLoader::loadFile($badUtf8Out);
    $htmlUtf = HtmlFlamegraphExporter::export($pUtf);
    check(0 === $rcUtf && 2 === $pUtf->totalSql && '' !== $htmlUtf, 'non-UTF-8 binary bytes in SQL produce valid readable .ztp and HTML');

    // 17. Child processes spawned under `zendtop run` (like `php artisan test` -> phpunit) are profiled and merged
    $childScript = $tmpDir.'/child_worker.php';
    $parentScript = $tmpDir.'/parent_runner.php';
    $childMergedOut = $tmpDir.'/child_merged.ztp';
    file_put_contents($childScript, <<<'PHP'
<?php
function childHotWorker(): void {
    $pdo = new PDO('sqlite::memory:');
    $pdo->exec('CREATE TABLE items (id INT)');
    for ($i = 1; $i <= 6; $i++) {
        $pdo->query('SELECT * FROM items WHERE id = ' . $i)->fetchAll();
    }
}
childHotWorker();
echo "CHILD_OK\n";
PHP);
    file_put_contents($parentScript, "<?php\n\$out = [];\n\$rc = 0;\nexec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(" . var_export($childScript, true) . "), \$out, \$rc);\necho implode(\"\\n\", \$out) . \"\\n\";\nexit(\$rc);\n");
    $oldUmask = umask(0022);
    try {
        [$rcChild, $outChild] = runShell([PHP_BINARY, $bin, 'run', '--summary', '-o', $childMergedOut, '--', PHP_BINARY, $parentScript]);
    } finally {
        umask($oldUmask);
    }
    $pChildMerged = ProfileLoader::loadFile($childMergedOut);
    $foundChildFn = false;
    foreach ($pChildMerged->funcs as $fn) {
        if ('childHotWorker' === $fn->name) {
            $foundChildFn = true;
        }
    }
    check(
        0 === $rcChild && str_contains($outChild, 'CHILD_OK') && $pChildMerged->processes >= 2 && $foundChildFn && $pChildMerged->nPlusOneCount() >= 1,
        'CLI `zendtop run` profiles spawned PHP child processes and merges their functions and SQL N+1s',
    );
    if ('Windows' !== \PHP_OS_FAMILY) {
        check(0640 === (fileperms($childMergedOut) & 0777), 'merged profile uses the same 0640 mode as native profiles');
        $oldUmask = umask(0077);
        try {
            ProfileLoader::mergeFilesToFile([$edgeFile, $sqlAppOut], $childMergedOut);
        } finally {
            umask($oldUmask);
        }
        clearstatcache(true, $childMergedOut);
        check(0600 === (fileperms($childMergedOut) & 0777), 'replacing a merged profile respects a stricter umask');
    }

    $badOutput = $tmpDir.'/output-directory';
    mkdir($badOutput);
    $beforeSave = scandir($tmpDir);
    [$rcSave, , $errSave] = runShell([PHP_BINARY, $bin, 'run', '--summary', '-o', $badOutput, '--', PHP_BINARY, $parentScript]);
    check(
        1 === $rcSave && str_contains($errSave, 'could not merge captured profiles') && $beforeSave === scandir($tmpDir),
        'CLI reports failed profile saves and removes the temporary file',
    );

    // A target run with -n ignores the INI file that loaded zendtop for the CLI.
    $scanDir = $tmpDir.'/preloaded';
    mkdir($scanDir);
    file_put_contents($scanDir.'/zendtop.ini', 'extension="'.$ext.'"');
    $noIniOut = $tmpDir.'/no-ini.ztp';
    [$rcNoIni] = runShell(
        [PHP_BINARY, $bin, 'run', '--summary', '-o', $noIniOut, '--', PHP_BINARY, '-n', '-r', 'echo PHP_VERSION;'],
        ['PHP_INI_SCAN_DIR' => $scanDir],
    );
    check(0 === $rcNoIni && is_file($noIniOut), 'run loads zendtop for php -n even when the CLI has it in php.ini');

    // 18. Security: zendtop.* INI directives are PHP_INI_SYSTEM (cannot be overridden by ini_set / .user.ini)
    [$rcIni, $outIni] = runShell([
        PHP_BINARY, '-d', 'extension='.$ext, '-d', 'zendtop.trigger=sys-secret',
        '-r', '$a = ini_get_all("zendtop"); $r = ini_set("zendtop.trigger", ""); echo json_encode(["ret" => $r, "val" => ini_get("zendtop.trigger"), "acc" => array_map(fn($x) => $x["access"], $a)]);',
    ]);
    $iniCheck = json_decode(trim($outIni), true);
    check(
        0 === $rcIni
        && false === ($iniCheck['ret'] ?? true)
        && 'sys-secret' === ($iniCheck['val'] ?? '')
        && 4 === ($iniCheck['acc']['zendtop.trigger'] ?? 0)
        && 4 === ($iniCheck['acc']['zendtop.output'] ?? 0)
        && 4 === ($iniCheck['acc']['zendtop.output_dir'] ?? 0)
        && 4 === ($iniCheck['acc']['zendtop.all_internals'] ?? 0)
        && 4 === ($iniCheck['acc']['zendtop.internals'] ?? 0),
        'all zendtop.* INI settings are PHP_INI_SYSTEM (blocking .user.ini and ini_set overrides)',
    );

    // 19. Security: SHA256SUMS verification accepts valid hash and rejects tampered/missing assets
    $fakeBytes = str_repeat("ELF-BINARY-PAYLOAD", 300);
    $goodHash = hash('sha256', $fakeBytes);
    $sumsDoc = "{$goodHash}  zendtop-php8.4-linux-x86_64.so\n";
    check(
        \ZendTop\Cli\Application::verifyAssetChecksum($fakeBytes, $sumsDoc, 'zendtop-php8.4-linux-x86_64.so')
        && !\ZendTop\Cli\Application::verifyAssetChecksum($fakeBytes.'X', $sumsDoc, 'zendtop-php8.4-linux-x86_64.so')
        && !\ZendTop\Cli\Application::verifyAssetChecksum($fakeBytes, $sumsDoc, 'other.so'),
        'prebuilt binary checksum verification validates SHA256SUMS and rejects tampered or missing entries',
    );

    // Winsock can let the development server reuse another listener's port.
    if ('Windows' !== \PHP_OS_FAMILY) {
        $listener = stream_socket_server('tcp://127.0.0.1:0');
        try {
            $occupiedPort = parse_url('tcp://'.stream_socket_get_name($listener, false), PHP_URL_PORT);
            [$rcBusy, $outBusy, $errBusy] = runShell([PHP_BINARY, $bin, 'serve', '--port='.$occupiedPort]);
            check(
                1 === $rcBusy && !str_contains($outBusy, 'listening') && str_contains($errBusy, 'failed to start'),
                '`zendtop serve` reports an occupied port instead of announcing a different server',
            );
        } finally {
            fclose($listener);
        }
    }

    // 20. `zendtop serve` router handles /admin/ index.php cleanly and skips static .css files
    $serveDoc = $tmpDir.'/serve-doc';
    $serveOutDir = $tmpDir.'/serve-profiles';
    mkdir($serveDoc.'/admin', 0777, true);
    mkdir($serveOutDir, 0777, true);
    file_put_contents($serveDoc.'/index.php', "<?php echo 'ROOT-INDEX';");
    file_put_contents($serveDoc.'/admin/index.php', "<?php echo 'ADMIN-INDEX';");
    file_put_contents($serveDoc.'/style.css', 'body { color: #333; }');
    $serveRouter = $serveOutDir.'/.router.php';
    file_put_contents($serveRouter, \ZendTop\Cli\Application::buildServeRouterCode($serveDoc, $serveDoc.'/index.php'));

    $servePort = random_int(23000, 39000);
    $serveProc = proc_open(
        [PHP_BINARY, '-d', 'extension="'.$ext.'"', '-d', 'zendtop.output=', '-d', 'zendtop.output_dir="'.$serveOutDir.'"', '-d', 'zendtop.trigger=', '-S', "127.0.0.1:{$servePort}", '-t', $serveDoc, $serveRouter],
        [0 => ['file', $nullDev, 'r'], 1 => ['file', $nullDev, 'w'], 2 => ['file', $nullDev, 'w']],
        $servePipes,
        $serveDoc,
        array_merge(getenv(), ['ZENDTOP_OUT_DIR' => $serveOutDir]),
    );
    try {
        $serveReady = false;
        for ($try = 0; $try < 40; $try++) {
            $sock = @fsockopen('127.0.0.1', $servePort, $errno, $errstr, 0.05);
            if (\is_resource($sock)) {
                fclose($sock);
                $serveReady = true;
                break;
            }
            usleep(50_000);
        }
        if ($serveReady) {
            $cssBody = @file_get_contents("http://127.0.0.1:{$servePort}/style.css");
            usleep(100_000);
            $afterCssCount = \count(glob($serveOutDir.'/*.ztp') ?: []);

            $noSlashBody = @file_get_contents("http://127.0.0.1:{$servePort}/admin");
            $adminBody = @file_get_contents("http://127.0.0.1:{$servePort}/admin/");
            $prettyBody = @file_get_contents("http://127.0.0.1:{$servePort}/orders/123");
            usleep(120_000);
            $afterPhpCount = \count(glob($serveOutDir.'/*.ztp') ?: []);

            check('body { color: #333; }' === $cssBody && 0 === $afterCssCount, '`zendtop serve` serves static .css without writing a .ztp profile');
            check('ADMIN-INDEX' === $noSlashBody && 'ADMIN-INDEX' === $adminBody && 'ROOT-INDEX' === $prettyBody, '`zendtop serve` routes /admin and /admin/ to admin/index.php and pretty URLs to root index.php');
            check(3 === $afterPhpCount, '`zendtop serve` profiles PHP directory indexes with and without a trailing slash');
        } else {
            check(false, '`zendtop serve` router test server booted');
        }
    } finally {
        if (\is_resource($serveProc)) {
            $st = proc_get_status($serveProc);
            $pid = (int) ($st['pid'] ?? 0);
            @proc_terminate($serveProc);
            if ('Windows' === \PHP_OS_FAMILY && $pid > 0) {
                @exec('taskkill /F /T /PID '.$pid.' >NUL 2>&1');
            }
            @proc_close($serveProc);
        }
    }

    // 21. WatchApp stays low-memory when opening a directory with 600 profiles
    $bulkDir = $tmpDir.'/bulk-watch';
    mkdir($bulkDir, 0777, true);
    $sampleZtpBytes = (string) file_get_contents($slowFile);
    for ($i = 0; $i < 600; $i++) {
        file_put_contents(sprintf('%s/%04d-req.ztp', $bulkDir, $i), $sampleZtpBytes);
    }
    $memBefore = memory_get_usage(false);
    $bulkWatch = new WatchApp($dummyDriver, $bulkDir, 'watch', $bulkDir, 'hint');
    $bulkAdded = $bulkWatch->pollDirectory();
    $memDeltaMb = (memory_get_usage(false) - $memBefore) / (1024 * 1024);
    $inspected = $bulkWatch->loadFullProfile($bulkWatch->profiles[0]);
    check(
        200 === $bulkAdded && 200 === \count($bulkWatch->profiles) && $memDeltaMb < 20.0 && null !== $inspected && $inspected->totalSql > 0,
        sprintf('WatchApp loads 600-profile dir into 200 lightweight entries (%.2f MB retained) and inspects on demand', $memDeltaMb),
    );

    // 22. UI visibility regressions: 256-color fallback (macOS Terminal.app) and 80x24 no-clipping across all screens
    \ZendTop\Tui\Ansi::setTrueColor(false);
    $state->tab = AppState::TAB_OVERVIEW;
    $frame256 = DashboardRenderer::renderFrame($state, 120, 34);
    \ZendTop\Tui\Ansi::setTrueColor(true);
    check(
        str_contains($frame256, "\e[38;5;") && str_contains($frame256, "\e[48;5;") && !str_contains($frame256, '38;2;') && !str_contains($frame256, '48;2;'),
        'Ansi 256-color fallback emits only 38;5/48;5 sequences for non-TrueColor terminals (macOS Terminal.app)',
    );

    $state->tab = AppState::TAB_OVERVIEW;
    $state->overviewCursor = 0;
    $ov80 = \ZendTop\Tui\Ansi::strip(DashboardRenderer::renderFrame($state, 80, 24));
    $state->tab = AppState::TAB_FLAME;
    $fl80 = \ZendTop\Tui\Ansi::strip(DashboardRenderer::renderFrame($state, 80, 24));
    $state->tab = AppState::TAB_SQL;
    $sq80 = \ZendTop\Tui\Ansi::strip(DashboardRenderer::renderFrame($state, 80, 24));
    $state->tab = AppState::TAB_DIFF;
    $df80 = \ZendTop\Tui\Ansi::strip(DashboardRenderer::renderFrame($state, 80, 24));
    $wa80 = \ZendTop\Tui\Ansi::strip($bulkWatch->renderFrame(80, 24));
    check(
        str_contains($ov80, 'Executed 300x') && str_contains($ov80, 'Quit')
        && str_contains($fl80, 'Quit')
        && str_contains($sq80, 'N+1 loop:') && str_contains($sq80, 'Quit')
        && str_contains($df80, 'Alloc Δ') && str_contains($df80, 'Quit')
        && str_contains($wa80, 'Issues') && str_contains($wa80, 'N+1(2)') && str_contains($wa80, 'Quit'),
        'all 5 TUI screens keep Recommendation, Diagnosis, Alloc Δ, Issues badge, and q Quit visible at 80x24',
    );

    // 23. Version string stays in sync across Application.php, ext/php_zendtop.h, and install.sh
    $appVer = \ZendTop\Cli\Application::VERSION;
    $hdrContent = (string) file_get_contents($root.'/ext/php_zendtop.h');
    $instContent = (string) file_get_contents($root.'/install.sh');
    check(
        str_contains($hdrContent, '#define PHP_ZENDTOP_VERSION "'.$appVer.'"')
        && str_contains($instContent, 'VERSION="${ZENDTOP_VERSION:-v'.$appVer.'}"'),
        "version {$appVer} matches across Application.php, ext/php_zendtop.h, and install.sh",
    );

    // 24. PHP_INI_SYSTEM output_dir takes precedence over ZENDTOP_OUT / ZENDTOP_ALL_INTERNALS env vars
    $iniPrecDir = $tmpDir.'/ini-prec-dir';
    mkdir($iniPrecDir, 0700, true);
    $envHijackOut = $tmpDir.'/env-hijack.ztp';
    $precEnv = getenv();
    $precEnv['ZENDTOP_OUT'] = $envHijackOut;
    $precEnv['ZENDTOP_ALL_INTERNALS'] = '1';
    $precEnv['ZENDTOP_INTERNALS'] = 'ob_start';
    $precProc = proc_open(
        [
            PHP_BINARY,
            '-d', 'extension="'.$ext.'"',
            '-d', 'zendtop.output=',
            '-d', 'zendtop.output_dir="'.$iniPrecDir.'"',
            '-d', 'zendtop.all_internals=0',
            '-r', 'ob_start(); $x = strlen("hello"); ob_end_clean(); echo $x;',
        ],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $precPipes,
        $root,
        $precEnv,
    );
    $precExit = -1;
    if (\is_resource($precProc)) {
        fclose($precPipes[0]);
        stream_get_contents($precPipes[1]);
        fclose($precPipes[1]);
        stream_get_contents($precPipes[2]);
        fclose($precPipes[2]);
        $precExit = proc_close($precProc);
    }
    $iniPrecFiles = glob($iniPrecDir.'/*.ztp') ?: [];
    $iniPrecProfile = [] !== $iniPrecFiles ? ProfileLoader::loadFile($iniPrecFiles[0]) : null;
    $hasStrlen = false;
    $hasObStart = false;
    if (null !== $iniPrecProfile) {
        foreach ($iniPrecProfile->funcs as $fn) {
            if ('strlen' === $fn->name) {
                $hasStrlen = true;
            }
            if ('ob_start' === $fn->name) {
                $hasObStart = true;
            }
        }
    }
    check(
        0 === $precExit && !is_file($envHijackOut) && 1 === \count($iniPrecFiles) && !$hasStrlen && !$hasObStart,
        'PHP_INI_SYSTEM zendtop.output_dir blocks ZENDTOP_OUT, ZENDTOP_ALL_INTERNALS, and ZENDTOP_INTERNALS env overrides',
    );

    // 25. Native output writer refuses to follow symlinks (POSIX O_NOFOLLOW)
    if ('Windows' !== \PHP_OS_FAMILY) {
        $symTarget = $tmpDir.'/symlink-target.txt';
        $symLink = $tmpDir.'/symlink-out.ztp';
        file_put_contents($symTarget, 'ORIGINAL_SECRET');
        symlink($symTarget, $symLink);
        [$symCode] = runShell([
            PHP_BINARY,
            '-d', 'extension="'.$ext.'"',
            '-d', 'zendtop.output="'.$symLink.'"',
            '-r', 'echo "ok";',
        ]);
        check(
            0 === $symCode && 'ORIGINAL_SECRET' === file_get_contents($symTarget),
            'native output writer refuses to overwrite files through symlinks (O_NOFOLLOW)',
        );
    }

    // 26. Destroyed fiber slots are reused cleanly without O(N^2) blowup
    $fiberOut = $tmpDir.'/fiber-reuse.ztp';
    $fiberScript = $tmpDir.'/fiber_reuse.php';
    file_put_contents($fiberScript, <<<'PHP'
<?php
function fiberBody(): int {
    Fiber::suspend(1);
    return 2;
}
for ($i = 0; $i < 2000; $i++) {
    $f = new Fiber(fiberBody(...));
    $f->start();
    $f->resume();
}
PHP);
    [$fiberCode] = runShell([
        PHP_BINARY,
        '-d', 'extension="'.$ext.'"',
        '-d', 'zendtop.output="'.$fiberOut.'"',
        $fiberScript,
    ]);
    $fiberProf = 0 === $fiberCode && is_file($fiberOut) ? ProfileLoader::loadFile($fiberOut) : null;
    $fiberBodyCalls = 0;
    if (null !== $fiberProf) {
        foreach ($fiberProf->funcs as $fn) {
            if ('fiberBody' === $fn->name) {
                $fiberBodyCalls = $fn->calls;
            }
        }
    }
    check(
        null !== $fiberProf && 2000 === $fiberBodyCalls,
        '2,000 created and destroyed fibers record exact call counts with reused stack slots',
    );

    // 27. `zendtop serve` router serves Laravel-style public/storage symlinks while blocking traversal and symlinked PHP
    if ('Windows' !== \PHP_OS_FAMILY) {
        $symApp = $tmpDir.'/laravel-sym-app';
        $symPub = $symApp.'/public';
        $symStorage = $symApp.'/storage/app/public';
        $symOutDir = $tmpDir.'/laravel-sym-out';
        mkdir($symPub, 0777, true);
        mkdir($symStorage, 0777, true);
        mkdir($symOutDir, 0700, true);
        file_put_contents($symApp.'/secret.txt', 'TOP_SECRET');
        file_put_contents($symStorage.'/hello.txt', 'STORAGE_ASSET_OK');
        file_put_contents($symStorage.'/evil.php', '<?php echo "SYMLINK_PHP_RAN";');
        symlink($symStorage, $symPub.'/storage');
        file_put_contents($symPub.'/index.php', '<?php echo "LARAVEL:" . ($_SERVER["REQUEST_URI"] ?? "");');
        $symRouter = $tmpDir.'/laravel-sym-router.php';
        file_put_contents($symRouter, \ZendTop\Cli\Application::buildServeRouterCode($symPub, $symPub.'/index.php'));

        $symSock = @stream_socket_server('tcp://127.0.0.1:0', $eno, $estr);
        $symPort = 18987;
        if (\is_resource($symSock)) {
            $sn = stream_socket_get_name($symSock, false);
            if (\is_string($sn) && preg_match('/:(\d+)$/', $sn, $sm)) {
                $symPort = (int) $sm[1];
            }
            fclose($symSock);
        }
        $symProc = proc_open(
            [
                PHP_BINARY,
                '-d', 'extension='.$ext,
                '-d', 'zendtop.output=',
                '-d', 'zendtop.output_dir='.$symOutDir,
                '-d', 'zendtop.trigger=',
                '-S', "127.0.0.1:{$symPort}",
                '-t', $symPub,
                $symRouter,
            ],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $symPipes,
            $symApp,
        );
        try {
            $symReady = false;
            $deadline = microtime(true) + 4.0;
            while (microtime(true) < $deadline) {
                $probe = @fsockopen('127.0.0.1', $symPort, $pe, $ps, 0.2);
                if (\is_resource($probe)) {
                    fclose($probe);
                    $symReady = true;
                    break;
                }
                usleep(50_000);
            }
            if ($symReady) {
                $assetBody = @file_get_contents("http://127.0.0.1:{$symPort}/storage/hello.txt");
                usleep(100_000);
                $countAfterAsset = \count(glob($symOutDir.'/*.ztp') ?: []);

                $trav1 = @file_get_contents("http://127.0.0.1:{$symPort}/%2e%2e/secret.txt");
                $trav2 = @file_get_contents("http://127.0.0.1:{$symPort}/storage/%2e%2e/%2e%2e/secret.txt");
                $symPhp = @file_get_contents("http://127.0.0.1:{$symPort}/storage/evil.php");

                check(
                    'STORAGE_ASSET_OK' === $assetBody && 0 === $countAfterAsset,
                    '`zendtop serve` serves Laravel public/storage symlink assets without writing a .ztp profile',
                );
                check(
                    is_string($trav1) && str_starts_with($trav1, 'LARAVEL:')
                    && is_string($trav2) && str_starts_with($trav2, 'LARAVEL:')
                    && is_string($symPhp) && str_starts_with($symPhp, 'LARAVEL:'),
                    '`zendtop serve` blocks path traversal and refuses direct execution of symlinked PHP outside docroot',
                );
            } else {
                check(false, '`zendtop serve` symlink test server booted');
            }
        } finally {
            if (\is_resource($symProc)) {
                @proc_terminate($symProc);
                @proc_close($symProc);
            }
        }
    }

    // 28. `zendtop serve` uses 0700 watch dir and cleans up child php -S + temp dir on SIGTERM
    if ('Windows' !== \PHP_OS_FAMILY && \function_exists('pcntl_signal') && \function_exists('posix_kill')) {
        $sigDocroot = $tmpDir.'/sig-serve-docroot';
        mkdir($sigDocroot, 0777, true);
        file_put_contents($sigDocroot.'/index.php', '<?php echo "OK";');
        $sigSock = @stream_socket_server('tcp://127.0.0.1:0', $eno, $estr);
        $sigPort = 18988;
        if (\is_resource($sigSock)) {
            $sn = stream_socket_get_name($sigSock, false);
            if (\is_string($sn) && preg_match('/:(\d+)$/', $sn, $sm)) {
                $sigPort = (int) $sm[1];
            }
            fclose($sigSock);
        }
        $sigStdout = $tmpDir.'/sig-serve.stdout';
        $sigStderr = $tmpDir.'/sig-serve.stderr';
        $sigProc = proc_open(
            [PHP_BINARY, $root.'/bin/zendtop', 'serve', '--port='.$sigPort, '--docroot='.$sigDocroot],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $sigStdout, 'w'], 2 => ['file', $sigStderr, 'w']],
            $sigPipes,
            $root,
        );
        $sigWatchDir = null;
        $sigDirMode = 0;
        if (\is_resource($sigProc)) {
            $deadline = microtime(true) + 4.0;
            while (microtime(true) < $deadline) {
                $outStr = is_file($sigStdout) ? (string) file_get_contents($sigStdout) : '';
                if (preg_match('/dir:\s+([^)]+)\)/', $outStr, $dm)) {
                    $sigWatchDir = $dm[1];
                    clearstatcache(true, $sigWatchDir);
                    $sigDirMode = is_dir($sigWatchDir) ? (fileperms($sigWatchDir) & 0777) : 0;
                    break;
                }
                usleep(50_000);
            }
            $st = proc_get_status($sigProc);
            if (!empty($st['pid'])) {
                posix_kill((int) $st['pid'], \SIGTERM);
            }
            $exitDeadline = microtime(true) + 3.0;
            while (microtime(true) < $exitDeadline && proc_get_status($sigProc)['running']) {
                usleep(50_000);
            }
            @proc_close($sigProc);
        }
        if (null !== $sigWatchDir) {
            clearstatcache(true, $sigWatchDir);
        }
        $portReleased = false;
        $rebind = @stream_socket_server("tcp://127.0.0.1:{$sigPort}", $reErr, $reStr);
        if (\is_resource($rebind)) {
            $portReleased = true;
            fclose($rebind);
        }
        check(
            null !== $sigWatchDir && 0700 === $sigDirMode && !is_dir($sigWatchDir) && $portReleased,
            '`zendtop serve` uses 0700 temp dir and cleanly shuts down php -S + removes temp dir on SIGTERM',
        );
    }

    // 29. Single-process `zendtop run -o <unwritable>` fails cleanly without uncaught exception
    $badSingleOut = $tmpDir.'/no-such-dir-xyz/single.ztp';
    [$badSingleCode, , $badSingleErr] = runShell([
        PHP_BINARY, $root.'/bin/zendtop', 'run', '--summary', '-o', $badSingleOut,
        '--', PHP_BINARY, '-r', 'echo "done";',
    ]);
    check(
        0 !== $badSingleCode && str_contains($badSingleErr, 'could not save profile') && !str_contains($badSingleErr, 'Uncaught RuntimeException'),
        'single-process `zendtop run -o` reports save errors cleanly without uncaught RuntimeException',
    );

    // 30. Compiled Laravel Blade views resolve back to their original .blade.php path in SQL & Diagnostics
    $bladeDir = $tmpDir.'/storage/framework/views';
    mkdir($bladeDir, 0777, true);
    $compiledBlade = $bladeDir.'/5a228707163a0bb65255371f982a3ae3.php';
    file_put_contents($compiledBlade, "<?php foreach (\$orders as \$o) { echo \$o->user->name; } ?>\n<?php /**PATH /var/www/app/resources/views/orders/index.blade.php ENDPATH**/ ?>\n");
    $bladeEvents = [];
    for ($i = 0; $i < 10; $i++) {
        $bladeEvents[] = new \ZendTop\Profile\SqlEvent(
            sql: 'select * from "users" where "users"."id" = ? limit 1',
            ns: 50_000,
            alloc: 128,
            caller: '{main:5a228707163a0bb65255371f982a3ae3.php}',
            file: $compiledBlade,
            line: 1,
        );
    }
    $bladeProfile = new \ZendTop\Profile\Profile(
        sourcePath: $tmpDir.'/blade.ztp',
        phpVersion: PHP_VERSION,
        sapi: 'cli-server',
        script: '/index.php',
        startedAt: time(),
        wallNs: 5_000_000,
        peakMemBytes: 1_048_576,
        totalCalls: 100,
        totalSql: 10,
        totalSqlNs: 500_000,
        sqlDropped: 0,
        funcs: [],
        nodes: [],
        roots: [],
        sqlEvents: $bladeEvents,
    );
    $bladeGroups = $bladeProfile->sqlGroups();
    $bladeDiags = $bladeProfile->diagnostics();
    check(
        isset($bladeGroups[0], $bladeDiags[0])
        && 'orders/index.blade.php (compiled:1)' === $bladeGroups[0]->shortCallsite()
        && 'orders/index.blade.php' === $bladeDiags[0]->title,
        'compiled Laravel Blade views resolve to original .blade.php path in SQL Detective and Diagnostics',
    );

    // 31. SourceSnippet invalidates cache when file changes on disk, and WatchApp prunes deleted seenFiles
    $livePhp = $tmpDir.'/live_edit.php';
    file_put_contents($livePhp, "<?php\n\$v = 'BEFORE_EDIT';\n");
    $snipBefore = SourceSnippet::read($livePhp, 2, 0, 0);
    file_put_contents($livePhp, "<?php\n\$v = 'AFTER_EDIT_LONGER_VALUE';\n");
    touch($livePhp, time() + 2);
    $snipAfter = SourceSnippet::read($livePhp, 2, 0, 0);
    check(
        isset($snipBefore[0], $snipAfter[0])
        && str_contains($snipBefore[0]['code'], 'BEFORE_EDIT')
        && str_contains($snipAfter[0]['code'], 'AFTER_EDIT_LONGER_VALUE'),
        'SourceSnippet refreshes cached source lines when a PHP file is edited during `zendtop serve`',
    );

    $rotDir = $tmpDir.'/rot-watch';
    mkdir($rotDir, 0700, true);
    file_put_contents($rotDir.'/001.ztp', $sampleZtpBytes);
    file_put_contents($rotDir.'/002.ztp', $sampleZtpBytes);
    $rotWatch = new WatchApp($dummyDriver, $rotDir, 'watch', $rotDir, 'hint');
    $rotWatch->pollDirectory();
    unlink($rotDir.'/001.ztp');
    $rotWatch->pollDirectory();
    $seenProp = new \ReflectionProperty(WatchApp::class, 'seenFiles');
    /** @var array<string, true> $seenNow */
    $seenNow = $seenProp->getValue($rotWatch);
    check(
        1 === \count($seenNow) && !isset($seenNow[$rotDir.'/001.ztp']),
        'WatchApp prunes deleted/rotated .ztp entries from seenFiles cache',
    );

    // 32. Selective internal function tracing (--internals=ob_*,DateTimeImmutable::__construct) & metadata clarity
    $selIntScript = $tmpDir.'/selective_internals.php';
    file_put_contents($selIntScript, <<<'PHP'
<?php
function renderChunk(int $n): string {
    ob_start();
    echo str_repeat('x', $n);
    $len = strlen('probe');
    $dt = new DateTimeImmutable('2026-12-19');
    return (string) ob_get_clean() . $len . $dt->format('Y');
}
for ($i = 0; $i < 12; $i++) {
    renderChunk(16);
}
PHP);
    $selIntOut = $tmpDir.'/selective_internals.ztp';
    [$selCode, $selStdOut] = runShell([
        PHP_BINARY, $bin, 'run', '--summary',
        '--internals=ob_*,DateTimeImmutable::__construct',
        '-o', $selIntOut,
        '--', PHP_BINARY, $selIntScript,
    ]);
    $selRaw = 0 === $selCode && is_file($selIntOut) ? json_decode((string) file_get_contents($selIntOut), true) : null;
    $selProf = is_array($selRaw) ? ProfileLoader::loadFile($selIntOut) : null;
    $selCalls = [];
    if (null !== $selProf) {
        foreach ($selProf->funcs as $fn) {
            $selCalls[$fn->name] = $fn->calls;
        }
    }
    check(
        null !== $selProf
        && 12 === ($selCalls['ob_start'] ?? 0)
        && 12 === ($selCalls['ob_get_clean'] ?? 0)
        && 12 === ($selCalls['DateTimeImmutable::__construct'] ?? 0)
        && !isset($selCalls['strlen'])
        && 'custom' === ($selRaw['meta']['internals_mode'] ?? '')
        && 'caller_self' === ($selRaw['meta']['unobserved_internals_attribution'] ?? '')
        && ['ob_*', 'DateTimeImmutable::__construct'] === ($selRaw['meta']['extra_internals'] ?? [])
        && str_contains($selStdOut, 'Internals: SQL/IO/JSON + ob_*, DateTimeImmutable::__construct'),
        'selective --internals traces ob_* and Class::method while omitting strlen and documenting caller_self attribution',
    );

    // Default & --all-internals metadata clarity
    $defIntOut = $tmpDir.'/default_internals.ztp';
    [$defCode, $defStdOut] = runShell([PHP_BINARY, $bin, 'run', '--summary', '-o', $defIntOut, '--', PHP_BINARY, $selIntScript]);
    $defRaw = 0 === $defCode && is_file($defIntOut) ? json_decode((string) file_get_contents($defIntOut), true) : null;
    $allIntOut = $tmpDir.'/all_internals.ztp';
    [$allCode, $allStdOut] = runShell([PHP_BINARY, $bin, 'run', '--summary', '--all-internals', '-o', $allIntOut, '--', PHP_BINARY, $selIntScript]);
    $allRaw = 0 === $allCode && is_file($allIntOut) ? json_decode((string) file_get_contents($allIntOut), true) : null;
    check(
        'default' === ($defRaw['meta']['internals_mode'] ?? '')
        && 'caller_self' === ($defRaw['meta']['unobserved_internals_attribution'] ?? '')
        && str_contains($defStdOut, 'Internals: SQL/IO/JSON only')
        && 'all' === ($allRaw['meta']['internals_mode'] ?? '')
        && !isset($allRaw['meta']['unobserved_internals_attribution'])
        && str_contains($allStdOut, 'Internals: all PHP internals observed'),
        'default and --all-internals profiles emit accurate internals_mode and attribution metadata',
    );

    // 33. Compiled Twig templates resolve to original .twig filename, mapped line, and source file
    $twigSrcDir = $tmpDir.'/templates/orders';
    $twigCacheDir = $tmpDir.'/var/cache/dev/twig/b3';
    mkdir($twigSrcDir, 0777, true);
    mkdir($twigCacheDir, 0777, true);
    $twigSrcFile = $twigSrcDir.'/index.html.twig';
    file_put_contents($twigSrcFile, "line1\nline2\nline3\nline4\nline5\nline6\n{% for o in orders %}\n    <li>{{ o.customer.name }}</li>\n{% endfor %}\n");
    $compiledTwig = $twigCacheDir.'/b32253f703639f368941f0f5ca6797f6.php';
    $twigSrcEsc = addcslashes($twigSrcFile, "\"\\");
    file_put_contents($compiledTwig, <<<PHP
<?php
/* orders/index.html.twig */
class __TwigTemplate_2db1012948972bd62696a183d5875cdc
{
    public function getTemplateName(): string { return "orders/index.html.twig"; }
    public function getDebugInfo(): array { return array (  76 => 9,  62 => 8,  58 => 7,  50 => 1,); }
    public function getSourceContext() { return new Source("twig", "orders/index.html.twig", "{$twigSrcEsc}"); }
}
PHP);
    $twigEvents = [];
    for ($i = 0; $i < 8; $i++) {
        $twigEvents[] = new SqlEvent(
            sql: 'SELECT t0.id, t0.name FROM customer t0 WHERE t0.id = ?',
            ns: 45_000,
            alloc: 128,
            caller: '__TwigTemplate_2db1012948972bd62696a183d5875cdc::doDisplay',
            file: $compiledTwig,
            line: 65,
        );
    }
    $twigProfile = new \ZendTop\Profile\Profile(
        sourcePath: $tmpDir.'/twig.ztp',
        phpVersion: PHP_VERSION,
        sapi: 'cli-server',
        script: '/index.php',
        startedAt: time(),
        wallNs: 5_000_000,
        peakMemBytes: 1_048_576,
        totalCalls: 100,
        totalSql: 8,
        totalSqlNs: 360_000,
        sqlDropped: 0,
        funcs: [],
        nodes: [],
        roots: [],
        sqlEvents: $twigEvents,
    );
    $twigGroups = $twigProfile->sqlGroups();
    $twigDiags = $twigProfile->diagnostics();
    check(
        isset($twigGroups[0], $twigDiags[0])
        && 'orders/index.html.twig:8' === $twigGroups[0]->shortCallsite()
        && 'orders/index.html.twig' === $twigDiags[0]->title
        && $twigSrcFile === $twigDiags[0]->file
        && 8 === $twigDiags[0]->line,
        'compiled Twig templates resolve to original .html.twig file and mapped line number',
    );

    // 34. Transaction/session control SQL statements (COMMIT, BEGIN, PRAGMA, SET) are not flagged as N+1 or DUP
    $ctrlEvents = [];
    for ($i = 0; $i < 15; $i++) {
        $ctrlEvents[] = new SqlEvent('BEGIN IMMEDIATE', 5_000, 0, '{main:wp-cron.php}', '/wp-cron.php', 10);
        $ctrlEvents[] = new SqlEvent('COMMIT', 10_000, 0, '{main:wp-cron.php}', '/wp-cron.php', 11);
        $ctrlEvents[] = new SqlEvent('PRAGMA foreign_keys = ON', 3_000, 0, '{main:wp-cron.php}', '/wp-cron.php', 12);
        $ctrlEvents[] = new SqlEvent("SELECT * FROM wp_postmeta WHERE post_id = {$i}", 20_000, 64, 'loadMeta', '/plugin.php', 20);
    }
    $ctrlEvents[] = new SqlEvent('COMMIT', 15_000_000, 0, '{main:slow.php}', '/slow.php', 5);
    $ctrlGroups = QueryNormalizer::analyze($ctrlEvents);
    $ctrlBySql = [];
    foreach ($ctrlGroups as $cg) {
        $ctrlBySql[$cg->normalizedSql.'|'.$cg->caller] = $cg->severity;
    }
    check(
        SqlGroup::SEVERITY_N_PLUS_ONE === ($ctrlBySql['SELECT * FROM wp_postmeta WHERE post_id = ?|loadMeta'] ?? null)
        && SqlGroup::SEVERITY_OK === ($ctrlBySql['BEGIN IMMEDIATE|{main:wp-cron.php}'] ?? null)
        && SqlGroup::SEVERITY_OK === ($ctrlBySql['COMMIT|{main:wp-cron.php}'] ?? null)
        && SqlGroup::SEVERITY_OK === ($ctrlBySql['PRAGMA foreign_keys = ON|{main:wp-cron.php}'] ?? null)
        && SqlGroup::SEVERITY_SLOW === ($ctrlBySql['COMMIT|{main:slow.php}'] ?? null),
        'QueryNormalizer skips N+1/DUP flags on COMMIT/BEGIN/PRAGMA while preserving SLOW and real SELECT N+1s',
    );

    // 35. PHP 8.4+ file-level closure paths shorten to basename while keeping namespaced method closures intact
    if (\PHP_VERSION_ID >= 80400) {
        $clDir = $tmpDir.'/deep/nested/plugin-dir';
        mkdir($clDir, 0777, true);
        $clScript = $clDir.'/my_plugin.php';
        file_put_contents($clScript, <<<'PHP'
<?php
namespace App\Demo;
class Runner {
    public function run(): int {
        $fn = static fn (): int => 42;
        return $fn();
    }
}
$top = static function (): int { return 7; };
$top();
(new Runner())->run();
PHP);
        $clOut = $tmpDir.'/closure_names.ztp';
        [$clCode] = runShell([PHP_BINARY, '-d', 'extension="'.$ext.'"', '-d', 'zendtop.output="'.$clOut.'"', $clScript]);
        $clProf = 0 === $clCode && is_file($clOut) ? ProfileLoader::loadFile($clOut) : null;
        $hasShortFileClosure = false;
        $hasFullPathClosure = false;
        $hasNamespacedMethodClosure = false;
        if (null !== $clProf) {
            foreach ($clProf->funcs as $fn) {
                if ('{closure:my_plugin.php:9}' === $fn->name) {
                    $hasShortFileClosure = true;
                }
                if (str_contains($fn->name, 'plugin-dir/my_plugin.php') || str_contains($fn->name, 'plugin-dir\\my_plugin.php')) {
                    $hasFullPathClosure = true;
                }
                if (str_contains($fn->name, 'App\\Demo\\Runner::{closure:App\\Demo\\Runner::run():5}')) {
                    $hasNamespacedMethodClosure = true;
                }
            }
        }
        check(
            $hasShortFileClosure && !$hasFullPathClosure && $hasNamespacedMethodClosure,
            'PHP 8.4+ file-level closures shorten absolute paths to {closure:file.php:line} without mangling namespaced method closures',
        );
    }

    // 36. WordPress /wp-includes/ is filtered by FunctionStat::isVendorOrCore() and Doctrine Proxies skipped in SQL attribution
    $wpStat = new \ZendTop\Profile\FunctionStat(1, 'wp_foo', '/var/www/wp-includes/class-wpdb.php', 10, false, 1, 10, 10, 0, 0);
    $vendorStat = new \ZendTop\Profile\FunctionStat(2, 'v_foo', '/var/www/vendor/pkg/Foo.php', 10, false, 1, 10, 10, 0, 0);
    $appStat = new \ZendTop\Profile\FunctionStat(3, 'a_foo', '/var/www/app/Controller.php', 10, false, 1, 10, 10, 0, 0);
    check(
        $wpStat->isVendorOrCore() && $vendorStat->isVendorOrCore() && !$appStat->isVendorOrCore(),
        'FunctionStat::isVendorOrCore() filters both vendor/ and WordPress wp-includes/ frames',
    );

    $proxyDir = $tmpDir.'/doctrine-proxy-app';
    mkdir($proxyDir.'/var/cache/dev/doctrine/orm/Proxies', 0777, true);
    mkdir($proxyDir.'/src/Controller', 0777, true);
    file_put_contents($proxyDir.'/var/cache/dev/doctrine/orm/Proxies/__CG__Customer.php', <<<'PHP'
<?php
class __CG__Customer {
    public function __construct(private PDO $pdo) {}
    public function getName(int $id): string {
        $st = $this->pdo->prepare('SELECT name FROM customers WHERE id = ?');
        $st->execute([$id]);
        return (string) $st->fetchColumn();
    }
}
PHP);
    file_put_contents($proxyDir.'/src/Controller/OrderController.php', <<<'PHP'
<?php
require __DIR__ . '/../../var/cache/dev/doctrine/orm/Proxies/__CG__Customer.php';
class ProxyOrderController {
    public function index(): void {
        $pdo = new PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE customers (id INT, name TEXT)');
        $pdo->exec("INSERT INTO customers VALUES (1, 'Alice')");
        $proxy = new __CG__Customer($pdo);
        for ($i = 0; $i < 6; $i++) {
            $proxy->getName(1);
        }
    }
}
(new ProxyOrderController())->index();
PHP);
    $proxyOut = $tmpDir.'/doctrine_proxy.ztp';
    [$proxyCode] = runShell([PHP_BINARY, '-d', 'extension="'.$ext.'"', '-d', 'zendtop.output="'.$proxyOut.'"', $proxyDir.'/src/Controller/OrderController.php']);
    $proxyProf = 0 === $proxyCode && is_file($proxyOut) ? ProfileLoader::loadFile($proxyOut) : null;
    $proxyBlamedApp = false;
    if (null !== $proxyProf) {
        foreach ($proxyProf->sqlGroups() as $g) {
            if (str_contains($g->normalizedSql, 'SELECT name FROM customers') && 'ProxyOrderController::index' === $g->caller) {
                $proxyBlamedApp = true;
            }
        }
    }
    check($proxyBlamedApp, 'SQL caller attribution skips Doctrine ORM Proxies/ and blames src/Controller/OrderController.php');

    // 37. Native SQLite3 extension queries (exec, query, querySingle, prepare + execute) are captured
    if (\class_exists(\SQLite3::class)) {
        $s3Script = $tmpDir.'/sqlite3_native.php';
        file_put_contents($s3Script, <<<'PHP'
<?php
$db = new SQLite3(':memory:');
$db->exec('CREATE TABLE items (id INTEGER PRIMARY KEY, name TEXT)');
$stmt = $db->prepare('INSERT INTO items (name) VALUES (:n)');
for ($i = 1; $i <= 6; $i++) {
    $stmt->bindValue(':n', "item-{$i}", SQLITE3_TEXT);
    $stmt->execute();
}
$stmt->close();
$db->query('SELECT * FROM items');
$db->querySingle('SELECT COUNT(*) FROM items');
$db->close();
PHP);
        $s3Out = $tmpDir.'/sqlite3_native.ztp';
        [$s3Code] = runShell([PHP_BINARY, '-d', 'extension="'.$ext.'"', '-d', 'zendtop.output="'.$s3Out.'"', $s3Script]);
        $s3Prof = 0 === $s3Code && is_file($s3Out) ? ProfileLoader::loadFile($s3Out) : null;
        check(
            null !== $s3Prof && 9 === $s3Prof->totalSql && 1 === $s3Prof->nPlusOneCount(),
            'native SQLite3 queries (exec, prepare/execute, query, querySingle) are captured and detect N+1s',
        );
    }

    echo "\nSummary: {$passed} passed, {$failed} failed.\n";
    exit($failed > 0 ? 1 : 0);
} finally {
    $rmRec = static function (string $dir) use (&$rmRec): void {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ('.' === $entry || '..' === $entry) {
                continue;
            }
            $p = $dir.\DIRECTORY_SEPARATOR.$entry;
            if (is_dir($p) && !is_link($p)) {
                $rmRec($p);
            } else {
                @unlink($p);
            }
        }
        @rmdir($dir);
    };
    $rmRec($tmpDir);
}
