<?php

declare(strict_types=1);

namespace ZendTop\Tests\Profile;

use ZendTop\Export\HtmlFlamegraphExporter;
use ZendTop\Export\MarkdownDiffExporter;
use ZendTop\Profile\FunctionStat;
use ZendTop\Profile\Profile;
use ZendTop\Profile\ProfileDiff;
use ZendTop\Profile\ProfileLoader;
use ZendTop\Profile\SourceSnippet;
use ZendTop\Profile\SqlEvent;
use ZendTop\Tests\TestCase;
use ZendTop\Tui\Ansi;
use ZendTop\Tui\AppState;
use ZendTop\Tui\DashboardRenderer;

final class ProfileTest extends TestCase
{
    public function testDiffComparesInternalTracingSettingsAsSets(): void
    {
        $before = ProfileLoader::fromJson('{"version":1,"meta":{"internals_mode":"custom","extra_internals":["ob_*","PDO::exec"],"total_calls":10}}');
        $same = ProfileLoader::fromJson('{"version":1,"meta":{"internals_mode":"custom","extra_internals":["pdo::EXEC","OB_*","ob_*"],"total_calls":20}}');
        $other = ProfileLoader::fromJson('{"version":1,"meta":{"internals_mode":"custom","extra_internals":["ob_*"],"total_calls":20}}');
        $default = ProfileLoader::fromJson('{"version":1,"meta":{"internals_mode":"default"}}');
        $all = ProfileLoader::fromJson('{"version":1,"meta":{"internals_mode":"all"}}');

        $markdown = MarkdownDiffExporter::export(ProfileDiff::compare($before, $same));
        $this->assertStringNotContainsString('Tracing settings differ', $markdown);
        $this->assertStringContainsString('| Function Calls | 10 | 20 | **+100.0%** |', $markdown);

        $markdown = MarkdownDiffExporter::export(ProfileDiff::compare($before, $other));
        $this->assertStringContainsString('Tracing settings differ', $markdown);
        $this->assertStringContainsString('| Function Calls | 10 | 20 | n/a |', $markdown);
        $this->assertStringContainsString('Tracing settings differ', MarkdownDiffExporter::export(ProfileDiff::compare($other, $before)));
        $this->assertStringContainsString('Tracing settings differ', MarkdownDiffExporter::export(ProfileDiff::compare($all, $default)));
        $this->assertStringNotContainsString('Tracing settings differ', MarkdownDiffExporter::export(ProfileDiff::compare($all, $all)));
    }

    public function testLegacyRequestAndDialectLiteralsStayOutOfExports(): void
    {
        $p = ProfileLoader::fromJson(json_encode([
            'version' => 1,
            'meta' => ['http_method' => 'GET', 'http_uri' => '/orders?token=private.request#frag'],
            'sql' => [
                ['driver' => 'pgsql', 'sql' => 'SELECT $tag$private.pg$tag$, $$private.other$$ FROM "orders"', 'start_ns' => 0],
                ['driver' => 'pgsql', 'sql' => 'SELECT $1, $x$private.clipped', 'start_ns' => 1],
                ['driver' => 'mysql', 'sql' => 'SELECT "private.mysql\"quoted" # private.comment', 'start_ns' => 2],
                ['driver' => 'sqlite', 'sql' => 'SELECT "private.sqlite" FROM "orders"', 'start_ns' => 3],
                ['driver' => 'sqlite', 'sql' => "SELECT 'C:\\', 'private.path'", 'start_ns' => 4],
                ['driver' => 'pgsql', 'sql' => "SELECT 'C:\\', 'private.path'", 'start_ns' => 5],
                ['driver' => 'mysql', 'sql' => 'SELECT "C:\\", "private.path"', 'start_ns' => 6],
            ],
        ], \JSON_THROW_ON_ERROR));
        $this->assertSame('GET /orders', $p->displayScript());
        $sql = array_column($p->sqlGroups(), 'normalizedSql');
        $this->assertContains('SELECT ?, ? FROM "orders"', $sql);
        $this->assertContains('SELECT $1, ?', $sql);
        $this->assertContains('SELECT ? FROM "orders"', $sql);
        $this->assertContains('SELECT ?, ?', $sql);
        $this->assertStringNotContainsString('private.', HtmlFlamegraphExporter::export($p));
        $this->assertStringNotContainsString('private.', MarkdownDiffExporter::export(ProfileDiff::compare($p, $p)));
    }

    public function testWriteComparisonSeparatesKnownDriversForTheSameTable(): void
    {
        $capture = static fn (string $driver) => ProfileLoader::fromJson(json_encode([
            'version' => 1, 'sql' => [['sql' => 'INSERT INTO audit_log VALUES (1)', 'driver' => $driver]],
        ], \JSON_THROW_ON_ERROR));
        $mysql = $capture('mysql');
        $this->assertSame([
            ['label' => '[mysql] INSERT audit_log', 'before' => 1, 'after' => 0],
            ['label' => '[pgsql] INSERT audit_log', 'before' => 0, 'after' => 1],
        ], ProfileDiff::compare($mysql, $capture('pgsql'))->workChanges);
        $this->assertSame([], ProfileDiff::compare($capture(''), $mysql)->workChanges);
        $this->assertSame([], ProfileDiff::compare($mysql, $capture(''))->workChanges);
    }

    public function testLegacyProfilesKeepUntimedQueriesWithoutInventingAStart(): void
    {
        $p = ProfileLoader::fromJson('{"version":1,"meta":{"wall_ns":800},"sql":[{"sql":"SELECT 1","ns":25}]}');
        $this->assertSame(1, $p->totalSql);
        $this->assertSame(25, $p->totalSqlNs);
        $this->assertNull($p->sqlEvents[0]->startNs);
        $this->assertSame(800, $p->durationNs());
        $this->assertSame([], $p->httpGroups());
        $this->assertStringContainsString('"timeline":[]', HtmlFlamegraphExporter::export($p));
    }

    public function testBadChildCaptureCannotSilentlyReplaceACompleteProfile(): void
    {
        $parent = $this->tmpDir().'/parent.ztp';
        $child = $this->tmpDir().'/child.ztp';
        $out = $this->tmpDir().'/merged.ztp';
        file_put_contents($parent, '{"version":1}');
        file_put_contents($out, 'previous');
        foreach ([null, '', '{', '{"version":0}'] as $content) {
            if (null !== $content) {
                file_put_contents($child, $content);
            }
            $this->assertSame(0, ProfileLoader::mergeFilesToFile([$parent, $child], $out));
            $this->assertSame('previous', file_get_contents($out));
        }
    }

    public function testWaterfallIncludesTheFirstTimedEventsAcrossBothKinds(): void
    {
        $sql = [];
        for ($i = 250; $i >= 1; --$i) {
            $sql[] = ['sql' => "SELECT 'secret_sql_val'", 'start_ns' => $i, 'ns' => 1];
        }
        $p = ProfileLoader::fromJson(json_encode([
            'version' => 1, 'sql' => $sql,
            'http' => [['url' => 'https://example.test/legacy'], ['url' => 'https://example.test/first', 'start_ns' => 0]],
        ], \JSON_THROW_ON_ERROR));
        $html = HtmlFlamegraphExporter::export($p);
        preg_match('/const DATA = (.+);/', $html, $matches);
        $data = json_decode($matches[1], true, flags: \JSON_THROW_ON_ERROR);
        $this->assertSame(251, $data['meta']['timelineTotal']);
        $this->assertSame(range(0, 249), array_column($data['timeline'], 'startNs'));
        $this->assertSame('http', $data['timeline'][0]['kind']);
        $this->assertSame('SELECT ?', $data['timeline'][1]['label']);
        $this->assertStringNotContainsString('secret_sql_val', $html);
    }

    public function testMergingRebasesEventsAndKeepsProcessTimeSeparateFromElapsedTime(): void
    {
        $parent = $this->tmpDir().'/parent.ztp';
        $child = $this->tmpDir().'/child.ztp';
        $out = $this->tmpDir().'/merged.ztp';
        $profile = [
            'version' => 1,
            'meta' => [
                'http_method' => 'GET', 'http_uri' => '/a?token=private.request',
                'script' => 'parent.php', 'request_start_ns' => 1000, 'wall_ns' => 300, 'cpu_ns' => 45,
                'gc_runs' => 2, 'gc_collected' => 10, 'gc_freed_bytes' => 640, 'gc_ns' => 30,
                'compile_count' => 3, 'compile_ns' => 20, 'sql_dropped' => 1, 'http_dropped' => 2,
            ],
            'funcs' => [['id' => 0, 'name' => 'work', 'incl_ns' => 300, 'self_net_alloc' => 80]],
            'nodes' => [['id' => 0, 'func' => 0, 'parent' => -1, 'incl_ns' => 300, 'incl_net_alloc' => 80]],
            'sql' => [['sql' => 'SELECT 1', 'ns' => 10, 'start_ns' => 0]],
            'http' => [['url' => 'https://example.test/users/1', 'ns' => 80, 'start_ns' => 20]],
        ];
        file_put_contents($parent, json_encode($profile, \JSON_THROW_ON_ERROR));
        $profile['meta']['script'] = 'child.php';
        $profile['meta']['request_start_ns'] = 1100;
        $profile['funcs'][0]['self_net_alloc'] = -50;
        $profile['nodes'][0]['incl_net_alloc'] = -50;
        file_put_contents($child, json_encode($profile, \JSON_THROW_ON_ERROR));

        // Capture files may be discovered in child-first order.
        $this->assertSame(2, ProfileLoader::mergeFilesToFile([$child, $parent], $out));
        $merged = ProfileLoader::loadFile($out);
        $this->assertSame('parent.php', $merged->script);
        $this->assertStringNotContainsString('private.request', file_get_contents($out));
        $this->assertSame(400, $merged->wallNs);
        $this->assertSame(600, $merged->durationNs());
        $this->assertSame(90, $merged->cpuNs);
        $this->assertSame(30, $merged->funcs[0]->selfNetAlloc);
        $this->assertSame([-50, 80], array_column($merged->roots, 'inclNetAlloc'));
        $this->assertSame([4, 20, 1280, 60], [$merged->gcRuns, $merged->gcCollected, $merged->gcFreedBytes, $merged->gcNs]);
        $this->assertSame([6, 40], [$merged->compileCount, $merged->compileNs]);
        $this->assertSame([2, 20, 2], [$merged->totalSql, $merged->totalSqlNs, $merged->sqlDropped]);
        $this->assertSame([2, 160, 4], [$merged->totalHttp, $merged->totalHttpNs, $merged->httpDropped]);
        $this->assertSame([100, 0], array_column($merged->sqlEvents, 'startNs'));
        $this->assertSame([120, 20], array_column($merged->httpEvents, 'startNs'));
        $this->assertStringContainsString('10.0%', $merged->diagnostics()[0]->summary);
        $html = HtmlFlamegraphExporter::export($merged);
        $this->assertStringContainsString('"durationNs":600', $html);
        $this->assertStringContainsString('Dropped 6 events', $html);
        $this->assertStringContainsString('Partial capture', MarkdownDiffExporter::export(ProfileDiff::compare($merged, $merged)));
        [$rc, $text] = self::runShell([PHP_BINARY, self::binPath(), 'view', $out, '--summary']);
        $this->assertSame(0, $rc);
        $this->assertStringContainsString('Dropped 2 SQL and 4 HTTP events', $text);
    }

    public function testParallelHttpUsesElapsedTimeEvenWhenTheSumFitsInsideTheRequest(): void
    {
        $file = $this->tmpDir().'/pool.ztp';
        file_put_contents($file, json_encode([
            'version' => 1,
            'meta' => ['wall_ns' => 100_000_000],
            'http' => [
                ['url' => 'https://api.test/items/1', 'start_ns' => 14_000_000, 'ns' => 20_000_000],
                ['url' => 'https://api.test/items/2', 'start_ns' => 0, 'ns' => 20_000_000],
                ['url' => 'https://api.test/items/3', 'start_ns' => 5_000_000, 'ns' => 8_000_000],
            ],
        ], \JSON_THROW_ON_ERROR));
        $profile = ProfileLoader::loadFile($file);
        $group = $profile->httpGroups()[0];
        $this->assertSame(34_000_000, $profile->httpWallNs());
        $this->assertSame(34_000_000, $group->wallNs());
        $this->assertSame(16_000_000, $group->avgNs());
        $this->assertStringContainsString('48.00ms cumulative', $profile->diagnostics()[0]->summary);
        $this->assertSame('3x · 34.00ms', $profile->diagnostics()[0]->impact);

        [$rc, $text] = self::runShell([PHP_BINARY, self::binPath(), 'view', $file, '--summary']);
        $this->assertSame(0, $rc);
        $this->assertStringContainsString('HTTP: 3 (34.00ms)', $text);
        $this->assertMatchesRegularExpression('/\[LOOP\] +3x +34\.00ms/', $text);
        $state = new AppState($profile, initialTab: AppState::TAB_SQL);
        $frame = Ansi::strip(DashboardRenderer::renderFrame($state, 130, 32));
        $this->assertStringContainsString('http 34.00ms (3)', $frame);
        $this->assertMatchesRegularExpression('/LOOP +3x +34\.00ms +16\.00ms +34\.0%/', $frame);
        $html = HtmlFlamegraphExporter::export($profile);
        $this->assertStringContainsString('http <b>3</b> (34.00ms)', $html);
        $this->assertStringContainsString('"wallNs":34000000,"avgNs":16000000', $html);
        $diff = ProfileDiff::compare($profile, $profile);
        $this->assertStringContainsString('| HTTP Calls | 3 (34.00ms) | 3 (34.00ms)', MarkdownDiffExporter::export($diff));
    }

    public function testHttpGroupsSortByElapsedTimeAndCanOverlapEachOther(): void
    {
        $profile = ProfileLoader::fromJson(json_encode([
            'version' => 1,
            'http' => [
                ['url' => 'https://api.test/a', 'start_ns' => 0, 'ns' => 20],
                ['url' => 'https://api.test/a', 'start_ns' => 0, 'ns' => 20],
                ['url' => 'https://api.test/b', 'start_ns' => 10, 'ns' => 30],
            ],
        ], \JSON_THROW_ON_ERROR));
        [$first, $second] = $profile->httpGroups();
        $this->assertSame([30, 20], [$first->wallNs(), $second->wallNs()]);
        $this->assertSame(40, $profile->httpWallNs());
    }

    public function testMergingOnlyCollapsesHttpOverlapWithinEachKnownProcess(): void
    {
        $file = $this->tmpDir().'/single.ztp';
        $pair = $this->tmpDir().'/pair.ztp';
        $legacy = $this->tmpDir().'/legacy.ztp';
        $out = $this->tmpDir().'/all.ztp';
        $data = [
            'version' => 1,
            'http' => [['start_ns' => 0, 'ns' => 20], ['start_ns' => 10, 'ns' => 20], ['ns' => 5]],
        ];
        file_put_contents($file, json_encode($data, \JSON_THROW_ON_ERROR));
        $data['meta'] = ['processes' => 2];
        file_put_contents($legacy, json_encode($data, \JSON_THROW_ON_ERROR));
        $this->assertSame(45, ProfileLoader::loadFile($legacy)->httpWallNs());
        $this->assertSame(2, ProfileLoader::mergeFilesToFile([$file, $file], $pair));
        $this->assertSame(70, ProfileLoader::loadFile($pair)->httpWallNs());
        $this->assertSame(5, ProfileLoader::mergeFilesToFile([$file, $pair, $legacy], $out));
        $merged = ProfileLoader::loadFile($out);
        $this->assertSame(180, $merged->totalHttpNs);
        $this->assertSame(150, $merged->httpWallNs());
        $this->assertSame(150, $merged->httpGroups()[0]->wallNs());
    }

    public function testDuplicateSqlAndRepeatedHttpHaveSeparateCounts(): void
    {
        $p = ProfileLoader::fromJson(json_encode([
            'version' => 1,
            'meta' => ['wall_ns' => 1000],
            'sql' => array_fill(0, 6, ['sql' => "SELECT 'siteurl'", 'ns' => 10]),
            'http' => [
                ['url' => 'https://EXAMPLE.test/users/1', 'ns' => 30],
                ['url' => 'https://example.test/users/2', 'ns' => 20],
                ['url' => 'https://example.test/users/3', 'ns' => 10],
                ['url' => 'https://example.test/users/4', 'ns' => 50, 'line' => 5],
            ],
        ], \JSON_THROW_ON_ERROR));
        $this->assertSame(0, $p->nPlusOneCount());
        $this->assertSame('DUP', $p->diagnostics()[0]->badge);
        $this->assertSame(1, $p->httpNPlusOneCount());
        $html = HtmlFlamegraphExporter::export($p);
        $this->assertStringContainsString('1 HTTP loop', $html);
        $this->assertStringNotContainsString('1 N+1', $html);
        $this->assertSame(110, $p->totalHttpNs);
        $this->assertCount(2, $p->httpGroups());
        $loop = $p->httpGroups()[0];
        $this->assertSame('https://example.test/users/{id}', $loop->normalizedUrl);
        $this->assertSame([3, 60, 30, 20], [$loop->count, $loop->totalNs, $loop->maxNs, $loop->avgNs()]);
    }

    public function testFindingsSeparateSelfTimeFromCpuAndTraceTheLargestAllocation(): void
    {
        $p = ProfileLoader::fromJson(json_encode([
            'version' => 1,
            'meta' => ['wall_ns' => 1000, 'cpu_ns' => 15],
            'funcs' => [
                ['id' => 0, 'name' => 'wait'],
                ['id' => 1, 'name' => 'retain'],
                ['id' => 2, 'name' => 'work', 'calls' => 2, 'self_alloc' => 600000, 'self_net_alloc' => 600000],
                ['id' => 3, 'name' => 'usleep', 'internal' => true, 'calls' => 1, 'self_ns' => 800, 'incl_ns' => 800],
            ],
            'nodes' => [
                ['id' => 0, 'func' => 0, 'parent' => -1, 'incl_ns' => 900],
                ['id' => 1, 'func' => 1, 'parent' => -1, 'incl_ns' => 100, 'incl_alloc' => 600000],
                ['id' => 2, 'func' => 2, 'parent' => 0, 'incl_ns' => 900],
                ['id' => 3, 'func' => 2, 'parent' => 1, 'incl_ns' => 100, 'incl_alloc' => 600000],
                ['id' => 4, 'func' => 3, 'parent' => 2, 'incl_ns' => 800],
            ],
        ], \JSON_THROW_ON_ERROR));
        $this->assertSame(2, $p->hottestNodeForFunc(2)->id);
        $this->assertSame(3, $p->hottestNodeForFunc(2, 'memory')->id);
        $this->assertSame(['retain', 'work'], $p->diagnostics()[0]->callPath);
        $this->assertSame('SELF', $p->diagnostics()[1]->badge);
        $this->assertSame('usleep', $p->diagnostics()[1]->title);
    }

    public function testDiffDiagnosticsSourceSnippetAndExporters(): void
    {
        $demo = self::demoProfiles();
        $slow = $demo['slow'];
        $fast = $demo['fast'];

        $diff = ProfileDiff::compare($slow, $fast);
        $diffNames = array_map(static fn ($fn): string => $fn->name, $diff->functions);
        $this->assertContains('{main}', $diffNames);
        $this->assertNotContains('{main:demo_slow.php}', $diffNames);
        $this->assertGreaterThanOrEqual(3, \count($slow->diagnostics()));

        $snippet = SourceSnippet::read(self::rootDir().'/examples/demo_slow.php', 61, 2, 2);
        $this->assertCount(5, $snippet);
        $this->assertTrue($snippet[2]['highlight']);
        $this->assertSame(61, $snippet[2]['line']);

        $md = MarkdownDiffExporter::export($diff);
        $this->assertStringContainsString('### zendtop Performance Diff', $md);
        $this->assertStringContainsString('SQL Queries', $md);

        $html = HtmlFlamegraphExporter::export($slow);
        $this->assertStringContainsString('Time Flamegraph', $html);
        $this->assertStringContainsString('Memory Flamegraph', $html);
        $this->assertStringContainsString('Dim vendor', $html);
        $this->assertStringContainsString('I/O Waterfall', $html);
        $this->assertStringContainsString('"timeline":[', $html);
    }

    public function testHtmlExporterHandlesDeepRecursion(): void
    {
        $script = $this->tmpDir().'/deep_rec.php';
        $out = $this->tmpDir().'/deep_rec.ztp';
        file_put_contents($script, <<<'PHP'
<?php
function deepRec(int $n): int {
    return $n <= 0 ? 1 : deepRec($n - 1);
}
echo deepRec(350);
PHP);

        [$rc] = self::runShell(
            [PHP_BINARY, '-d', 'extension='.self::extPath(), '-d', 'zendtop.trigger=', $script],
            ['ZENDTOP_OUT' => $out],
        );
        $this->assertSame(0, $rc);

        $html = HtmlFlamegraphExporter::export(ProfileLoader::loadFile($out));
        $this->assertStringContainsString('"nodes":[', $html);
        $this->assertStringContainsString('deepRec', $html);
    }

    public function testCompiledBladeViewsResolveToOriginalPath(): void
    {
        $bladeDir = $this->tmpDir().'/storage/framework/views';
        mkdir($bladeDir, 0777, true);
        $compiledBlade = $bladeDir.'/5a228707163a0bb65255371f982a3ae3.php';
        file_put_contents($compiledBlade, "<?php foreach (\$orders as \$o) { echo \$o->user->name; } ?>\n<?php /**PATH /var/www/app/resources/views/orders/index.blade.php ENDPATH**/ ?>\n");

        $events = [];
        for ($i = 0; $i < 10; $i++) {
            $events[] = new SqlEvent(
                sql: 'select * from "users" where "users"."id" = ? limit 1',
                ns: 50_000,
                alloc: 128,
                caller: '{main:5a228707163a0bb65255371f982a3ae3.php}',
                file: $compiledBlade,
                line: 1,
            );
        }

        $profile = new Profile(
            sourcePath: $this->tmpDir().'/blade.ztp',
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
            sqlEvents: $events,
        );

        $groups = $profile->sqlGroups();
        $diags = $profile->diagnostics();
        $this->assertSame('orders/index.blade.php (compiled:1)', $groups[0]->shortCallsite());
        $this->assertSame('orders/index.blade.php', $diags[0]->title);
    }

    public function testCompiledTwigTemplatesResolveToOriginalFileAndLine(): void
    {
        $twigSrcDir = $this->tmpDir().'/templates/orders';
        $twigCacheDir = $this->tmpDir().'/var/cache/dev/twig/b3';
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

        $events = [];
        for ($i = 0; $i < 8; $i++) {
            $events[] = new SqlEvent(
                sql: 'SELECT t0.id, t0.name FROM customer t0 WHERE t0.id = ?',
                ns: 45_000,
                alloc: 128,
                caller: '__TwigTemplate_2db1012948972bd62696a183d5875cdc::doDisplay',
                file: $compiledTwig,
                line: 65,
            );
        }

        $profile = new Profile(
            sourcePath: $this->tmpDir().'/twig.ztp',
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
            sqlEvents: $events,
        );

        $groups = $profile->sqlGroups();
        $diags = $profile->diagnostics();
        $this->assertSame('orders/index.html.twig:8', $groups[0]->shortCallsite());
        $this->assertSame('orders/index.html.twig', $diags[0]->title);
        $this->assertSame($twigSrcFile, $diags[0]->file);
        $this->assertSame(8, $diags[0]->line);
    }

    public function testSourceSnippetRefreshesCacheWhenFileChangesOnDisk(): void
    {
        $livePhp = $this->tmpDir().'/live_edit.php';
        file_put_contents($livePhp, "<?php\n\$v = 'BEFORE_EDIT';\n");
        $before = SourceSnippet::read($livePhp, 2, 0, 0);

        file_put_contents($livePhp, "<?php\n\$v = 'AFTER_EDIT_LONGER_VALUE';\n");
        touch($livePhp, time() + 2);
        $after = SourceSnippet::read($livePhp, 2, 0, 0);

        $this->assertStringContainsString('BEFORE_EDIT', $before[0]['code']);
        $this->assertStringContainsString('AFTER_EDIT_LONGER_VALUE', $after[0]['code']);
    }

    public function testFunctionStatIsVendorOrCoreFiltersVendorAndWordPress(): void
    {
        $wpStat = new FunctionStat(1, 'wp_foo', '/var/www/wp-includes/class-wpdb.php', 10, false, 1, 10, 10, 0, 0);
        $vendorStat = new FunctionStat(2, 'v_foo', '/var/www/vendor/pkg/Foo.php', 10, false, 1, 10, 10, 0, 0);
        $appStat = new FunctionStat(3, 'a_foo', '/var/www/app/Controller.php', 10, false, 1, 10, 10, 0, 0);

        $this->assertTrue($wpStat->isVendorOrCore());
        $this->assertTrue($vendorStat->isVendorOrCore());
        $this->assertFalse($appStat->isVendorOrCore());
    }

    public function testFormatShortNameAndClosureCleanup(): void
    {
        $this->assertSame('new', \ZendTop\Format::deltaPct(0, 500));
        $this->assertSame('0.0%', \ZendTop\Format::deltaPct(10_000, 9_999));
        $this->assertSame('', \ZendTop\Format::shortName('OrderItemRepository::findForOrder', 0));
        $this->assertSame('findForOrder', \ZendTop\Format::shortName('OrderItemRepository::findForOrder', 12));
        $this->assertSame(
            'OrderDashboardService::build(){:156}',
            \ZendTop\Format::cleanFuncName('OrderDashboardService::{closure:OrderDashboardService::build():156}'),
        );
        $this->assertSame(
            'Builder::getModels',
            \ZendTop\Format::shortName('Illuminate\\Database\\Eloquent\\Builder::getModels', 24),
        );
        $this->assertSame(
            'OrderItem…::findForOrder',
            \ZendTop\Format::shortName('OrderItemRepository::findForOrder', 24),
        );
    }

    public function testHtmlExporterWaterfallTieBreakingAndCachedFuncMeta(): void
    {
        $profile = ProfileLoader::fromJson(json_encode([
            'version' => 1,
            'meta' => ['php_version' => '8.4.0', 'sapi' => 'cli', 'script' => 'app.php', 'wall_ns' => 10_000_000, 'peak_mem_bytes' => 1024, 'total_calls' => 10],
            'funcs' => [
                ['id' => 0, 'name' => '{main}', 'file' => '/app/app.php', 'line' => 1, 'internal' => false, 'calls' => 1, 'self_ns' => 1000, 'incl_ns' => 5000],
                ['id' => 1, 'name' => 'App\\Repo::load', 'file' => '/app/Repo.php', 'line' => 12, 'internal' => false, 'calls' => 3, 'self_ns' => 4000, 'incl_ns' => 4000],
            ],
            'nodes' => [
                ['id' => 0, 'parent' => -1, 'func' => 0, 'calls' => 1, 'self_ns' => 1000, 'incl_ns' => 5000],
                ['id' => 1, 'parent' => 0, 'func' => 1, 'calls' => 2, 'self_ns' => 3000, 'incl_ns' => 3000],
                ['id' => 2, 'parent' => 1, 'func' => 1, 'calls' => 1, 'self_ns' => 1000, 'incl_ns' => 1000],
            ],
            'sql' => [
                ['sql' => 'SELECT * FROM a WHERE id = 1', 'ns' => 100, 'alloc' => 0, 'caller' => 'App\\Repo::load', 'file' => '/app/Repo.php', 'line' => 15, 'start_ns' => 500, 'driver' => 'sqlite'],
                ['sql' => 'SELECT * FROM b WHERE id = 2', 'ns' => 400, 'alloc' => 0, 'caller' => 'App\\Repo::load', 'file' => '/app/Repo.php', 'line' => 16, 'start_ns' => 500, 'driver' => 'sqlite'],
                ['sql' => 'SELECT * FROM c WHERE id = 3', 'ns' => 50, 'alloc' => 0, 'caller' => 'App\\Repo::load', 'file' => '/app/Repo.php', 'line' => 17, 'start_ns' => 200, 'driver' => 'sqlite'],
            ],
            'http' => [
                ['url' => 'https://api.example/x', 'ns' => 400, 'alloc' => 0, 'caller' => 'App\\Repo::load', 'file' => '/app/Repo.php', 'line' => 18, 'start_ns' => 500],
            ],
        ], \JSON_THROW_ON_ERROR));

        $html = HtmlFlamegraphExporter::export($profile);
        $this->assertTrue(1 === preg_match('/const DATA = (\{.*?\});/s', $html, $m));
        $data = json_decode($m[1], true, 512, \JSON_THROW_ON_ERROR);

        $this->assertCount(3, $data['nodes']);
        $this->assertSame('App\\Repo::load', $data['nodes'][1]['name']);
        $this->assertSame($data['nodes'][1]['short'], $data['nodes'][2]['short']);
        $this->assertSame($data['nodes'][1]['loc'], $data['nodes'][2]['loc']);

        // Order: startNs asc (200 first), then ns desc (400 SQL before 400 HTTP by original order), then 100 SQL
        $this->assertSame([
            'SELECT * FROM c WHERE id = ?',
            'SELECT * FROM b WHERE id = ?',
            'https://api.example/x',
            'SELECT * FROM a WHERE id = ?',
        ], array_column($data['timeline'], 'label'));
    }
}
