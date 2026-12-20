<?php

declare(strict_types=1);

namespace ZendTop\Tests\Extension;

use ZendTop\Cli\Application;
use ZendTop\Profile\ProfileLoader;
use ZendTop\Tests\TestCase;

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
}
