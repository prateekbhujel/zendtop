<?php

declare(strict_types=1);

namespace ZendTop\Tests\Cli;

use ZendTop\Cli\ExtensionManager;
use ZendTop\Tests\TestCase;

final class ExtensionManagerTest extends TestCase
{
    public function testEnsureExtensionPathBuildsFromSourceWhenDownloadUnavailable(): void
    {
        $root = $this->tmpDir().'/extmgr';
        mkdir($root, 0777, true);
        $extFile = 'Windows' === \PHP_OS_FAMILY ? 'php_zendtop.dll' : 'zendtop.so';
        $builtPath = $root.'/ext/modules/'.$extFile;
        $buildCalls = 0;

        $mgr = new class($root, $builtPath, $buildCalls) extends ExtensionManager {
            public function __construct(
                string $rootDir,
                private readonly string $builtPath,
                private int &$buildCalls,
            ) {
                parent::__construct($rootDir);
            }

            protected function cachedBinaryPath(): ?string
            {
                return null;
            }

            protected function downloadPrebuiltExtension(): ?string
            {
                return null;
            }

            public function buildFromSource(): int
            {
                $this->buildCalls++;
                @mkdir(\dirname($this->builtPath), 0755, true);
                file_put_contents($this->builtPath, "\x7fELFdummy");

                return 0;
            }
        };

        $prevOverride = getenv('ZENDTOP_EXTENSION');
        putenv('ZENDTOP_EXTENSION');
        try {
            $path = $mgr->ensureExtensionPath();
            if ('Windows' === \PHP_OS_FAMILY) {
                $this->assertNull($path);
                $this->assertSame(0, $buildCalls);
            } else {
                $this->assertSame($builtPath, $path);
                $this->assertSame(1, $buildCalls);
            }
        } finally {
            putenv(false === $prevOverride ? 'ZENDTOP_EXTENSION' : 'ZENDTOP_EXTENSION='.$prevOverride);
        }
    }

    public function testEnsureExtensionPathDeletesUnloadableDownloadAndFallsBackToBuild(): void
    {
        $root = $this->tmpDir().'/extmgr-bad';
        mkdir($root, 0777, true);
        $extFile = 'Windows' === \PHP_OS_FAMILY ? 'php_zendtop.dll' : 'zendtop.so';
        $badDownload = $root.'/bad-download.so';
        file_put_contents($badDownload, "\x7fELFbad");
        $builtPath = $root.'/ext/modules/'.$extFile;
        $buildCalls = 0;

        $mgr = new class($root, $badDownload, $builtPath, $buildCalls) extends ExtensionManager {
            public function __construct(
                string $rootDir,
                private readonly string $badDownload,
                private readonly string $builtPath,
                private int &$buildCalls,
            ) {
                parent::__construct($rootDir);
            }

            protected function cachedBinaryPath(): ?string
            {
                return null;
            }

            protected function downloadPrebuiltExtension(): ?string
            {
                return $this->badDownload;
            }

            public function canLoadExtension(string $path): bool
            {
                return $path !== $this->badDownload;
            }

            public function buildFromSource(): int
            {
                $this->buildCalls++;
                @mkdir(\dirname($this->builtPath), 0755, true);
                file_put_contents($this->builtPath, "\x7fELFbuilt");

                return 0;
            }
        };

        $prevOverride = getenv('ZENDTOP_EXTENSION');
        putenv('ZENDTOP_EXTENSION');
        try {
            $path = $mgr->ensureExtensionPath();
            $this->assertFalse(file_exists($badDownload), 'Unloadable prebuilt download must be deleted.');
            if ('Windows' === \PHP_OS_FAMILY) {
                $this->assertNull($path);
                $this->assertSame(0, $buildCalls);
            } else {
                $this->assertSame($builtPath, $path);
                $this->assertSame(1, $buildCalls);
            }
        } finally {
            putenv(false === $prevOverride ? 'ZENDTOP_EXTENSION' : 'ZENDTOP_EXTENSION='.$prevOverride);
        }
    }

    public function testEnsureExtensionPathKeepsLoadableDownloadWithoutBuilding(): void
    {
        $root = $this->tmpDir().'/extmgr-ok';
        mkdir($root, 0777, true);
        $goodDownload = $root.'/good-download.so';
        file_put_contents($goodDownload, "\x7fELFgood");
        $buildCalls = 0;

        $mgr = new class($root, $goodDownload, $buildCalls) extends ExtensionManager {
            public function __construct(
                string $rootDir,
                private readonly string $goodDownload,
                private int &$buildCalls,
            ) {
                parent::__construct($rootDir);
            }

            protected function cachedBinaryPath(): ?string
            {
                return null;
            }

            protected function downloadPrebuiltExtension(): ?string
            {
                return $this->goodDownload;
            }

            public function canLoadExtension(string $path): bool
            {
                return $path === $this->goodDownload;
            }

            public function buildFromSource(): int
            {
                $this->buildCalls++;

                return 0;
            }
        };

        $prevOverride = getenv('ZENDTOP_EXTENSION');
        putenv('ZENDTOP_EXTENSION');
        try {
            $path = $mgr->ensureExtensionPath();
            $this->assertSame($goodDownload, $path);
            $this->assertTrue(file_exists($goodDownload));
            $this->assertSame(0, $buildCalls);
        } finally {
            putenv(false === $prevOverride ? 'ZENDTOP_EXTENSION' : 'ZENDTOP_EXTENSION='.$prevOverride);
        }
    }
}
