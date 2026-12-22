<?php

declare(strict_types=1);

namespace ZendTop\Tests\Extension;

use ZendTop\Cli\Application;
use ZendTop\Export\MarkdownDiffExporter;
use ZendTop\Format;
use ZendTop\Profile\ProfileDiff;
use ZendTop\Profile\ProfileLoader;
use ZendTop\Profile\SourceSnippet;
use ZendTop\Sql\QueryNormalizer;
use ZendTop\Tests\TestCase;
use ZendTop\Tui\AppState;
use ZendTop\Tui\DashboardRenderer;
use ZendTop\Tui\WatchApp;
use ZendTop\Tui\WatchEntry;

final class SecurityTest extends TestCase
{
    public function testAllZendtopIniDirectivesArePhpIniSystem(): void
    {
        [$rc, $out] = self::runShell([
            PHP_BINARY, '-d', 'extension='.self::extPath(), '-d', 'zendtop.trigger=sys-secret',
            '-r', '$a = ini_get_all("zendtop"); $r = ini_set("zendtop.trigger", ""); echo json_encode(["ret" => $r, "val" => ini_get("zendtop.trigger"), "acc" => array_map(fn($x) => $x["access"], $a)]);',
        ]);
        $this->assertSame(0, $rc);

        $ini = json_decode(trim($out), true);
        $this->assertFalse($ini['ret'] ?? true);
        $this->assertSame('sys-secret', $ini['val'] ?? '');
        $this->assertSame(4, $ini['acc']['zendtop.trigger'] ?? 0);
        $this->assertSame(4, $ini['acc']['zendtop.output'] ?? 0);
        $this->assertSame(4, $ini['acc']['zendtop.output_dir'] ?? 0);
        $this->assertSame(4, $ini['acc']['zendtop.all_internals'] ?? 0);
        $this->assertSame(4, $ini['acc']['zendtop.internals'] ?? 0);
        $this->assertSame(4, $ini['acc']['zendtop.app'] ?? 0);
        $this->assertSame(4, $ini['acc']['zendtop.sample_rate'] ?? 0);
        $this->assertSame(4, $ini['acc']['zendtop.min_wall_ms'] ?? 0);
        $this->assertSame(4, $ini['acc']['zendtop.max_nodes'] ?? 0);
        $this->assertSame(4, $ini['acc']['zendtop.max_files'] ?? 0);
        $this->assertSame(4, $ini['acc']['zendtop.worker'] ?? 0);
        $this->assertSame(4, $ini['acc']['zendtop.redact_sql'] ?? 0);
    }

    public function testPhpIniSystemPrecedenceBlocksEnvOverrides(): void
    {
        $iniDir = $this->tmpDir().'/ini-prec-dir';
        mkdir($iniDir, 0700, true);
        $envHijackOut = $this->tmpDir().'/env-hijack.ztp';

        [$rc] = self::runShell(
            [
                PHP_BINARY,
                '-d', 'extension="'.self::extPath().'"',
                '-d', 'zendtop.output=',
                '-d', 'zendtop.output_dir="'.$iniDir.'"',
                '-d', 'zendtop.all_internals=0',
                '-r', 'ob_start(); $x = strlen("hello"); ob_end_clean(); echo $x;',
            ],
            [
                'ZENDTOP_OUT' => $envHijackOut,
                'ZENDTOP_ALL_INTERNALS' => '1',
                'ZENDTOP_INTERNALS' => 'ob_start',
            ],
        );
        $this->assertSame(0, $rc);
        $this->assertFileDoesNotExist($envHijackOut);

        $files = glob($iniDir.'/*.ztp') ?: [];
        $this->assertCount(1, $files);
        $prof = ProfileLoader::loadFile($files[0]);
        $names = array_column($prof->funcs, 'name');
        $this->assertNotContains('strlen', $names);
        $this->assertNotContains('ob_start', $names);
    }

    public function testNativeWriterRefusesToFollowSymlinks(): void
    {
        if ('Windows' === \PHP_OS_FAMILY) {
            $this->markTestSkipped('POSIX O_NOFOLLOW check');
        }

        $target = $this->tmpDir().'/symlink-target.txt';
        $link = $this->tmpDir().'/symlink-out.ztp';
        file_put_contents($target, 'ORIGINAL_SECRET');
        symlink($target, $link);

        [$code] = self::runShell([
            PHP_BINARY,
            '-d', 'extension="'.self::extPath().'"',
            '-d', 'zendtop.output="'.$link.'"',
            '-r', 'echo "ok";',
        ]);
        $this->assertSame(0, $code);
        $this->assertSame('ORIGINAL_SECRET', file_get_contents($target));
    }

    public function testPrebuiltBinaryChecksumVerification(): void
    {
        $bytes = str_repeat('ELF-BINARY-PAYLOAD', 300);
        $goodHash = hash('sha256', $bytes);
        $sumsDoc = "{$goodHash}  zendtop-php8.4-linux-x86_64.so\n";

        $this->assertTrue(Application::verifyAssetChecksum($bytes, $sumsDoc, 'zendtop-php8.4-linux-x86_64.so'));
        $this->assertFalse(Application::verifyAssetChecksum($bytes.'X', $sumsDoc, 'zendtop-php8.4-linux-x86_64.so'));
        $this->assertFalse(Application::verifyAssetChecksum($bytes, $sumsDoc, 'other.so'));
    }

    public function testTerminalIniAndMarkdownInjectionAreBlocked(): void
    {
        // 1. ANSI/OSC escape sequences and C0/C1 control chars are stripped everywhere
        $osc = "\e]52;c;cHduZWQ=\x07";
        $csi = "\e[31mRED\e[0m";
        $c1 = "\xC2\x9B2J";
        $this->assertSame('hello RED world', Format::sanitizeText("hello{$osc} {$csi}{$c1}\r\nworld"));

        $malSrc = $this->tmpDir().'/esc_src.php';
        file_put_contents($malSrc, "<?php\n\$x = \"{$osc}safe\";\n");
        $snippet = SourceSnippet::read($malSrc, 2, 0, 0);
        $this->assertStringNotContainsString("\e", $snippet[0]['code']);
        $this->assertStringNotContainsString("\x07", $snippet[0]['code']);

        $normSql = QueryNormalizer::normalize("SELECT \"col{$osc}\" FROM `tbl{$csi}` WHERE id = 1");
        $this->assertStringNotContainsString("\e", $normSql);
        $this->assertStringNotContainsString("\x07", $normSql);

        $prof = ProfileLoader::fromJson(json_encode([
            'version' => 1,
            'meta' => [
                'app' => "shop{$osc}",
                'label' => "job{$osc}\nfake",
                'session_calls' => 1,
                'session_ns' => 25_000_000,
                'session_caller' => "Sess{$osc}::boot",
                'http_method' => "GET{$csi}",
                'http_uri' => "/orders`![x](https://evil.test){$osc}\n## Fake",
                'http_status' => 200,
                'wall_ns' => 5_000_000,
            ],
            'funcs' => [['id' => 0, 'name' => "fn`{$osc}\n|evil", 'calls' => 1, 'self_ns' => 1000, 'incl_ns' => 1000]],
            'nodes' => [['id' => 0, 'parent' => -1, 'func' => 0, 'calls' => 1, 'self_ns' => 1000, 'incl_ns' => 1000]],
            'sql' => [['sql' => "SELECT \"a{$osc}\" FROM t WHERE id = 1", 'ns' => 1000, 'caller' => "App{$osc}::run"]],
            'http' => [['url' => "https://api.test/v1{$osc}/items", 'ns' => 1000, 'caller' => "App{$csi}::run"]],
        ], \JSON_THROW_ON_ERROR));

        $this->assertStringNotContainsString("\e", $prof->httpUri);
        $this->assertStringNotContainsString("\x07", $prof->httpUri);
        $this->assertStringNotContainsString("\n", $prof->httpUri);
        $this->assertStringNotContainsString("\e", $prof->app);
        $this->assertStringNotContainsString("\e", $prof->label);
        $this->assertStringNotContainsString("\n", $prof->label);
        $this->assertStringNotContainsString("\e", $prof->sessionCaller);

        $frame = DashboardRenderer::renderFrame(new AppState($prof), 100, 26);
        $this->assertStringNotContainsString(']52;', $frame);
        $this->assertStringNotContainsString("\x07", $frame);

        $watch = new WatchApp(self::dummyDriver(), $this->tmpDir(), 'watch', "dir{$osc}", 'hint');
        $watch->profiles[] = WatchEntry::fromProfile($prof);
        $wFrame = $watch->renderFrame(100, 26);
        $this->assertStringNotContainsString(']52;', $wFrame);
        $this->assertStringNotContainsString("\x07", $wFrame);

        // 2. Markdown diff cannot break out of inline code spans or inject newlines/pipes
        $md = MarkdownDiffExporter::export(ProfileDiff::compare($prof, $prof));
        $this->assertStringNotContainsString(']52;', $md);
        $this->assertStringNotContainsString("\n## Fake", $md);
        $this->assertStringContainsString("`job fake`", $md);
        $this->assertStringContainsString("| `fn' \\|evil` |", $md);

        $uriOnly = ProfileLoader::fromJson(json_encode([
            'version' => 1,
            'meta' => [
                'http_method' => "GET{$csi}",
                'http_uri' => "/orders`![x](https://evil.test){$osc}\n## Fake",
                'http_status' => 200,
                'wall_ns' => 5_000_000,
            ],
            'funcs' => [],
            'nodes' => [],
        ], \JSON_THROW_ON_ERROR));
        $mdUri = MarkdownDiffExporter::export(ProfileDiff::compare($uriOnly, $uriOnly));
        $this->assertStringContainsString("`GETRED /orders'![x](https://evil.test) ## Fake`", $mdUri);

        $badPathProf = ProfileLoader::fromJson(json_encode([
            'version' => 1,
            'meta' => ['wall_ns' => 1000],
            'funcs' => [],
            'nodes' => [],
        ], \JSON_THROW_ON_ERROR), "/tmp/evil{$osc}.ztp");
        $this->assertSame('evil.ztp', $badPathProf->displayScript());
        $this->assertSame('evil.ztp', WatchEntry::fromProfile($badPathProf)->displayScript());

        // 3. INI setting generation strips newlines, quotes, and NUL bytes
        $ini = Application::iniSetting('zendtop.internals', "ob_*\nauto_prepend_file=\"/tmp/pwn.php\"\r\0");
        $this->assertSame('zendtop.internals="ob_*auto_prepend_file=/tmp/pwn.php"', $ini);
        $this->assertStringNotContainsString("\n", $ini);
        $this->assertStringNotContainsString("\r", $ini);
        $this->assertStringNotContainsString("\0", $ini);
    }
}
