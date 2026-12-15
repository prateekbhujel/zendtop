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

function runShell(string $cmd, array $env = []): array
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
    [$code, $out] = runShell(sprintf('%s -d extension=%s -m', escapeshellarg(PHP_BINARY), escapeshellarg($ext)));
    check(0 === $code && str_contains($out, 'zendtop'), 'zendtop extension loads in PHP '.PHP_VERSION);

    // 2. Inactive mode writes nothing when ZENDTOP_OUT is unset
    [$code, $out] = runShell(sprintf('%s -d extension=%s -r %s', escapeshellarg(PHP_BINARY), escapeshellarg($ext), escapeshellarg('echo "idle-ok";')));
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
        sprintf('%s -d extension=%s %s', escapeshellarg(PHP_BINARY), escapeshellarg($ext), escapeshellarg($edgePhp)),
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

    [$c1, $o1, $e1] = runShell(sprintf('%s %s run --summary -o %s --html=%s -- %s %s', escapeshellarg(PHP_BINARY), escapeshellarg($bin), escapeshellarg($slowFile), escapeshellarg($htmlFile), escapeshellarg(PHP_BINARY), escapeshellarg($root.'/examples/demo_slow.php')));
    check(0 === $c1 && str_contains($o1, 'N+1'), 'CLI `zendtop run` profiles demo_slow.php and detects N+1');
    check(is_file($htmlFile) && str_contains((string) file_get_contents($htmlFile), '<svg') || str_contains((string) file_get_contents($htmlFile), 'DATA ='), 'HTML flamegraph exported cleanly');

    [$c2, $o2] = runShell(sprintf('%s %s run --summary -o %s -- %s %s', escapeshellarg(PHP_BINARY), escapeshellarg($bin), escapeshellarg($fastFile), escapeshellarg(PHP_BINARY), escapeshellarg($root.'/examples/demo_fast.php')));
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

    [$cd, $od] = runShell(sprintf('%s %s diff --markdown %s %s', escapeshellarg(PHP_BINARY), escapeshellarg($bin), escapeshellarg($slowFile), escapeshellarg($fastFile)));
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
    [$cdoc, $odoc] = runShell(sprintf('%s %s doctor', escapeshellarg(PHP_BINARY), escapeshellarg($bin)));
    check(
        0 === $cdoc
        && (str_contains($odoc, 'zendtop.so') || str_contains($odoc, 'php_zendtop.dll'))
        && (str_contains($odoc, 'ext-terminal') || str_contains($odoc, 'posix-tty') || str_contains($odoc, 'windows-con')),
        'CLI `zendtop doctor` verifies extension and TUI backend',
    );
    $winSize = WindowsTerminalDriver::parseModeConSize("Status for device CON:\n    Lines:          40\n    Columns:        140\n");
    check(['cols' => 140, 'rows' => 40] === $winSize, 'WindowsTerminalDriver parses `mode con` dimensions');

    echo "\nSummary: {$passed} passed, {$failed} failed.\n";
    exit($failed > 0 ? 1 : 0);
} finally {
    foreach (glob($tmpDir.'/*') ?: [] as $f) {
        @unlink($f);
    }
    @rmdir($tmpDir);
}
