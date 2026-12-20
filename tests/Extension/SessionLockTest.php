<?php

declare(strict_types=1);

namespace ZendTop\Tests\Extension;

use ZendTop\Export\HtmlFlamegraphExporter;
use ZendTop\Profile\Diagnostic;
use ZendTop\Profile\ProfileLoader;
use ZendTop\Tests\TestCase;
use ZendTop\Tui\Ansi;
use ZendTop\Tui\App;
use ZendTop\Tui\AppState;
use ZendTop\Tui\DashboardRenderer;
use ZendTop\Tui\WatchApp;
use ZendTop\Tui\WatchEntry;

final class SessionLockTest extends TestCase
{
    public function testSlowSessionStartTriggersDiagnosticSummaryTuiWatchHtmlAndMerge(): void
    {
        if (!\function_exists('session_start')) {
            $this->markTestSkipped('session extension not loaded');
        }

        $vendorDir = $this->tmpDir().'/vendor/acme/session';
        mkdir($vendorDir, 0777, true);
        $vendorFile = $vendorDir.'/SessionWrapper.php';
        file_put_contents($vendorFile, <<<'PHP'
<?php
class DelayedSessionHandler implements SessionHandlerInterface {
    public function __construct(private readonly int $delayMs) {}
    public function open(string $path, string $name): bool { return true; }
    public function close(): bool { return true; }
    public function read(string $id): string|false {
        if ($this->delayMs > 0) {
            $deadline = hrtime(true) + $this->delayMs * 1_000_000;
            do {
                usleep(2000);
            } while (hrtime(true) < $deadline);
        }
        return '';
    }
    public function write(string $id, string $data): bool { return true; }
    public function destroy(string $id): bool { return true; }
    public function gc(int $max_lifetime): int|false { return 0; }
}
function bootVendorSession(int $delayMs): void {
    ini_set('session.use_cookies', '0');
    session_set_save_handler(new DelayedSessionHandler($delayMs), true);
    session_id('zendtoptestsession01');
    session_start();
    session_write_close();
}
PHP);

        $vendorExport = var_export($vendorFile, true);
        $appFile = $this->tmpDir().'/app_session.php';
        $out = $this->tmpDir().'/slow_session.ztp';
        file_put_contents($appFile, <<<PHP
<?php
require {$vendorExport};
function dashboardAction(): void {
    bootVendorSession(28);
}
dashboardAction();
PHP);

        [$code, $summary, $err] = self::runShell([
            PHP_BINARY, self::binPath(), 'run', '--summary', '-o', $out, '--', PHP_BINARY, $appFile,
        ]);
        $this->assertSame(0, $code, $err);
        $this->assertStringContainsString('Session:', $summary);
        $this->assertStringContainsString('[SESS]', $summary);
        $this->assertStringContainsString('session_write_close()', $summary);

        $prof = ProfileLoader::loadFile($out);
        $this->assertSame(1, $prof->sessionCalls);
        $this->assertGreaterThanOrEqual(20_000_000, $prof->sessionNs);
        $this->assertSame('dashboardAction', $prof->sessionCaller);
        $this->assertSame('app_session.php', basename($prof->sessionFile));
        $this->assertSame(4, $prof->sessionLine);

        $sessDiag = null;
        $selfSession = false;
        foreach ($prof->diagnostics() as $d) {
            if (Diagnostic::KIND_SESSION === $d->kind) {
                $sessDiag = $d;
            }
            if (Diagnostic::KIND_CPU === $d->kind && 'session_start' === $d->title) {
                $selfSession = true;
            }
        }
        $this->assertNotNull($sessDiag);
        $this->assertSame('SESS', $sessDiag->badge);
        $this->assertSame('app_session.php:4', $sessDiag->shortLocation());
        $this->assertFalse($selfSession);

        $state = new AppState($prof);
        $ov = Ansi::strip(DashboardRenderer::renderFrame($state, 120, 32));
        $this->assertStringContainsString('SESS', $ov);
        $this->assertStringContainsString('session_start() lock wait', $ov);

        $app = new App(self::dummyDriver());
        $app->handleKey($state, 'enter', 120, 32);
        $this->assertSame(AppState::TAB_FLAME, $state->tab);

        $watch = new WatchApp(self::dummyDriver(), $this->tmpDir(), 'watch', '.', 'hint');
        $watch->profiles[] = WatchEntry::fromProfile($prof);
        $watchFrame = Ansi::strip($watch->renderFrame(110, 24));
        $this->assertStringContainsString('SESS', $watchFrame);
        $this->assertStringContainsString('sess ', $watchFrame);

        $html = HtmlFlamegraphExporter::export($prof);
        $this->assertStringContainsString('<span>session <b>', $html);

        // Merging two profiles preserves aggregated session_calls and slowest callsite
        $fastOut = $this->tmpDir().'/fast_session.ztp';
        $fastFile = $this->tmpDir().'/app_fast_session.php';
        file_put_contents($fastFile, <<<PHP
<?php
require {$vendorExport};
function fastAction(): void {
    bootVendorSession(0);
}
fastAction();
PHP);
        [$fastCode, , $fastErr] = self::runShell([
            PHP_BINARY, '-d', 'extension="'.self::extPath().'"', '-d', 'zendtop.output="'.$fastOut.'"', $fastFile,
        ]);
        $this->assertSame(0, $fastCode, $fastErr);

        $fastProf = ProfileLoader::loadFile($fastOut);
        $this->assertSame(1, $fastProf->sessionCalls);
        $this->assertLessThan(10_000_000, $fastProf->sessionNs);
        foreach ($fastProf->diagnostics() as $d) {
            $this->assertNotSame(Diagnostic::KIND_SESSION, $d->kind);
        }

        $mergedOut = $this->tmpDir().'/merged_session.ztp';
        $this->assertSame(2, ProfileLoader::mergeFilesToFile([$fastOut, $out], $mergedOut));
        $merged = ProfileLoader::loadFile($mergedOut);
        $this->assertSame(2, $merged->sessionCalls);
        $this->assertSame($fastProf->sessionNs + $prof->sessionNs, $merged->sessionNs);
        $this->assertSame('dashboardAction', $merged->sessionCaller);
    }
}
