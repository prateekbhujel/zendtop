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

final class ProfileTest extends TestCase
{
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
}
