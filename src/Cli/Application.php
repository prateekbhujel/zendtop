<?php

declare(strict_types=1);

namespace ZendTop\Cli;

use ZendTop\Export\HtmlFlamegraphExporter;
use ZendTop\Export\MarkdownDiffExporter;
use ZendTop\Format;
use ZendTop\Profile\Diagnostic;
use ZendTop\Profile\HttpGroup;
use ZendTop\Profile\Profile;
use ZendTop\Profile\ProfileChecker;
use ZendTop\Profile\ProfileDiff;
use ZendTop\Profile\ProfileLoader;
use ZendTop\Profile\RedisGroup;
use ZendTop\Profile\ScalingAnalyzer;
use ZendTop\Profile\SqlGroup;
use ZendTop\Terminal\NativeTerminalDriver;
use ZendTop\Terminal\PosixTerminalDriver;
use ZendTop\Terminal\TerminalDriver;
use ZendTop\Terminal\WindowsTerminalDriver;
use ZendTop\Terminal\ZendTopTerminalDriver;
use ZendTop\Tui\App;
use ZendTop\Tui\AppState;
use ZendTop\Tui\ChoiceMenu;
use ZendTop\Tui\ChoiceOption;
use ZendTop\Tui\WatchApp;
use ZendTop\Web\WebUiProcess;

final class Application
{
    public const VERSION = '0.3.0';

    // An explicit CLI capture should also work with a worker's php.ini.
    private const CAPTURE_SETTINGS = ['zendtop.worker=0', 'zendtop.sample_rate=1', 'zendtop.min_wall_ms=0'];

    public function __construct(
        private readonly string $rootDir,
    ) {}

    /** @param list<string> $argv */
    public function run(array $argv): int
    {
        $hasCmd = isset($argv[1]);
        $cmd = $argv[1] ?? '';
        $args = \array_slice($argv, 2);

        if ($this->shouldReexecForNativeTty($cmd, $args)) {
            $extPath = $this->ensureExtensionPath();
            if (null !== $extPath) {
                $env = getenv();
                unset($env['ZENDTOP_OUT'], $env['ZENDTOP_OUT_DIR'], $env['ZENDTOP_TRIGGER']);
                $env['ZENDTOP_TUI_REEXEC'] = '1';
                $reexecCmd = [
                    PHP_BINARY,
                    '-d', self::iniSetting('extension', $extPath),
                    '-d', 'zendtop.output=',
                    '-d', 'zendtop.output_dir=',
                    '-d', 'zendtop.trigger=',
                    ...$argv,
                ];
                $proc = proc_open($reexecCmd, [0 => \STDIN, 1 => \STDOUT, 2 => \STDERR], $pipes, getcwd() ?: null, $env);
                if (\is_resource($proc)) {
                    return proc_close($proc);
                }
            }
        }

        return $this->dispatch($cmd, $args, $hasCmd);
    }

    /** @param list<string> $args */
    private function dispatch(string $cmd, array $args, bool $hasCmd): int
    {
        return match ($cmd) {
            '' => $this->isInteractiveTty() ? $this->cmdInteractiveHome() : $this->cmdHelp(false),
            'run' => $this->cmdRun($args),
            'serve' => $this->cmdServe($args),
            'watch' => $this->cmdWatch($args),
            'view' => $this->cmdView($args),
            'diff' => $this->cmdDiff($args),
            'scale' => $this->cmdScale($args),
            'check' => $this->cmdCheck($args),
            'html' => $this->cmdHtml($args),
            'bench' => $this->cmdBench($args),
            'build' => $this->cmdBuild(),
            'doctor' => $this->cmdDoctor(),
            '-v', '--version', 'version' => $this->cmdVersion(),
            'help', '-h', '--help' => $this->cmdHelp($hasCmd),
            default => $this->cmdUnknown($cmd, $args),
        };
    }

    /** @param list<string> $args */
    private function cmdUnknown(string $cmd, array $args = []): int
    {
        $suggestion = self::suggestCommand($cmd);
        if (null !== $suggestion && $this->isInteractiveTty()) {
            $preview = 'zendtop '.$suggestion.([] !== $args ? ' '.implode(' ', $args) : '');
            $menu = new ChoiceMenu(
                'Did you mean?',
                "Unknown command \"{$cmd}\". Did you mean \"{$suggestion}\"?",
                [
                    new ChoiceOption('Y', "Yes, run `{$preview}`", '', true),
                    new ChoiceOption('N', 'No, cancel', '', false),
                ],
                'Y/N or Enter confirm · Esc cancel',
            );
            $choice = $menu->pick($this->createDriver());
            if (null !== $choice && true === $choice->value) {
                return $this->dispatch($suggestion, $args, true);
            }

            return 2;
        }

        fwrite(\STDERR, "Unknown command: {$cmd}\n");
        if (null !== $suggestion) {
            fwrite(\STDERR, "Did you mean `{$suggestion}`?\n");
        }
        fwrite(\STDERR, "Run `zendtop --help` for available commands.\n");

        return 2;
    }

    public static function suggestCommand(string $cmd): ?string
    {
        $needle = strtolower(trim($cmd));
        if ('' === $needle || str_starts_with($needle, '-')) {
            return null;
        }
        $commands = ['run', 'serve', 'watch', 'view', 'diff', 'scale', 'check', 'html', 'bench', 'build', 'doctor', 'version', 'help'];
        $best = null;
        $bestDist = 3;
        foreach ($commands as $cand) {
            $dist = levenshtein($needle, $cand);
            if ($dist < $bestDist) {
                $bestDist = $dist;
                $best = $cand;
            }
        }
        if (null !== $best) {
            return $best;
        }
        if (\strlen($needle) >= 2) {
            $matches = array_values(array_filter($commands, static fn (string $c): bool => str_starts_with($c, $needle)));
            if (1 === \count($matches)) {
                return $matches[0];
            }
        }

        return null;
    }

    /** @param list<string> $args */
    private function cmdRun(array $args): int
    {
        $outPath = null;
        $htmlPath = null;
        $summaryOnly = false;
        $allInternals = false;
        $extraInternals = [];
        $initialTab = null;
        $initialTabRaw = null;
        $cmdTokens = [];

        $inCmd = false;
        for ($i = 0, $n = \count($args); $i < $n; $i++) {
            $a = $args[$i];
            if ($inCmd) {
                $cmdTokens[] = $a;
                continue;
            }
            if ('--' === $a) {
                $inCmd = true;
                continue;
            }
            if ('-h' === $a || '--help' === $a) {
                fwrite(\STDOUT, "Usage: zendtop run [-o saved.ztp] [--summary] [--html=flame.html] [--tab=overview|flame|sql] [--internals=fn*] [--all-internals] [--] <script.php | php ...>\n");

                return 0;
            }
            if ('-o' === $a || '--out' === $a) {
                $outPath = $args[++$i] ?? null;
                continue;
            }
            if (str_starts_with($a, '--out=')) {
                $outPath = substr($a, 6);
                continue;
            }
            if ('--html' === $a) {
                $htmlPath = $args[++$i] ?? null;
                continue;
            }
            if (str_starts_with($a, '--html=')) {
                $htmlPath = substr($a, 7);
                continue;
            }
            if ('--summary' === $a) {
                $summaryOnly = true;
                continue;
            }
            if ('--all-internals' === $a) {
                $allInternals = true;
                continue;
            }
            if ('--internals' === $a) {
                $val = $args[++$i] ?? '';
                if ('' !== $val) {
                    $extraInternals[] = $val;
                }
                continue;
            }
            if (str_starts_with($a, '--internals=')) {
                $val = substr($a, 12);
                if ('' !== $val) {
                    $extraInternals[] = $val;
                }
                continue;
            }
            if (str_starts_with($a, '--tab=')) {
                $initialTabRaw = substr($a, 6);
                $initialTab = $this->parseTab($initialTabRaw);
                continue;
            }
            $cmdTokens[] = $a;
            $inCmd = true;
        }

        $internalsSpec = implode(',', $extraInternals);

        if ([] === $cmdTokens && '' !== $outPath && '' !== $htmlPath && $this->isInteractiveTty()) {
            $askOutput = !$summaryOnly && null === $outPath && null === $htmlPath && null === $initialTab;
            $picked = $this->pickInteractiveRunArgs($askOutput);
            if (null === $picked) {
                return 0;
            }

            $preserved = [];
            if ($summaryOnly) {
                $preserved[] = '--summary';
            }
            if ($allInternals) {
                $preserved[] = '--all-internals';
            }
            foreach ($extraInternals as $pat) {
                $preserved[] = '--internals='.$pat;
            }
            if (null !== $outPath) {
                $preserved[] = '--out='.$outPath;
            }
            if (null !== $htmlPath) {
                $preserved[] = '--html='.$htmlPath;
            }
            if (null !== $initialTabRaw) {
                $preserved[] = '--tab='.$initialTabRaw;
            }

            return $this->cmdRun([...$preserved, ...$picked]);
        }

        if ([] === $cmdTokens || '' === $outPath || '' === $htmlPath) {
            fwrite(\STDERR, "Usage: zendtop run [--out=file.ztp] [--summary] [--html=flame.html] -- php <script.php> [args...]\n");

            return 2;
        }

        $usesNoIni = self::hasNoIniFlag($cmdTokens);
        $preloaded = $this->isPreloadedGlobally();
        $needsExtension = !$preloaded || $usesNoIni;
        $extPath = $needsExtension ? $this->ensureExtensionPath() : null;
        if ($needsExtension && null === $extPath) {
            fwrite(\STDERR, "zendtop.so not found and could not be downloaded or built. Run `zendtop build`.\n");

            return 1;
        }

        $runDir = sys_get_temp_dir().\DIRECTORY_SEPARATOR.'zendtop-run-'.getmypid().'-'.bin2hex(random_bytes(4));
        $iniDir = $runDir.\DIRECTORY_SEPARATOR.'ini';
        if (!@mkdir($iniDir, 0700, true)) {
            fwrite(\STDERR, "Cannot create temporary directory {$iniDir}.\n");
            self::removeDirRecursive($runDir);

            return 1;
        }

        $tempFile = false;
        if (null === $outPath) {
            $outPath = $runDir.\DIRECTORY_SEPARATOR.'merged.ztp';
            $tempFile = true;
        }

        // Write a temporary scan-dir INI so BOTH the parent command AND spawned PHP child
        // processes (e.g. `php artisan test` -> `vendor/bin/phpunit`) inherit zendtop cleanly.
        $iniLines = [];
        if (!$preloaded) {
            $iniLines[] = self::iniSetting('extension', $extPath);
        }
        $iniLines[] = 'zendtop.output=""';
        $iniLines[] = self::iniSetting('zendtop.output_dir', $runDir);
        $iniLines[] = 'zendtop.trigger=""';
        array_push($iniLines, ...self::CAPTURE_SETTINGS);
        if ($allInternals) {
            $iniLines[] = 'zendtop.all_internals=1';
        }
        if ('' !== $internalsSpec) {
            $iniLines[] = self::iniSetting('zendtop.internals', $internalsSpec);
        }
        $ini = implode("\n", $iniLines)."\n";
        if (\strlen($ini) !== @file_put_contents($iniDir.\DIRECTORY_SEPARATOR.'99-zendtop.ini', $ini)) {
            fwrite(\STDERR, "Cannot write temporary PHP configuration in {$iniDir}.\n");
            self::removeDirRecursive($runDir);

            return 1;
        }

        $execCmd = $this->buildRunCommand($cmdTokens, $usesNoIni ? $extPath : null, $usesNoIni ? $runDir : null, $usesNoIni && $allInternals, $usesNoIni ? $internalsSpec : '');

        $env = getenv();
        unset($env['ZENDTOP_OUT'], $env['ZENDTOP_TRIGGER'], $env['ZENDTOP_INTERNALS'], $env['ZENDTOP_ALL_INTERNALS']);
        $env['ZENDTOP_OUT_DIR'] = $runDir;
        $existingScan = $env['PHP_INI_SCAN_DIR'] ?? null;
        if (\is_string($existingScan) && '' !== $existingScan) {
            $env['PHP_INI_SCAN_DIR'] = $existingScan.\PATH_SEPARATOR.$iniDir;
        } else {
            // Leading PATH_SEPARATOR preserves PHP's compiled-in PHP_CONFIG_FILE_SCAN_DIR
            $env['PHP_INI_SCAN_DIR'] = \PATH_SEPARATOR.$iniDir;
        }
        if ($allInternals) {
            $env['ZENDTOP_ALL_INTERNALS'] = '1';
        }
        if ('' !== $internalsSpec) {
            $env['ZENDTOP_INTERNALS'] = self::sanitizeIniValue($internalsSpec);
        }

        try {
            $t0 = hrtime(true);
            $descriptors = [0 => \STDIN, 1 => \STDOUT, 2 => \STDERR];
            $proc = proc_open($execCmd, $descriptors, $pipes, getcwd() ?: null, $env);
            if (!\is_resource($proc)) {
                fwrite(\STDERR, "Failed to launch target command.\n");

                return 1;
            }
            $exitCode = proc_close($proc);
            $cmdWallNs = max(0, hrtime(true) - $t0);

            $captured = glob($runDir.\DIRECTORY_SEPARATOR.'*.ztp') ?: [];
            sort($captured);

            if ([] === $captured) {
                fwrite(\STDERR, "Target finished (exit {$exitCode}) but no profile was written.\n");

                return $exitCode ?: 1;
            }

            if (1 === \count($captured)) {
                $loadPath = $captured[0];
                if (!$tempFile) {
                    if (!self::saveProfileFile($captured[0], $outPath)) {
                        fwrite(\STDERR, "Target finished (exit {$exitCode}) but could not save profile to {$outPath}.\n");

                        return $exitCode ?: 1;
                    }
                    $loadPath = $outPath;
                }
            } else {
                $mergedCount = ProfileLoader::mergeFilesToFile($captured, $outPath, $cmdWallNs);
                if (0 === $mergedCount) {
                    fwrite(\STDERR, "Target finished (exit {$exitCode}) but could not merge captured profiles into {$outPath}.\n");

                    return $exitCode ?: 1;
                }
                $loadPath = $outPath;
            }

            $profile = ProfileLoader::loadFile($loadPath);

            if (null !== $htmlPath && !self::writeHtml($profile, $htmlPath)) {
                $exitCode = $exitCode ?: 1;
            }

            if ($summaryOnly || !stream_isatty(\STDOUT) || !stream_isatty(\STDIN)) {
                $this->printSummary($profile, $tempFile ? null : $outPath);
            } else {
                $app = new App($this->createDriver());
                $app->run($profile, null, $initialTab);
            }
        } finally {
            self::removeDirRecursive($runDir);
        }

        return $exitCode;
    }

    /** @param list<string> $args */
    private function cmdServe(array $args): int
    {
        $host = '127.0.0.1';
        $port = 8000;
        $docroot = null;
        $router = null;
        $allInternals = false;
        $extraInternals = [];
        $webEnabled = false;
        $webPort = 0;
        $webStrictPort = false;

        for ($i = 0, $n = \count($args); $i < $n; $i++) {
            $a = $args[$i];
            if ('-h' === $a || '--help' === $a) {
                fwrite(\STDOUT, "Usage: zendtop serve [--host=127.0.0.1] [--port=8000] [--docroot=public] [--web[=PORT]] [--internals=fn*] [--all-internals] [router.php]\n");

                return 0;
            }
            if ('--host' === $a) {
                $host = $args[++$i] ?? $host;
            } elseif (str_starts_with($a, '--host=')) {
                $host = substr($a, 7);
            } elseif ('--port' === $a || '-p' === $a) {
                $port = max(1, (int) ($args[++$i] ?? $port));
            } elseif (str_starts_with($a, '--port=')) {
                $port = max(1, (int) substr($a, 7));
            } elseif ('--docroot' === $a || '-t' === $a) {
                $docroot = $args[++$i] ?? null;
            } elseif (str_starts_with($a, '--docroot=')) {
                $docroot = substr($a, 10);
            } elseif ('--web' === $a) {
                $webEnabled = true;
            } elseif (str_starts_with($a, '--web=')) {
                $parsedPort = self::parseWebPort(substr($a, 6));
                if (null === $parsedPort) {
                    fwrite(\STDERR, "Invalid --web port. Expected an integer between 1 and 65535.\n");

                    return 2;
                }
                $webEnabled = true;
                $webPort = $parsedPort;
                $webStrictPort = true;
            } elseif ('--all-internals' === $a) {
                $allInternals = true;
            } elseif ('--internals' === $a) {
                $val = $args[++$i] ?? '';
                if ('' !== $val) {
                    $extraInternals[] = $val;
                }
            } elseif (str_starts_with($a, '--internals=')) {
                $val = substr($a, 12);
                if ('' !== $val) {
                    $extraInternals[] = $val;
                }
            } elseif (null === $router && !str_starts_with($a, '-')) {
                $router = $a;
            }
        }
        $internalsSpec = implode(',', $extraInternals);

        if ($webStrictPort && $webPort === $port) {
            fwrite(\STDERR, "The --web port ({$webPort}) must differ from the app server port ({$port}).\n");

            return 2;
        }

        $cwd = getcwd() ?: '.';
        if (null === $docroot) {
            $docroot = is_dir($cwd.'/public') ? $cwd.'/public' : $cwd;
        }
        if (!is_dir($docroot)) {
            fwrite(\STDERR, "Document root \"{$docroot}\" does not exist.\n");

            return 2;
        }

        $preloaded = $this->isPreloadedGlobally();
        $extPath = $preloaded ? null : $this->ensureExtensionPath();
        if (!$preloaded && null === $extPath) {
            fwrite(\STDERR, "zendtop extension not found and could not be downloaded or built. Run `zendtop build`.\n");

            return 1;
        }

        $watchDir = sys_get_temp_dir().'/zendtop-serve-'.getmypid().'-'.bin2hex(random_bytes(3));
        if (!@mkdir($watchDir, 0700, true)) {
            fwrite(\STDERR, "Cannot create temporary directory {$watchDir}.\n");

            return 1;
        }

        $tempRouter = null;
        if (null === $router && is_file($docroot.'/index.php')) {
            $tempRouter = $watchDir.'/.router.php';
            $code = self::buildServeRouterCode($docroot, $docroot.'/index.php');
            if (\strlen($code) !== @file_put_contents($tempRouter, $code)) {
                fwrite(\STDERR, "Cannot write temporary router {$tempRouter}.\n");
                self::removeDirRecursive($watchDir);

                return 1;
            }
            $router = $tempRouter;
        }

        $serverCmd = [PHP_BINARY];
        if (null !== $extPath) {
            $serverCmd[] = '-d';
            $serverCmd[] = self::iniSetting('extension', $extPath);
        }
        $serverCmd[] = '-d';
        $serverCmd[] = 'zendtop.output=';
        $serverCmd[] = '-d';
        $serverCmd[] = self::iniSetting('zendtop.output_dir', $watchDir);
        $serverCmd[] = '-d';
        $serverCmd[] = 'zendtop.trigger=';
        foreach (self::CAPTURE_SETTINGS as $setting) {
            $serverCmd[] = '-d';
            $serverCmd[] = $setting;
        }
        if ($allInternals) {
            $serverCmd[] = '-d';
            $serverCmd[] = 'zendtop.all_internals=1';
        }
        if ('' !== $internalsSpec) {
            $serverCmd[] = '-d';
            $serverCmd[] = self::iniSetting('zendtop.internals', $internalsSpec);
        }
        $serverCmd[] = '-S';
        $serverCmd[] = "{$host}:{$port}";
        $serverCmd[] = '-t';
        $serverCmd[] = $docroot;
        if (null !== $router) {
            $serverCmd[] = $router;
        }

        $env = getenv();
        unset($env['ZENDTOP_OUT'], $env['ZENDTOP_TRIGGER'], $env['ZENDTOP_INTERNALS'], $env['ZENDTOP_ALL_INTERNALS']);
        $env['ZENDTOP_OUT_DIR'] = $watchDir;
        if ($allInternals) {
            $env['ZENDTOP_ALL_INTERNALS'] = '1';
        }
        if ('' !== $internalsSpec) {
            $env['ZENDTOP_INTERNALS'] = self::sanitizeIniValue($internalsSpec);
        }

        $nullDev = 'Windows' === \PHP_OS_FAMILY ? 'NUL' : '/dev/null';
        $errLog = $watchDir.'/.server.log';
        $proc = proc_open(
            $serverCmd,
            [0 => ['file', $nullDev, 'r'], 1 => ['file', $errLog, 'w'], 2 => ['file', $errLog, 'w']],
            $pipes,
            $cwd,
            $env,
        );
        if (!\is_resource($proc)) {
            fwrite(\STDERR, "Failed to start PHP dev server on {$host}:{$port}.\n");
            self::removeDirRecursive($watchDir);

            return 1;
        }

        $webUi = null;
        $stopped = false;
        $signalsInstalled = false;
        if (\function_exists('pcntl_signal') && \function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
            $onSignal = static function () use (&$stopped): void {
                $stopped = true;
            };
            pcntl_signal(\SIGINT, $onSignal);
            pcntl_signal(\SIGTERM, $onSignal);
            $signalsInstalled = true;
        }

        try {
            // A socket probe can succeed against a different server already on this port.
            $bound = false;
            $deadline = microtime(true) + 1.5;
            while (!$stopped && microtime(true) < $deadline) {
                $status = proc_get_status($proc);
                if (!$status['running']) {
                    $log = is_file($errLog) ? trim((string) file_get_contents($errLog)) : '';
                    fwrite(\STDERR, "PHP server failed to start on {$host}:{$port}.\n");
                    if ('' !== $log) {
                        fwrite(\STDERR, $log."\n");
                    }
                    fwrite(\STDERR, "Tip: if port {$port} is already in use, try: zendtop serve --port=".($port + 1)."\n");

                    return 1;
                }
                if (str_contains((string) file_get_contents($errLog), 'Development Server (')) {
                    $bound = true;
                    break;
                }
                usleep(50_000);
            }

            $url = "http://{$host}:{$port}";
            $appLinkUrl = ('0.0.0.0' === $host || '::' === $host || '[::]' === $host) ? "http://127.0.0.1:{$port}" : $url;
            $defaultWebPort = $webStrictPort ? $webPort : ($port < 65535 ? $port + 1 : 0);
            $startWebUi = function (bool $openBrowser = false) use (&$webUi, $watchDir, $url, $appLinkUrl, $defaultWebPort, $webStrictPort): string {
                if (null === $webUi || !$webUi->isRunning()) {
                    $webUi = WebUiProcess::start(
                        $this->rootDir,
                        $watchDir,
                        'serve',
                        $url,
                        $appLinkUrl,
                        $defaultWebPort,
                        $webStrictPort,
                    );
                }
                if ($openBrowser) {
                    self::openBrowserUrl($webUi->url());
                }

                return $webUi->url();
            };

            if ($webEnabled) {
                try {
                    $startWebUi(false);
                } catch (\Throwable $e) {
                    fwrite(\STDERR, 'Failed to start local web UI: '.$e->getMessage()."\n");

                    return 1;
                }
            }

            if (!stream_isatty(\STDOUT) || !stream_isatty(\STDIN)) {
                fwrite(\STDOUT, "zendtop serve listening at {$url} (docroot: {$docroot}, dir: {$watchDir})\n");
                if (null !== $webUi) {
                    fwrite(\STDOUT, "zendtop web UI listening at {$webUi->url()}\n");
                }
                fflush(\STDOUT);
                if (!$bound && !$stopped) {
                    fwrite(\STDERR, "Warning: timed out waiting for PHP to confirm startup at {$url}.\n");
                }
                while (!$stopped && proc_get_status($proc)['running']) {
                    if (null !== $webUi && !$webUi->isRunning()) {
                        fwrite(\STDERR, "zendtop local web UI exited unexpectedly.\n");

                        return 1;
                    }
                    usleep(100_000);
                }

                if (!$stopped) {
                    fwrite(\STDERR, "PHP server exited unexpectedly.\n");

                    return 1;
                }

                return 0;
            }

            $hint = "Open {$url} (docroot: {$docroot})\n"
                .(null !== $webUi ? "Web UI: {$webUi->url()} (read-only loopback)\n" : "Press w to open the optional local browser view.\n")
                ."Requests stream here live. Press Enter to inspect.";

            $watch = new WatchApp(
                $this->createDriver(),
                $watchDir,
                'serve',
                $url,
                $hint,
                static fn (): string => $startWebUi(true),
                $webUi?->url(),
            );
            $watch->run();

            return 0;
        } finally {
            if ($signalsInstalled) {
                pcntl_signal(\SIGINT, \SIG_DFL);
                pcntl_signal(\SIGTERM, \SIG_DFL);
            }
            if (null !== $webUi) {
                $webUi->stop();
            }
            if (\is_resource($proc)) {
                $st = proc_get_status($proc);
                $pid = (int) ($st['pid'] ?? 0);
                @proc_terminate($proc);
                if ('Windows' === \PHP_OS_FAMILY && $pid > 0) {
                    @exec('taskkill /F /T /PID '.$pid.' >NUL 2>&1');
                } elseif ($pid > 0) {
                    $killDeadline = microtime(true) + 1.0;
                    while (microtime(true) < $killDeadline && proc_get_status($proc)['running']) {
                        usleep(20_000);
                    }
                    if (proc_get_status($proc)['running']) {
                        @proc_terminate($proc, 9);
                    }
                }
                @proc_close($proc);
            }
            foreach (scandir($watchDir) ?: [] as $entry) {
                if ('.' === $entry || '..' === $entry) {
                    continue;
                }
                @unlink($watchDir.\DIRECTORY_SEPARATOR.$entry);
            }
            @rmdir($watchDir);
        }
    }

    /**
     * Resolves CLI watch targets: explicit `name=dir` pairs, configured app names from zendtop.json,
     * plain directories, or configured `apps` when no arguments are passed.
     *
     * @param list<string> $args
     * @return array<int|string, string>
     */
    public static function parseWatchArgs(array $args, ?string $cwd = null): array
    {
        $configuredApps = ConfigLoader::loadAppsFromCwd($cwd);
        $raw = array_values(array_filter($args, static fn (string $a): bool => '' !== $a && !str_starts_with($a, '-')));
        if ([] === $raw) {
            if ([] !== $configuredApps) {
                return $configuredApps;
            }

            return [sys_get_temp_dir().\DIRECTORY_SEPARATOR.'zendtop-watch'];
        }

        /** @var array<int|string, string> $targets */
        $targets = [];
        foreach ($raw as $item) {
            if (1 === preg_match('/^([A-Za-z0-9_.-]+)=(.+)$/', $item, $m)) {
                $targets[$m[1]] = $m[2];
            } elseif (isset($configuredApps[$item]) && !is_dir($item)) {
                $targets[$item] = $configuredApps[$item];
            } else {
                $targets[] = $item;
            }
        }

        return $targets;
    }

    /** @param list<string> $args */
    private function cmdWatch(array $args): int
    {
        $webEnabled = false;
        $webPort = 0;
        $webStrictPort = false;

        foreach ($args as $a) {
            if ('-h' === $a || '--help' === $a) {
                fwrite(\STDOUT, "Usage: zendtop watch [--web[=PORT]] [dir|app|name=dir ...]\n");
                fwrite(\STDOUT, "When no arguments are given, loads \"apps\" from zendtop.json if present.\n");

                return 0;
            }
            if ('--web' === $a) {
                $webEnabled = true;
            } elseif (str_starts_with($a, '--web=')) {
                $parsedPort = self::parseWebPort(substr($a, 6));
                if (null === $parsedPort) {
                    fwrite(\STDERR, "Invalid --web port. Expected an integer between 1 and 65535.\n");

                    return 2;
                }
                $webEnabled = true;
                $webPort = $parsedPort;
                $webStrictPort = true;
            }
        }

        try {
            $targets = self::parseWatchArgs($args);
        } catch (\RuntimeException $e) {
            fwrite(\STDERR, 'Error: '.$e->getMessage()."\n");

            return 2;
        }
        foreach ($targets as $dir) {
            if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
                fwrite(\STDERR, "Unable to create watch directory: {$dir}\n");

                return 1;
            }
        }

        $named = [];
        $displayParts = [];
        foreach ($targets as $key => $dir) {
            if (\is_string($key)) {
                $named[] = $key;
                $displayParts[] = "{$key} ({$dir})";
            } else {
                $displayParts[] = $dir;
            }
        }

        if (\count($named) === \count($targets) && [] !== $named) {
            $targetLabel = implode(', ', $named);
        } elseif (1 === \count($targets)) {
            $targetLabel = (string) reset($targets);
        } else {
            $targetLabel = \count($targets).' dirs';
        }

        $webUi = null;
        $defaultWebPort = $webStrictPort ? $webPort : 8001;
        $startWebUi = function (bool $openBrowser = false) use (&$webUi, $targets, $targetLabel, $defaultWebPort, $webStrictPort): string {
            if (null === $webUi || !$webUi->isRunning()) {
                $webUi = WebUiProcess::start(
                    $this->rootDir,
                    $targets,
                    'watch',
                    $targetLabel,
                    null,
                    $defaultWebPort,
                    $webStrictPort,
                );
            }
            if ($openBrowser) {
                self::openBrowserUrl($webUi->url());
            }

            return $webUi->url();
        };

        $stopped = false;
        $signalsInstalled = false;
        if ($webEnabled && (!stream_isatty(\STDOUT) || !stream_isatty(\STDIN))
            && \function_exists('pcntl_signal') && \function_exists('pcntl_async_signals')
        ) {
            pcntl_async_signals(true);
            $onSignal = static function () use (&$stopped): void {
                $stopped = true;
            };
            pcntl_signal(\SIGINT, $onSignal);
            pcntl_signal(\SIGTERM, $onSignal);
            $signalsInstalled = true;
        }

        try {
            if ($webEnabled) {
                try {
                    $startWebUi(false);
                } catch (\Throwable $e) {
                    fwrite(\STDERR, 'Failed to start local web UI: '.$e->getMessage()."\n");

                    return 1;
                }
            }

            if (!stream_isatty(\STDOUT) || !stream_isatty(\STDIN)) {
                if (null !== $webUi) {
                    fwrite(\STDOUT, "zendtop web UI listening at {$webUi->url()} (watching ".implode(', ', $displayParts).")\n");
                    fflush(\STDOUT);
                    while (!$stopped && $webUi->isRunning()) {
                        usleep(100_000);
                    }

                    return $stopped ? 0 : 1;
                }

                fwrite(\STDOUT, 'Watching '.implode(', ', $displayParts)." (interactive TTY required for TUI).\n");

                return 0;
            }

            $iniLines = [];
            $shown = 0;
            foreach ($targets as $key => $dir) {
                if ($shown >= 4) {
                    break;
                }
                $appTag = \is_string($key) ? "  zendtop.app={$key}" : '';
                $iniLines[] = "  zendtop.output_dir={$dir}{$appTag}";
                $shown++;
            }
            if (\count($targets) > 4) {
                $iniLines[] = '  ... (+'.(\count($targets) - 4).' more)';
            }
            $hint = 'Watching '.implode(', ', $displayParts)."\n\n"
                .(null !== $webUi ? "Web UI: {$webUi->url()} (read-only loopback)\n\n" : "Press w to open the optional local browser view.\n\n")
                ."In php.ini:\n"
                .implode("\n", $iniLines)."\n"
                ."  zendtop.trigger=<secret>   (required on prod)\n\n"
                ."Trigger one request:\n"
                .'  curl -H "X-ZendTop: <secret>" https://your-app.com/slow-page';

            $watch = new WatchApp(
                $this->createDriver(),
                $targets,
                'watch',
                $targetLabel,
                $hint,
                static fn (): string => $startWebUi(true),
                $webUi?->url(),
            );
            $watch->run();

            return 0;
        } finally {
            if ($signalsInstalled) {
                pcntl_signal(\SIGINT, \SIG_DFL);
                pcntl_signal(\SIGTERM, \SIG_DFL);
            }
            if (null !== $webUi) {
                $webUi->stop();
            }
        }
    }

    private static function parseWebPort(string $raw): ?int
    {
        if (!ctype_digit($raw)) {
            return null;
        }
        $port = (int) $raw;

        return ($port >= 1 && $port <= 65535) ? $port : null;
    }

    private static function openBrowserUrl(string $url): void
    {
        if ('1' === trim((string) getenv('ZENDTOP_NO_BROWSER'))) {
            return;
        }
        if (1 !== preg_match('/^http:\/\/127\.0\.0\.1:\d{1,5}$/', $url)) {
            return;
        }
        $cmd = match (\PHP_OS_FAMILY) {
            'Darwin' => ['open', $url],
            'Windows' => ['cmd', '/C', 'start', '', $url],
            default => ['sh', '-c', 'command -v xdg-open >/dev/null 2>&1 && (xdg-open "$1" >/dev/null 2>&1 &)', '_', $url],
        };
        $nullDev = 'Windows' === \PHP_OS_FAMILY ? 'NUL' : '/dev/null';
        $p = @proc_open($cmd, [0 => ['file', $nullDev, 'r'], 1 => ['file', $nullDev, 'w'], 2 => ['file', $nullDev, 'w']], $pipes);
        if (\is_resource($p)) {
            @proc_close($p);
        }
    }

    /** @param list<string> $args */
    private function cmdView(array $args): int
    {
        $path = null;
        $summaryOnly = false;
        $initialTab = null;

        foreach ($args as $a) {
            if ('-h' === $a || '--help' === $a) {
                fwrite(\STDOUT, "Usage: zendtop view <profile.ztp> [--tab=overview|flame|sql] [--summary]\n");

                return 0;
            }
            if ('--summary' === $a) {
                $summaryOnly = true;
            } elseif (str_starts_with($a, '--tab=')) {
                $initialTab = $this->parseTab(substr($a, 6));
            } elseif (null === $path) {
                $path = $a;
            }
        }

        if (null === $path) {
            if ($this->isInteractiveTty()) {
                $path = $this->pickInteractiveZtpFile('Open a profile');
                if (null === $path) {
                    return 0;
                }
            } else {
                fwrite(\STDERR, "Usage: zendtop view <profile.ztp> [--tab=overview|flame|sql] [--summary]\n");

                return 2;
            }
        }

        $profile = ProfileLoader::loadFile($path);
        if ($summaryOnly || !stream_isatty(\STDOUT) || !stream_isatty(\STDIN)) {
            $this->printSummary($profile, $path);

            return 0;
        }

        $app = new App($this->createDriver());
        $app->run($profile, null, $initialTab);

        return 0;
    }

    /** @param list<string> $args */
    private function cmdDiff(array $args): int
    {
        $markdown = false;
        $files = [];
        foreach ($args as $a) {
            if ('-h' === $a || '--help' === $a) {
                fwrite(\STDOUT, "Usage: zendtop diff <before.ztp> <after.ztp> [--markdown]\n");

                return 0;
            }
            if ('--markdown' === $a || '--md' === $a) {
                $markdown = true;
            } else {
                $files[] = $a;
            }
        }

        if (\count($files) < 2) {
            if ($this->isInteractiveTty()) {
                if (0 === \count($files)) {
                    $first = $this->pickInteractiveZtpFile('Compare profiles (1/2: pick before)');
                    if (null === $first) {
                        return 0;
                    }
                    $files[] = $first;
                }
                $second = $this->pickInteractiveZtpFile('Compare profiles (2/2: pick after)', $files[0]);
                if (null === $second) {
                    return 0;
                }
                $files[] = $second;
            } else {
                fwrite(\STDERR, "Usage: zendtop diff <before.ztp> <after.ztp> [--markdown]\n");

                return 2;
            }
        }

        $before = ProfileLoader::loadFile($files[0]);
        $after = ProfileLoader::loadFile($files[1]);
        $diff = ProfileDiff::compare($before, $after);

        if ($markdown || !stream_isatty(\STDOUT) || !stream_isatty(\STDIN)) {
            fwrite(\STDOUT, MarkdownDiffExporter::export($diff));

            return 0;
        }

        $app = new App($this->createDriver());
        $app->run($after, $diff, AppState::TAB_DIFF);

        return 0;
    }

    /** @param list<string> $args */
    private function cmdCheck(array $args): int
    {
        $files = [];
        $markdown = false;
        $rules = [];
        $usesBaselineRule = false;

        $usage = <<<'TEXT'
Usage:
  zendtop check pr.ztp --no-n1 --max-sql=30 --max-mem=64M
  zendtop check main.ztp pr.ztp --no-new-n1 --max-sql-delta=0
  zendtop check main.ztp pr.ztp --no-new-http-loops --markdown

Single-profile budgets:
  --no-n1, --no-http-loops
  --max-sql=N, --max-http=N, --max-mem=64M, --max-wall=200ms

Baseline comparison (requires two profile files):
  --no-new-n1, --no-new-http-loops
  --max-sql-delta=0|10%, --max-http-delta=0|10%
  --max-mem-delta=5M|10%, --max-wall-delta=50ms|20%

Output:
  --markdown, --md

TEXT;

        $nextValue = static function (array $args, int &$i, string $flag): ?string {
            if (str_contains($args[$i], '=')) {
                return substr($args[$i], strpos($args[$i], '=') + 1);
            }
            if (isset($args[$i + 1])) {
                return $args[++$i];
            }
            fwrite(\STDERR, "Missing value for {$flag}.\n");

            return null;
        };

        $afterSeparator = false;
        for ($i = 0, $n = \count($args); $i < $n; $i++) {
            $a = $args[$i];
            if ($afterSeparator) {
                $files[] = $a;
                continue;
            }
            if ('--' === $a) {
                $afterSeparator = true;
                continue;
            }
            if ('-h' === $a || '--help' === $a) {
                fwrite(\STDOUT, $usage);

                return 0;
            }
            if ('--markdown' === $a || '--md' === $a) {
                $markdown = true;
                continue;
            }
            if ('--no-n1' === $a) {
                $rules['no_n1'] = true;
                continue;
            }
            if ('--no-http-loops' === $a) {
                $rules['no_http_loops'] = true;
                continue;
            }
            if ('--no-new-n1' === $a) {
                $rules['no_new_n1'] = true;
                $usesBaselineRule = true;
                continue;
            }
            if ('--no-new-http-loops' === $a) {
                $rules['no_new_http_loops'] = true;
                $usesBaselineRule = true;
                continue;
            }

            $flag = str_contains($a, '=') ? substr($a, 0, strpos($a, '=')) : $a;
            if ('--max-sql' === $flag || '--max-http' === $flag) {
                $raw = $nextValue($args, $i, $flag);
                if (null === $raw) {
                    return 2;
                }
                $val = ProfileChecker::parseNonNegativeInt($raw);
                if (null === $val) {
                    fwrite(\STDERR, "Invalid integer for {$flag}: {$raw}\n");

                    return 2;
                }
                $rules['--max-sql' === $flag ? 'max_sql' : 'max_http'] = $val;
                continue;
            }
            if ('--max-mem' === $flag) {
                $raw = $nextValue($args, $i, $flag);
                if (null === $raw) {
                    return 2;
                }
                $val = ProfileChecker::parseBytes($raw);
                if (null === $val) {
                    fwrite(\STDERR, "Invalid memory size for {$flag}: {$raw} (example: 64M, 512K)\n");

                    return 2;
                }
                $rules['max_mem_bytes'] = $val;
                continue;
            }
            if ('--max-wall' === $flag) {
                $raw = $nextValue($args, $i, $flag);
                if (null === $raw) {
                    return 2;
                }
                $val = ProfileChecker::parseDurationNs($raw);
                if (null === $val) {
                    fwrite(\STDERR, "Invalid duration for {$flag}: {$raw} (example: 200ms, 1.5s)\n");

                    return 2;
                }
                $rules['max_wall_ns'] = $val;
                continue;
            }
            if ('--max-sql-delta' === $flag || '--max-http-delta' === $flag) {
                $raw = $nextValue($args, $i, $flag);
                if (null === $raw) {
                    return 2;
                }
                $val = ProfileChecker::parseDelta($raw, ProfileChecker::parseNonNegativeInt(...));
                if (null === $val) {
                    fwrite(\STDERR, "Invalid delta for {$flag}: {$raw} (example: 0, 2, 10%)\n");

                    return 2;
                }
                $rules['--max-sql-delta' === $flag ? 'max_sql_delta' : 'max_http_delta'] = $val;
                $usesBaselineRule = true;
                continue;
            }
            if ('--max-mem-delta' === $flag) {
                $raw = $nextValue($args, $i, $flag);
                if (null === $raw) {
                    return 2;
                }
                $val = ProfileChecker::parseDelta($raw, ProfileChecker::parseBytes(...));
                if (null === $val) {
                    fwrite(\STDERR, "Invalid delta for {$flag}: {$raw} (example: 5M, 10%)\n");

                    return 2;
                }
                $rules['max_mem_delta'] = $val;
                $usesBaselineRule = true;
                continue;
            }
            if ('--max-wall-delta' === $flag) {
                $raw = $nextValue($args, $i, $flag);
                if (null === $raw) {
                    return 2;
                }
                $val = ProfileChecker::parseDelta($raw, ProfileChecker::parseDurationNs(...));
                if (null === $val) {
                    fwrite(\STDERR, "Invalid delta for {$flag}: {$raw} (example: 50ms, 20%)\n");

                    return 2;
                }
                $rules['max_wall_delta'] = $val;
                $usesBaselineRule = true;
                continue;
            }
            if (str_starts_with($a, '-')) {
                fwrite(\STDERR, "Unknown option: {$a}\n{$usage}");

                return 2;
            }
            $files[] = $a;
        }

        if (0 === \count($files) && [] === $rules && $this->isInteractiveTty()) {
            $modeMenu = new ChoiceMenu(
                'Check profile',
                'Choose check mode',
                [
                    new ChoiceOption('A', 'Check one profile', 'Catch SQL N+1, HTTP loops, or budget limits', 'single'),
                    new ChoiceOption('B', 'Compare two profiles', 'Catch regressions between before.ztp and after.ztp', 'compare'),
                ],
            );
            $modeChoice = $modeMenu->pick($this->createDriver());
            if (null === $modeChoice) {
                return 0;
            }
            if ('compare' === $modeChoice->value) {
                $first = $this->pickInteractiveZtpFile('Check regression (1/2: pick baseline)');
                if (null === $first) {
                    return 0;
                }
                $second = $this->pickInteractiveZtpFile('Check regression (2/2: pick target)', $first);
                if (null === $second) {
                    return 0;
                }
                $files = [$first, $second];
            } else {
                $targetFile = $this->pickInteractiveZtpFile('Check profile');
                if (null === $targetFile) {
                    return 0;
                }
                $files = [$targetFile];
            }
        }

        if (0 === \count($files) || \count($files) > 2) {
            fwrite(\STDERR, $usage);

            return 2;
        }

        $cliHint = null;
        if ([] === $rules) {
            try {
                $fromConfig = ConfigLoader::loadRulesFromCwd(2 === \count($files));
            } catch (\RuntimeException $e) {
                fwrite(\STDERR, 'zendtop: '.$e->getMessage()."\n");

                return 2;
            }

            if (null !== $fromConfig && [] !== $fromConfig) {
                $rules = $fromConfig;
                $usesBaselineRule = 2 === \count($files);
            } elseif ($this->isInteractiveTty()) {
                try {
                    $picked = $this->pickInteractiveCheckPreset($files);
                } catch (\RuntimeException $e) {
                    fwrite(\STDERR, 'zendtop: '.$e->getMessage()."\n");

                    return 2;
                }
                if (null === $picked) {
                    return 0;
                }
                $rules = $picked['rules'];
                $usesBaselineRule = 2 === \count($files);
                if ($picked['markdown']) {
                    $markdown = true;
                }
                $cliHint = $picked['hint'];
            } else {
                fwrite(\STDERR, "Specify at least one check flag (for example --no-n1 or --max-sql=30) or add zendtop.json.\n{$usage}");

                return 2;
            }
        }
        if ($usesBaselineRule && 2 !== \count($files)) {
            fwrite(\STDERR, "Baseline delta checks require two profile files: zendtop check <before.ztp> <after.ztp> ...\n");

            return 2;
        }
        if (2 === \count($files) && !$usesBaselineRule) {
            fwrite(\STDERR, "Two profile files require a baseline rule (for example --no-new-n1 or --max-sql-delta=0). Run zendtop check separately for each file.\n");

            return 2;
        }

        try {
            $baseline = 2 === \count($files) ? ProfileLoader::loadFile($files[0]) : null;
            $target = ProfileLoader::loadFile(2 === \count($files) ? $files[1] : $files[0]);
            $result = ProfileChecker::evaluate($target, $rules, $baseline);
        } catch (\RuntimeException $e) {
            fwrite(\STDERR, 'zendtop: '.$e->getMessage()."\n");

            return 2;
        }

        $output = $markdown
            ? ProfileChecker::formatMarkdown($target, $result, $baseline)
            : ProfileChecker::formatText($target, $result, $baseline);
        fwrite(\STDOUT, $output);
        if (null !== $cliHint && !$markdown) {
            fwrite(\STDOUT, "\nCLI equivalent: {$cliHint}\n");
        }

        return $result['passed'] ? 0 : 1;
    }

    /** @param list<string> $args */
    private function cmdHtml(array $args): int
    {
        $in = null;
        $out = null;
        for ($i = 0, $n = \count($args); $i < $n; $i++) {
            $a = $args[$i];
            if ('-h' === $a || '--help' === $a) {
                fwrite(\STDOUT, "Usage: zendtop html <profile.ztp> [-o flamegraph.html]\n");

                return 0;
            }
            if ('-o' === $a || '--out' === $a) {
                $out = $args[++$i] ?? '';
            } elseif (str_starts_with($a, '--out=')) {
                $out = substr($a, 6);
            } elseif (null === $in) {
                $in = $a;
            }
        }

        if (null === $in || '' === $out) {
            fwrite(\STDERR, "Usage: zendtop html <profile.ztp> [-o flamegraph.html]\n");

            return 2;
        }

        $out ??= preg_replace('/\.ztp$/', '', $in).'.html';
        return self::writeHtml(ProfileLoader::loadFile($in), $out) ? 0 : 1;
    }

    private static function writeHtml(Profile $profile, string $out): bool
    {
        if (is_file($out) && realpath($out) === realpath($profile->sourcePath)) {
            fwrite(\STDERR, "Choose a different HTML path. {$out} is the profile.\n");

            return false;
        }
        $html = HtmlFlamegraphExporter::export($profile);
        if (\strlen($html) !== @file_put_contents($out, $html)) {
            fwrite(\STDERR, "Could not write HTML to {$out}.\n");

            return false;
        }
        fwrite(\STDOUT, "Wrote HTML to {$out}\n");

        return true;
    }

    /** @param list<string> $args */
    private function cmdScale(array $args): int
    {
        $usage = "Usage:\n"
            ."  zendtop scale 10=n10.ztp 50=n50.ztp 200=n200.ztp [--json] [--no-quadratic] [--max-sql-order=constant]\n"
            ."  zendtop scale --sizes=10,50,200 [--json] [--no-quadratic] [--max-sql-order=constant] -- php script.php {n}\n";

        $sizes = [];
        $filePairs = [];
        $cmdTokens = [];
        $inCmd = false;
        $jsonOut = false;
        $noQuadratic = false;
        $maxSqlOrder = null;
        $allInternals = false;
        $extraInternals = [];

        foreach ($args as $a) {
            if ($inCmd) {
                $cmdTokens[] = $a;
                continue;
            }
            if ('--' === $a) {
                $inCmd = true;
                continue;
            }
            if ('-h' === $a || '--help' === $a) {
                fwrite(\STDOUT, $usage);

                return 0;
            }
            if ('--json' === $a) {
                $jsonOut = true;
                continue;
            }
            if ('--no-quadratic' === $a) {
                $noQuadratic = true;
                continue;
            }
            if (str_starts_with($a, '--max-sql-order=')) {
                $val = strtolower(trim(substr($a, 16)));
                if (!\in_array($val, ['constant', 'o(1)', 'linear', 'o(n)'], true)) {
                    fwrite(\STDERR, "Invalid --max-sql-order value: {$val}. Use constant or linear.\n");

                    return 2;
                }
                $maxSqlOrder = ('o(1)' === $val || 'constant' === $val) ? 'constant' : 'linear';
                continue;
            }
            if (str_starts_with($a, '--sizes=')) {
                foreach (explode(',', substr($a, 8)) as $part) {
                    $part = trim($part);
                    if ('' === $part || !ctype_digit($part) || (int) $part <= 0) {
                        fwrite(\STDERR, "Invalid size in --sizes: {$part}\n");

                        return 2;
                    }
                    $sizes[] = (int) $part;
                }
                continue;
            }
            if ('--all-internals' === $a) {
                $allInternals = true;
                continue;
            }
            if (str_starts_with($a, '--internals=')) {
                $extraInternals[] = substr($a, 12);
                continue;
            }
            if (str_starts_with($a, '-')) {
                fwrite(\STDERR, "Unknown option for scale: {$a}\n{$usage}");

                return 2;
            }
            if (1 === preg_match('/^(\d+)=(.+)$/', $a, $m)) {
                $n = (int) $m[1];
                if ($n <= 0) {
                    fwrite(\STDERR, "Input size must be positive: {$a}\n");

                    return 2;
                }
                $filePairs[] = ['n' => $n, 'path' => $m[2]];
                continue;
            }
            $cmdTokens[] = $a;
            $inCmd = true;
        }

        if ([] !== $filePairs && [] !== $cmdTokens) {
            fwrite(\STDERR, "Pass either N=file.ztp pairs or a command after --, not both.\n{$usage}");

            return 2;
        }

        $runs = [];
        $tmpDir = null;

        try {
            if ([] !== $filePairs) {
                if (\count($filePairs) < 2) {
                    fwrite(\STDERR, "Scaling analysis requires at least 2 N=file.ztp inputs.\n{$usage}");

                    return 2;
                }
                foreach ($filePairs as $pair) {
                    if (!is_file($pair['path'])) {
                        fwrite(\STDERR, "Profile file not found: {$pair['path']}\n");

                        return 2;
                    }
                    $runs[] = [
                        'n' => $pair['n'],
                        'profile' => ProfileLoader::loadFile($pair['path']),
                    ];
                }
            } elseif ([] !== $cmdTokens) {
                if ([] === $sizes) {
                    $sizes = [10, 50, 200];
                }
                $sizes = array_values(array_unique($sizes));
                sort($sizes);
                if (\count($sizes) < 2) {
                    fwrite(\STDERR, "Provide at least 2 distinct sizes via --sizes=10,50,200.\n{$usage}");

                    return 2;
                }

                $needsExtension = !$this->isPreloadedGlobally() || self::hasNoIniFlag($cmdTokens);
                $extPath = $needsExtension ? $this->ensureExtensionPath() : null;
                if ($needsExtension && null === $extPath) {
                    fwrite(\STDERR, "zendtop.so not found. Run `zendtop build` first.\n");

                    return 1;
                }

                $tmpDir = sys_get_temp_dir().'/zendtop-scale-'.getmypid().'-'.bin2hex(random_bytes(4));
                if (!@mkdir($tmpDir, 0700, true)) {
                    fwrite(\STDERR, "Cannot create temporary directory for scale runs.\n");

                    return 1;
                }

                foreach ($sizes as $n) {
                    $outFile = $tmpDir."/n-{$n}.ztp";
                    $tokens = array_map(
                        static fn (string $tok): string => str_replace('{n}', (string) $n, $tok),
                        $cmdTokens,
                    );
                    $profCmd = $this->injectPhpFlags($tokens, $extPath);
                    $env = getenv();
                    $env['ZENDTOP_OUT'] = $outFile;
                    $env['ZENDTOP_N'] = (string) $n;
                    unset($env['ZENDTOP_OUT_DIR'], $env['ZENDTOP_TRIGGER']);
                    if ($allInternals) {
                        $env['ZENDTOP_ALL_INTERNALS'] = '1';
                    } elseif ([] !== $extraInternals) {
                        $env['ZENDTOP_INTERNALS'] = implode(',', $extraInternals);
                    }

                    $proc = proc_open(
                        $profCmd,
                        [0 => \STDIN, 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                        $pipes,
                        getcwd() ?: null,
                        $env,
                    );
                    if (!\is_resource($proc)) {
                        fwrite(\STDERR, "Failed to launch command for N={$n}.\n");

                        return 1;
                    }
                    stream_get_contents($pipes[1]);
                    $stderr = (string) stream_get_contents($pipes[2]);
                    fclose($pipes[1]);
                    fclose($pipes[2]);
                    $rc = proc_close($proc);
                    if (0 !== $rc) {
                        fwrite(\STDERR, "Command failed for N={$n} (exit {$rc}).\n");
                        if ('' !== trim($stderr)) {
                            fwrite(\STDERR, trim($stderr)."\n");
                        }

                        return 1;
                    }
                    if (!is_file($outFile)) {
                        fwrite(\STDERR, "No profile written for N={$n}.\n");

                        return 1;
                    }
                    $runs[] = ['n' => $n, 'profile' => ProfileLoader::loadFile($outFile)];
                }
            } else {
                fwrite(\STDERR, $usage);

                return 2;
            }

            $report = ScalingAnalyzer::analyze($runs);
        } catch (\Throwable $e) {
            fwrite(\STDERR, 'zendtop scale error: '.$e->getMessage()."\n");

            return 2;
        } finally {
            if (null !== $tmpDir && is_dir($tmpDir)) {
                foreach (glob($tmpDir.'/*') ?: [] as $f) {
                    @unlink($f);
                }
                @rmdir($tmpDir);
            }
        }

        $failures = [];
        if ($noQuadratic) {
            foreach (['sql' => 'SQL queries', 'http' => 'HTTP calls', 'redis' => 'Redis calls', 'calls' => 'PHP calls', 'peakMem' => 'Peak RAM'] as $k => $lbl) {
                $ord = $report['totals'][$k]['order'];
                if (ScalingAnalyzer::ORDER_QUADRATIC === $ord) {
                    $failures[] = "{$lbl} scales {$ord}";
                } elseif (ScalingAnalyzer::ORDER_INCOMPLETE === $ord) {
                    $failures[] = "{$lbl} capture is incomplete";
                }
            }
            foreach ($report['functionHotspots'] as $fn) {
                if (ScalingAnalyzer::ORDER_QUADRATIC === $fn['series']['order']) {
                    $failures[] = "{$fn['name']} ({$fn['metric']}) scales O(N^2)";
                }
            }
            foreach ($report['sqlHotspots'] as $sq) {
                if (ScalingAnalyzer::ORDER_QUADRATIC === $sq['series']['order']) {
                    $failures[] = "SQL at {$sq['loc']} scales O(N^2)";
                }
            }
        }
        if (null !== $maxSqlOrder) {
            $sqlOrd = $report['totals']['sql']['order'];
            if (ScalingAnalyzer::ORDER_INCOMPLETE === $sqlOrd) {
                $failures[] = 'SQL capture is incomplete';
            } elseif ('constant' === $maxSqlOrder && ScalingAnalyzer::ORDER_CONSTANT !== $sqlOrd && ScalingAnalyzer::ORDER_SUBLINEAR !== $sqlOrd) {
                $failures[] = "SQL queries scale {$sqlOrd} (limit: O(1))";
            } elseif ('linear' === $maxSqlOrder && ScalingAnalyzer::ORDER_QUADRATIC === $sqlOrd) {
                $failures[] = 'SQL queries scale O(N^2) (limit: O(N))';
            }
        }

        $report['passed'] = [] === $failures;
        $report['failures'] = $failures;

        if ($jsonOut) {
            fwrite(\STDOUT, json_encode($report, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR)."\n");
        } else {
            $this->printScaleReport($report);
        }

        return [] === $failures ? 0 : 1;
    }

    /** @param array<string, mixed> $report */
    private function printScaleReport(array $report): void
    {
        $sizes = $report['sizes'];
        $sizeHeader = implode(', ', $sizes);
        fwrite(\STDOUT, sprintf("zendtop scale - %s (N = %s)\n", $report['script'], $sizeHeader));

        foreach ($report['warnings'] as $w) {
            fwrite(\STDOUT, "  [WARN] {$w}\n");
        }

        $fmtVal = static fn (int $v, string $unit): string => match ($unit) {
            'bytes' => Format::bytes($v),
            'ns' => Format::ns($v),
            default => Format::count($v),
        };
        $fmtNote = static function (array $s): string {
            $parts = [];
            if (null !== $s['perItem'] && $s['perItem'] > 0) {
                $parts[] = 'bytes' === $s['unit']
                    ? '+'.Format::bytes($s['perItem']).'/item'
                    : sprintf('+%.2f/item', $s['perItem']);
            }
            if (null !== $s['projectedAt'] && null !== $s['projectedValue']) {
                $pv = 'bytes' === $s['unit']
                    ? Format::bytes($s['projectedValue'])
                    : Format::count($s['projectedValue']);
                $parts[] = sprintf('~%s at N=%s', $pv, Format::count($s['projectedAt']));
            }

            return implode('  ', $parts);
        };

        $hdr = sprintf('  %-12s', 'Metric');
        foreach ($sizes as $n) {
            $hdr .= sprintf(' %11s', 'N='.Format::count($n));
        }
        $hdr .= sprintf("  %-10s %s\n", 'Order', 'Rate / Projection');
        fwrite(\STDOUT, $hdr);

        $rows = [
            ['SQL queries', $report['totals']['sql']],
            ['HTTP calls', $report['totals']['http']],
            ['Redis calls', $report['totals']['redis']],
            ['Peak RAM', $report['totals']['peakMem']],
            ['PHP calls', $report['totals']['calls']],
            ['Wall time', $report['totals']['wallNs']],
        ];
        foreach ($rows as [$label, $series]) {
            if (('HTTP calls' === $label || 'Redis calls' === $label) && 0 === max($series['values'])) {
                continue;
            }
            $line = sprintf('  %-12s', $label);
            foreach ($series['values'] as $v) {
                $line .= sprintf(' %11s', $fmtVal($v, $series['unit']));
            }
            $ord = 'timing' === $series['order'] ? '(timing)' : $series['order'];
            $line .= sprintf("  %-10s %s\n", $ord, $fmtNote($series));
            fwrite(\STDOUT, $line);
        }

        if ([] !== $report['sqlHotspots']) {
            fwrite(\STDOUT, "\nGrowing SQL call sites:\n");
            foreach ($report['sqlHotspots'] as $sq) {
                $s = $sq['series'];
                $seq = implode(' -> ', array_map(static fn (int $v): string => Format::count($v), $s['values']));
                $drv = '' !== $sq['driver'] ? "[{$sq['driver']}] " : '';
                fwrite(\STDOUT, sprintf(
                    "  [%-7s] %s  %s  (%s)\n            %s%s\n",
                    $s['order'],
                    $seq,
                    $sq['caller'],
                    $sq['loc'],
                    $drv,
                    Format::truncate($sq['sql'], 92),
                ));
            }
        }

        if ([] !== $report['redisHotspots']) {
            fwrite(\STDOUT, "\nGrowing Redis call sites:\n");
            foreach ($report['redisHotspots'] as $rq) {
                $s = $rq['series'];
                $seq = implode(' -> ', array_map(static fn (int $v): string => Format::count($v), $s['values']));
                fwrite(\STDOUT, sprintf(
                    "  [%-7s] %s  %s  (%s)  %s\n",
                    $s['order'],
                    $seq,
                    $rq['caller'],
                    $rq['loc'],
                    $rq['label'],
                ));
            }
        }

        if ([] !== $report['httpHotspots']) {
            fwrite(\STDOUT, "\nGrowing HTTP call sites:\n");
            foreach ($report['httpHotspots'] as $hq) {
                $s = $hq['series'];
                $seq = implode(' -> ', array_map(static fn (int $v): string => Format::count($v), $s['values']));
                fwrite(\STDOUT, sprintf(
                    "  [%-7s] %s  %s  (%s)  %s\n",
                    $s['order'],
                    $seq,
                    $hq['caller'],
                    $hq['loc'],
                    $hq['url'],
                ));
            }
        }

        if ([] !== $report['functionHotspots']) {
            fwrite(\STDOUT, "\nGrowing PHP functions:\n");
            foreach ($report['functionHotspots'] as $fn) {
                $s = $fn['series'];
                $seq = implode(' -> ', array_map(static fn (int $v): string => $fmtVal($v, $s['unit']), $s['values']));
                fwrite(\STDOUT, sprintf(
                    "  [%-7s] %-5s %s  %s (%s)\n",
                    $s['order'],
                    $fn['metric'],
                    $seq,
                    $fn['name'],
                    $fn['loc'],
                ));
            }
        }

        if ([] !== $report['failures']) {
            fwrite(\STDOUT, "\nScale gate failed:\n");
            foreach ($report['failures'] as $fail) {
                fwrite(\STDOUT, "  [FAIL] {$fail}\n");
            }
        }
    }

    /** @param list<string> $args */
    private function cmdBench(array $args): int
    {
        $runs = 5;
        $cmdTokens = [];
        $inCmd = false;

        foreach ($args as $a) {
            if ($inCmd) {
                $cmdTokens[] = $a;
                continue;
            }
            if ('--' === $a) {
                $inCmd = true;
                continue;
            }
            if ('-h' === $a || '--help' === $a) {
                fwrite(\STDOUT, "Usage: zendtop bench [--runs=5] -- php <script.php>\n");

                return 0;
            }
            if (str_starts_with($a, '--runs=')) {
                $runs = max(1, (int) substr($a, 7));
                continue;
            }
            $cmdTokens[] = $a;
            $inCmd = true;
        }

        if ([] === $cmdTokens) {
            fwrite(\STDERR, "Usage: zendtop bench [--runs=5] -- php <script.php>\n");

            return 2;
        }

        $needsExtension = !$this->isPreloadedGlobally() || self::hasNoIniFlag($cmdTokens);
        $extPath = $needsExtension ? $this->ensureExtensionPath() : null;
        if ($needsExtension && null === $extPath) {
            fwrite(\STDERR, "zendtop.so not found. Run `zendtop build` first.\n");

            return 1;
        }

        $profCmd = $this->injectPhpFlags($cmdTokens, $extPath);
        $rawTimes = [];
        $idleTimes = [];
        $activeTimes = [];
        $tmp = sys_get_temp_dir().'/zendtop-bench-'.getmypid().'.ztp';

        // Warmup 1 run
        [$warmNs, $warmCode] = $this->timeCommand($cmdTokens, getenv());
        if (0 !== $warmCode) {
            fwrite(\STDERR, "Benchmarked command exited with status {$warmCode}.\n");

            return 1;
        }

        for ($i = 0; $i < $runs; $i++) {
            [$rawNs, $rawCode] = $this->timeCommand($cmdTokens, getenv());
            if (0 !== $rawCode) {
                @unlink($tmp);
                fwrite(\STDERR, "Benchmarked command failed during raw run (exit {$rawCode}).\n");

                return 1;
            }
            $rawTimes[] = $rawNs;

            $envIdle = getenv();
            unset($envIdle['ZENDTOP_OUT'], $envIdle['ZENDTOP_OUT_DIR'], $envIdle['ZENDTOP_WORKER']);
            [$idleNs, $idleCode] = $this->timeCommand($profCmd, $envIdle);
            if (0 !== $idleCode) {
                @unlink($tmp);
                fwrite(\STDERR, "Benchmarked command failed during idle run (exit {$idleCode}).\n");

                return 1;
            }
            $idleTimes[] = $idleNs;

            $envActive = getenv();
            unset($envActive['ZENDTOP_TRIGGER'], $envActive['ZENDTOP_OUT_DIR'], $envActive['ZENDTOP_WORKER']);
            $envActive['ZENDTOP_OUT'] = $tmp;
            [$actNs, $actCode] = $this->timeCommand($profCmd, $envActive);
            if (0 !== $actCode) {
                @unlink($tmp);
                fwrite(\STDERR, "Benchmarked command failed during active run (exit {$actCode}).\n");

                return 1;
            }
            $activeTimes[] = $actNs;
        }
        @unlink($tmp);

        sort($rawTimes);
        sort($idleTimes);
        sort($activeTimes);
        $mid = intdiv($runs, 2);

        $rawMed = $rawTimes[$mid];
        $idleMed = $idleTimes[$mid];
        $actMed = $activeTimes[$mid];
        $idleOh = (($idleMed - $rawMed) / max(1, $rawMed)) * 100.0;
        $actOh = (($actMed - $rawMed) / max(1, $rawMed)) * 100.0;

        fwrite(\STDOUT, sprintf("zendtop overhead benchmark (%d runs, median wall time)\n", $runs));
        fwrite(\STDOUT, sprintf("  Raw PHP (no extension)   : %s\n", Format::ns($rawMed)));
        fwrite(\STDOUT, sprintf("  zendtop loaded (idle)    : %s (%+.2f%%)\n", Format::ns($idleMed), $idleOh));
        fwrite(\STDOUT, sprintf("  zendtop profiling active : %s (%+.2f%%)\n", Format::ns($actMed), $actOh));

        return 0;
    }

    private function cmdBuild(): int
    {
        $script = $this->rootDir.'/scripts/build-ext.sh';
        if (!is_file($script)) {
            fwrite(\STDERR, "Build script not found at {$script}\n");

            return 1;
        }

        passthru(escapeshellarg($script), $code);

        return $code;
    }

    private function cmdDoctor(): int
    {
        $preloaded = $this->isPreloadedGlobally();
        $override = trim((string) getenv('ZENDTOP_EXTENSION'));
        $extPath = $preloaded ? 'loaded via php.ini' : $this->resolveExtensionPath();
        $extValid = $preloaded || (null !== $extPath && $this->canLoadExtension($extPath));
        $hasTerm = NativeTerminalDriver::isAvailable();
        $hasNativeTty = ZendTopTerminalDriver::isAvailable();
        $tuiLabel = match (true) {
            $hasTerm => method_exists(\Io\Terminal\Terminal::class, 'fromStdio') ? 'Io\\Terminal' : 'ext-terminal (native C)',
            $hasNativeTty => ('Windows' === \PHP_OS_FAMILY ? 'zendtop-win32 (native Win32)' : 'zendtop-tty (native C)'),
            $extValid => ('Windows' === \PHP_OS_FAMILY ? 'zendtop-win32 (on TUI launch)' : 'zendtop-tty (on TUI launch)'),
            default => ('Windows' === \PHP_OS_FAMILY ? 'windows-con' : 'posix-tty'),
        };
        $iniFile = php_ini_loaded_file();
        $extStatus = match (true) {
            $preloaded => 'loaded via php.ini',
            null === $extPath && '' !== $override => $override.' (invalid ZENDTOP_EXTENSION)',
            null === $extPath => 'not installed (auto-downloads on first run, or run `zendtop build`)',
            $extValid => $extPath,
            default => $extPath.' (failed to load in PHP '.PHP_VERSION.')',
        };

        fwrite(\STDOUT, "zendtop v".self::VERSION." doctor\n");
        fwrite(\STDOUT, "  PHP version    : ".PHP_VERSION." (".PHP_SAPI.")\n");
        fwrite(\STDOUT, "  Loaded php.ini : ".(\is_string($iniFile) && '' !== $iniFile ? $iniFile : '(none)')."\n");
        fwrite(\STDOUT, "  zendtop ext    : ".$extStatus."\n");
        fwrite(\STDOUT, "  TUI backend    : ".$tuiLabel."\n");

        return $extValid ? 0 : 1;
    }

    private function canLoadExtension(string $path): bool
    {
        $nullDev = 'Windows' === \PHP_OS_FAMILY ? 'NUL' : '/dev/null';
        $proc = @proc_open(
            [PHP_BINARY, '-n', '-d', self::iniSetting('extension', $path), '-r', 'echo extension_loaded("zendtop") ? "OK" : "NO";'],
            [0 => ['file', $nullDev, 'r'], 1 => ['pipe', 'w'], 2 => ['file', $nullDev, 'w']],
            $pipes,
            getcwd() ?: null,
            getenv(),
        );
        if (!\is_resource($proc)) {
            return false;
        }
        $out = trim((string) stream_get_contents($pipes[1]));
        fclose($pipes[1]);
        $code = proc_close($proc);

        return 0 === $code && 'OK' === $out;
    }

    private function cmdVersion(): int
    {
        fwrite(\STDOUT, 'zendtop '.self::VERSION."\n");

        return 0;
    }

    private function cmdHelp(bool $full): int
    {
        $ver = self::VERSION;
        fwrite(\STDOUT, <<<TEXT
zendtop v{$ver} - PHP profiler

  zendtop serve                     Profile a local web app
  zendtop run report.php            Profile a script
  zendtop view saved.ztp            Open a profile
  zendtop diff a.ztp b.ztp          Compare two runs
  zendtop html saved.ztp            Export an HTML report

TEXT);

        if (!$full) {
            fwrite(\STDOUT, "\nRun zendtop --help for all options.\n");

            return 0;
        }

        fwrite(\STDOUT, <<<'TEXT'
  zendtop watch <dir>               Watch a profile directory
  zendtop scale --sizes=10,50,200   Check O(1)/O(N)/O(N^2) growth across sizes
  zendtop check pr.ztp --no-n1      Fail CI on budgets or regressions
  zendtop bench -- php report.php   Measure overhead
  zendtop build                     Compile the extension
  zendtop doctor                    Check the installation

  serve      --host=127.0.0.1  --port=8000  --docroot=public  [router.php]
  serve/run  --internals=ob_*  --all-internals
  run        -o saved.ztp  --html=report.html  -- php <command>
  run/view   --summary  --tab=overview|flame|sql
  diff       --markdown
  scale      N1=a.ztp N2=b.ztp ... | --sizes=10,50,200 -- php script.php {n}
  check      [base.ztp] pr.ztp  --no-n1  --max-sql=30  --max-mem=64M  --markdown
  html       -o report.html
  bench      --runs=5

  Run bare `zendtop` in a terminal for the interactive A/B menu.
  Add `zendtop.json` in your project root to run `zendtop check` with no flags.

TEXT);

        return 0;
    }

    public function printSummary(Profile $p, ?string $savedPath = null): void
    {
        fwrite(\STDOUT, sprintf(
            "zendtop summary - %s (PHP %s)\n",
            $p->displayScript(),
            $p->phpVersion,
        ));
        $parts = [
            'Wall: '.Format::ns($p->wallNs),
        ];
        if ($p->cpuNs > 0) {
            $parts[] = 'CPU: '.Format::ns($p->cpuNs);
        }
        $parts[] = 'Peak RAM: '.Format::bytes($p->peakMemBytes).('sampled' === $p->peakMemMode ? ' (sampled)' : '');
        $parts[] = 'Calls: '.Format::count($p->totalCalls);
        if ($p->totalSql > 0) {
            $parts[] = sprintf('SQL: %d (%s)', $p->totalSql, Format::ns($p->totalSqlNs));
        }
        if ($p->nPlusOneCount() > 0) {
            $parts[] = 'N+1: '.$p->nPlusOneCount();
        }
        if ($p->totalHttp > 0) {
            $parts[] = sprintf('HTTP: %d (%s)', $p->totalHttp, Format::ns($p->httpWallNs()));
        }
        if ($p->totalRedis > 0) {
            $parts[] = sprintf('Redis: %d (%s)', $p->totalRedis, Format::ns($p->totalRedisNs));
        }
        $txHttp = $p->transactionHttpEvents();
        if ([] !== $txHttp) {
            $parts[] = sprintf('TX HTTP: %d (%s)', \count($txHttp), Format::ns($p->transactionHttpWallNs()));
        }
        if ($p->sessionNs >= 10_000_000) {
            $parts[] = 'Session: '.Format::ns($p->sessionNs);
        }
        if ($p->gcRuns > 0) {
            $parts[] = sprintf('GC: %d (%s, %s collected)', $p->gcRuns, Format::ns($p->gcNs), Format::count($p->gcCollected));
        }
        if ($p->compileCount > 0) {
            $parts[] = sprintf('Compile: %d (%s)', $p->compileCount, Format::ns($p->compileNs));
        }
        if ('' !== $p->app) {
            $parts[] = 'App: '.$p->app;
        }
        if ($p->processes > 1) {
            $parts[] = 'Procs: '.$p->processes;
        }
        fwrite(\STDOUT, '  '.implode(' | ', $parts)."\n");
        if ($p->sqlDropped || $p->httpDropped || $p->redisDropped || $p->nodesDropped) {
            $suffix = $p->nodesDropped ? " and {$p->nodesDropped} call nodes" : '';
            if ($p->redisDropped > 0) {
                fwrite(\STDOUT, "  Partial capture. Dropped {$p->sqlDropped} SQL, {$p->httpDropped} HTTP, and {$p->redisDropped} Redis events{$suffix}.\n");
            } else {
                fwrite(\STDOUT, "  Partial capture. Dropped {$p->sqlDropped} SQL and {$p->httpDropped} HTTP events{$suffix}.\n");
            }
        }

        $internalsNote = match ($p->internalsMode) {
            'all' => 'all',
            'custom' => 'default + '.implode(', ', $p->extraInternals).' (untracked roll into caller)',
            default => 'default (untracked roll into caller self time)',
        };
        fwrite(\STDOUT, "  Internals: {$internalsNote}\n");

        $shownSql = 0;
        foreach ($p->sqlGroups() as $g) {
            $dtorNote = $p->sqlGroupDtorSummary($g);
            if (SqlGroup::SEVERITY_OK === $g->severity && null === $dtorNote) {
                continue;
            }
            if ($shownSql >= 5) {
                break;
            }
            $shownSql++;
            $tag = match ($g->severity) {
                SqlGroup::SEVERITY_N_PLUS_ONE => $g->identicalRaw ? '[DUP!]' : '[N+1 ]',
                SqlGroup::SEVERITY_SLOW => '[SLOW]',
                SqlGroup::SEVERITY_DUP => '[DUP ]',
                default => '[SQL ]',
            };
            $sqlLabel = ($g->async ? 'async ' : '').$g->normalizedSql;
            if ('' !== $g->driver) {
                $sqlLabel = '['.$g->driver.'] '.$sqlLabel;
            }
            fwrite(\STDOUT, sprintf(
                "  %s %4dx %8s  %-24s  %s\n",
                $tag,
                $g->count,
                Format::ns($g->totalNs),
                Format::truncate($g->tableLocation(), 24),
                Format::truncate($sqlLabel, 72),
            ));
            if (null !== $dtorNote) {
                fwrite(\STDOUT, "         └─ {$dtorNote}\n");
            }
        }

        $shownHttp = 0;
        foreach ($p->httpGroups() as $hg) {
            if (HttpGroup::SEVERITY_OK === $hg->severity) {
                continue;
            }
            if ($shownHttp >= 3) {
                break;
            }
            $shownHttp++;
            $tag = HttpGroup::SEVERITY_N_PLUS_ONE === $hg->severity ? '[LOOP]' : '[SLOW]';
            fwrite(\STDOUT, sprintf(
                "  %s %4dx %8s  %-24s  %s\n",
                $tag,
                $hg->count,
                Format::ns($hg->wallNs()),
                Format::truncate($hg->tableLocation(), 24),
                Format::truncate($hg->normalizedUrl, 72),
            ));
        }
        foreach (\array_slice($p->httpChains(), 0, 2) as $chain) {
            if ($chain->saveableNs() < 2_000_000) {
                continue;
            }
            fwrite(\STDOUT, sprintf(
                "  [SEQ ] %4dx %8s  %-24s  longest %s\n",
                $chain->count,
                Format::ns($chain->totalNs),
                Format::truncate($chain->tableLocation(), 24),
                Format::ns($chain->longestNs),
            ));
        }

        $shownRedis = 0;
        foreach ($p->redisGroups() as $rg) {
            $dtorNote = $p->redisGroupDtorSummary($rg);
            if (RedisGroup::SEVERITY_OK === $rg->severity && 'direct' === $rg->mode && null === $dtorNote) {
                continue;
            }
            if ($shownRedis >= 4) {
                break;
            }
            $shownRedis++;
            $tag = match (true) {
                RedisGroup::SEVERITY_LOOP === $rg->severity => '[LOOP]',
                RedisGroup::SEVERITY_FAIL === $rg->severity => '[FAIL]',
                RedisGroup::SEVERITY_SLOW === $rg->severity => '[SLOW]',
                'pipeline' === $rg->mode => '[PIPE]',
                'multi' === $rg->mode => '[MLTI]',
                default => '[RDS ]',
            };
            fwrite(\STDOUT, sprintf(
                "  %s %4dx %8s  %-24s  %s\n",
                $tag,
                $rg->count,
                Format::ns($rg->totalNs),
                Format::truncate($rg->tableLocation(), 24),
                Format::truncate($rg->summaryLabel(), 72),
            ));
            if (null !== $dtorNote) {
                fwrite(\STDOUT, "         └─ {$dtorNote}\n");
            }
        }

        foreach ($p->diagnostics() as $diag) {
            if (Diagnostic::KIND_RETENTION === $diag->kind) {
                fwrite(\STDOUT, sprintf(
                    "  [RET ] %8s  %-24s  %s\n",
                    Format::signedBytes($p->workerRetainedBytes ?? 0),
                    Format::truncate($diag->title, 24),
                    $diag->summary,
                ));
                break;
            }
        }
        foreach ($p->diagnostics() as $diag) {
            if (Diagnostic::KIND_TX_HTTP === $diag->kind) {
                fwrite(\STDOUT, sprintf(
                    "  [TX  ] %8s  %-24s  %s\n",
                    $diag->impact,
                    Format::truncate($diag->shortLocation(), 24),
                    $diag->summary,
                ));
                break;
            }
        }
        foreach ($p->diagnostics() as $diag) {
            if (Diagnostic::KIND_SESSION === $diag->kind) {
                fwrite(\STDOUT, sprintf(
                    "  [SESS] %8s  %-24s  %s\n",
                    $p->sessionMaxNs > 0 ? 'max '.Format::ns($p->sessionMaxNs) : 'total '.Format::ns($p->sessionNs),
                    Format::truncate($diag->shortLocation(), 24),
                    $diag->advice,
                ));
                break;
            }
        }

        $sortedFuncs = $p->sortedFuncs('self_ns');
        $hotFuncs = [];
        foreach ($sortedFuncs as $f) {
            if ($f->selfNs <= 0) {
                continue;
            }
            if ($f->isEngineSynthetic()
                || ($f->internal && (
                    str_starts_with($f->name, 'PDO')
                    || str_starts_with($f->name, 'mysqli')
                    || str_starts_with($f->name, 'SQLite3')
                    || str_starts_with($f->name, 'pg_')
                    || str_starts_with($f->name, 'curl_')
                    || str_starts_with($f->name, 'Redis::')
                    || str_starts_with($f->name, 'RedisCluster::')
                ))
            ) {
                continue;
            }
            $hotFuncs[] = $f;
            if (\count($hotFuncs) >= 3) {
                break;
            }
        }
        if ([] === $hotFuncs) {
            foreach (\array_slice($sortedFuncs, 0, 3) as $f) {
                if ($f->selfNs > 0) {
                    $hotFuncs[] = $f;
                }
            }
        }
        $totalTime = $p->totalMetric('time');
        foreach ($hotFuncs as $f) {
            fwrite(\STDOUT, sprintf(
                "  [HOT ] %5s %8s  %-24s  %s (%sx, %s incl, %s)\n",
                Format::pct($f->selfNs, $totalTime),
                Format::ns($f->selfNs),
                Format::truncate($f->shortLocation(), 24),
                Format::shortName($f->name, 40),
                Format::count($f->calls),
                Format::ns($f->inclNs),
                Format::bytes($f->inclAlloc),
            ));
        }

        if (null !== $savedPath && '' !== $savedPath) {
            fwrite(\STDOUT, "  Profile: {$savedPath}\n");
        }
    }

    private function createDriver(): TerminalDriver
    {
        if (NativeTerminalDriver::isAvailable()) {
            return new NativeTerminalDriver();
        }
        if (ZendTopTerminalDriver::isAvailable()) {
            return new ZendTopTerminalDriver();
        }
        if ('Windows' === \PHP_OS_FAMILY) {
            return new WindowsTerminalDriver();
        }

        return new PosixTerminalDriver();
    }

    private function isPreloadedGlobally(): bool
    {
        return \extension_loaded('zendtop') && '1' !== getenv('ZENDTOP_TUI_REEXEC');
    }

    private function isInteractiveTty(): bool
    {
        if ('1' === trim((string) getenv('ZENDTOP_NON_INTERACTIVE'))) {
            return false;
        }

        return stream_isatty(\STDIN) && stream_isatty(\STDOUT);
    }

    /** @param list<string> $args */
    private function shouldReexecForNativeTty(string $cmd, array $args): bool
    {
        if ('1' === trim((string) getenv('ZENDTOP_TUI_REEXEC')) || '1' === trim((string) getenv('ZENDTOP_NO_REEXEC'))) {
            return false;
        }
        if (NativeTerminalDriver::isAvailable() || ZendTopTerminalDriver::isAvailable()) {
            return false;
        }
        if (!$this->isInteractiveTty()) {
            return false;
        }
        if ('' === $cmd) {
            return true;
        }
        if ('check' === $cmd) {
            foreach ($args as $a) {
                if (str_starts_with($a, '-')) {
                    return false;
                }
            }
            $filesCount = \count($args);
            if ($filesCount >= 1 && $filesCount <= 2) {
                try {
                    if (null !== ConfigLoader::loadRulesFromCwd(2 === $filesCount)) {
                        return false;
                    }
                } catch (\RuntimeException) {
                    return false;
                }
            }

            return true;
        }
        if ('run' === $cmd) {
            $hasSummary = false;
            foreach ($args as $a) {
                if ('--' === $a) {
                    break;
                }
                if ('-h' === $a || '--help' === $a) {
                    return false;
                }
                if ('--summary' === $a) {
                    $hasSummary = true;
                }
            }
            if ($hasSummary && self::runArgsHaveCommand($args)) {
                return false;
            }

            return true;
        }
        if (\in_array($cmd, ['serve', 'watch', 'view', 'diff'], true)) {
            foreach ($args as $a) {
                if (\in_array($a, ['-h', '--help', '--summary', '--markdown', '--md'], true)) {
                    return false;
                }
            }

            return true;
        }
        if (!\in_array($cmd, ['html', 'bench', 'build', 'doctor', '-v', '--version', 'version', 'help', '-h', '--help'], true)) {
            return null !== self::suggestCommand($cmd);
        }

        return false;
    }

    /** @param list<string> $args */
    private static function runArgsHaveCommand(array $args): bool
    {
        for ($i = 0, $n = \count($args); $i < $n; $i++) {
            $a = $args[$i];
            if ('--' === $a) {
                return $i + 1 < $n;
            }
            if (\in_array($a, ['-o', '--out', '--html', '--internals'], true)) {
                $i++;
                continue;
            }
            if (str_starts_with($a, '-')) {
                continue;
            }

            return true;
        }

        return false;
    }

    private function cmdInteractiveHome(): int
    {
        $cwd = getcwd() ?: '.';
        $docrootHint = is_dir($cwd.'/public') ? 'public/' : basename($cwd);
        $configuredApps = [];
        try {
            $configuredApps = ConfigLoader::loadAppsFromCwd($cwd);
        } catch (\RuntimeException) {
            $configuredApps = [];
        }
        $watchDetail = [] !== $configuredApps
            ? 'Watch configured apps: '.implode(', ', array_keys($configuredApps))
            : 'Stream live profiles from PHP-FPM, workers, or multiple apps';
        $menu = new ChoiceMenu(
            'v'.self::VERSION,
            'What do you want to do?',
            [
                new ChoiceOption('A', 'Profile a local web app', "Start live server ({$docrootHint}) and watch requests", 'serve'),
                new ChoiceOption('B', 'Profile a PHP script', 'Pick a .php file or run any PHP command', 'run'),
                new ChoiceOption('C', 'Compare two profiles', 'See what got faster, slower, or disappeared', 'diff'),
                new ChoiceOption('D', 'Check a profile', 'Catch SQL N+1, HTTP loops, or CI budget regressions', 'check'),
                new ChoiceOption('E', 'Watch profile folders', $watchDetail, 'watch'),
                new ChoiceOption('H', 'Show all commands', 'Print the full CLI reference', 'help'),
            ],
            '↑/↓ move · Enter select · Esc cancel',
        );

        $choice = $menu->pick($this->createDriver());
        if (null === $choice) {
            return 0;
        }

        return match ($choice->value) {
            'serve' => $this->cmdInteractiveServe(),
            'run' => $this->cmdRun([]),
            'diff' => $this->cmdDiff([]),
            'check' => $this->cmdCheck([]),
            'watch' => $this->cmdInteractiveWatch(),
            'help' => $this->cmdHelp(true),
            default => 0,
        };
    }

    private function cmdInteractiveServe(): int
    {
        $cwd = getcwd() ?: '.';
        $defaultDoc = is_dir($cwd.'/public') ? 'public' : '.';
        $menu = new ChoiceMenu(
            'Profile web app',
            'Choose how to start the local server',
            [
                new ChoiceOption('A', 'Start on 127.0.0.1:8000', "Serve {$defaultDoc} with live profiler UI", 'default'),
                new ChoiceOption('B', 'Custom port or folder', 'Pick a different port or document root', 'custom'),
            ],
        );
        $choice = $menu->pick($this->createDriver());
        if (null === $choice) {
            return 0;
        }
        if ('default' === $choice->value) {
            return $this->cmdServe([]);
        }

        $port = ChoiceMenu::text($this->createDriver(), 'Port', '8000', '8000');
        if (null === $port) {
            return 0;
        }
        $doc = ChoiceMenu::text($this->createDriver(), 'Document root', $defaultDoc, $defaultDoc, ['public', 'web', '.']);
        if (null === $doc) {
            return 0;
        }

        return $this->cmdServe(['--port='.$port, '--docroot='.$doc]);
    }

    private function cmdInteractiveWatch(): int
    {
        $defaultDir = sys_get_temp_dir().\DIRECTORY_SEPARATOR.'zendtop-watch';
        try {
            $configuredApps = ConfigLoader::loadAppsFromCwd();
        } catch (\RuntimeException $e) {
            fwrite(\STDERR, 'Warning: '.$e->getMessage()."\n");
            $configuredApps = [];
        }

        if ([] !== $configuredApps) {
            $appNames = array_keys($configuredApps);
            $menu = new ChoiceMenu(
                'Watch profiles',
                'Choose which projects to watch',
                [
                    new ChoiceOption('A', 'Watch all configured apps', implode(', ', $appNames).' (from zendtop.json)', 'all_apps'),
                    new ChoiceOption('B', 'Pick specific apps', 'Toggle apps from zendtop.json with checkboxes', 'pick_apps'),
                    new ChoiceOption('C', 'Watch multiple custom projects', 'Enter name=dir pairs and optionally save to zendtop.json', 'multi'),
                    new ChoiceOption('D', 'Default watch folder', $defaultDir, 'default'),
                ],
            );
            $choice = $menu->pick($this->createDriver());
            if (null === $choice) {
                return 0;
            }
            if ('all_apps' === $choice->value) {
                return $this->cmdWatch([]);
            }
            if ('pick_apps' === $choice->value) {
                $letters = ['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H'];
                $opts = [];
                $defaults = [];
                foreach ($appNames as $idx => $name) {
                    $opts[] = new ChoiceOption($letters[$idx] ?? (string) ($idx + 1), $name, $configuredApps[$name], $name);
                    $defaults[] = $idx;
                }
                $picker = new ChoiceMenu(
                    'Configured apps',
                    'Select apps to watch together',
                    $opts,
                    'Space toggle · ↑/↓ move · Enter watch · Esc cancel',
                );
                $picked = $picker->pickMany($this->createDriver(), $defaults);
                if (null === $picked || [] === $picked) {
                    return 0;
                }
                $args = array_map(static fn (ChoiceOption $o): string => (string) $o->value, $picked);

                return $this->cmdWatch($args);
            }
            if ('multi' === $choice->value) {
                return $this->promptInteractiveMultiProjectWatch();
            }

            return $this->cmdWatch([$defaultDir]);
        }

        $menu = new ChoiceMenu(
            'Watch profiles',
            'Choose directory or projects to watch',
            [
                new ChoiceOption('A', 'Default watch folder', $defaultDir, 'default'),
                new ChoiceOption('B', 'Single custom directory', 'Enter one PHP-FPM or worker output_dir path', 'custom'),
                new ChoiceOption('C', 'Multiple projects / apps', 'Enter name=dir pairs (saved to zendtop.json for zero-flag watch)', 'multi'),
            ],
        );
        $choice = $menu->pick($this->createDriver());
        if (null === $choice) {
            return 0;
        }
        if ('default' === $choice->value) {
            return $this->cmdWatch([]);
        }
        if ('multi' === $choice->value) {
            return $this->promptInteractiveMultiProjectWatch();
        }

        $dir = ChoiceMenu::text($this->createDriver(), 'Profile directory path', $defaultDir, $defaultDir);
        if (null === $dir || '' === $dir) {
            return 0;
        }

        return $this->cmdWatch([$dir]);
    }

    private function promptInteractiveMultiProjectWatch(): int
    {
        $raw = ChoiceMenu::text(
            $this->createDriver(),
            'Apps to watch (name=path, separated by spaces)',
            'api=tmp/api billing=tmp/billing',
            '',
        );
        if (null === $raw || '' === trim($raw)) {
            return 0;
        }
        $normalized = '';
        $inQuote = null;
        for ($i = 0, $n = \strlen($raw); $i < $n; $i++) {
            $ch = $raw[$i];
            if (null !== $inQuote) {
                if ($ch === $inQuote) {
                    $inQuote = null;
                }
                $normalized .= $ch;
            } elseif ('"' === $ch || "'" === $ch) {
                $inQuote = $ch;
                $normalized .= $ch;
            } elseif (',' === $ch) {
                $normalized .= ' ';
            } else {
                $normalized .= $ch;
            }
        }
        $tokens = self::splitCommandLine($normalized);
        if ([] === $tokens) {
            return 0;
        }

        $namedApps = [];
        foreach ($tokens as $tok) {
            if (1 === preg_match('/^([A-Za-z0-9_.-]+)=(.+)$/', $tok, $m)) {
                $namedApps[$m[1]] = $m[2];
            }
        }
        if ([] !== $namedApps) {
            $saveMenu = new ChoiceMenu(
                'Save apps',
                'Save these apps to zendtop.json for zero-flag `zendtop watch`?',
                [
                    new ChoiceOption('A', 'Save to zendtop.json and watch', implode(', ', array_keys($namedApps)), 'save'),
                    new ChoiceOption('B', 'Watch once without saving', 'Do not modify zendtop.json', 'once'),
                ],
            );
            $saveChoice = $saveMenu->pick($this->createDriver());
            if (null === $saveChoice) {
                return 0;
            }
            if ('save' === $saveChoice->value) {
                try {
                    ConfigLoader::writeApps(ConfigLoader::FILENAME, $namedApps);
                    fwrite(\STDOUT, "  Saved apps to zendtop.json\n");
                } catch (\RuntimeException $e) {
                    fwrite(\STDERR, 'Warning: could not save zendtop.json: '.$e->getMessage()."\n");
                }
            }
        }

        return $this->cmdWatch($tokens);
    }

    /** @return list<string>|null */
    private function pickInteractiveRunArgs(bool $askOutput = true): ?array
    {
        $cwd = getcwd() ?: '.';
        $scripts = self::discoverPhpScripts($cwd);
        $allSuggestions = self::discoverPhpScripts($cwd, 30);
        $options = [];
        $letters = ['A', 'B', 'C', 'D', 'E', 'F'];
        foreach ($scripts as $idx => $script) {
            $options[] = new ChoiceOption($letters[$idx], $script, 'Run with PHP and profile', ['script', $script]);
        }
        $options[] = new ChoiceOption('T', 'Type a script or command', 'Example: artisan queue:work --once', ['custom', '']);

        $menu = new ChoiceMenu(
            'Profile script',
            [] !== $scripts ? 'Which PHP script do you want to profile?' : 'No PHP scripts found in this folder',
            $options,
        );
        $choice = $menu->pick($this->createDriver());
        if (null === $choice) {
            return null;
        }

        /** @var array{0: string, 1: string} $val */
        $val = $choice->value;
        if ('custom' === $val[0]) {
            $typed = ChoiceMenu::text(
                $this->createDriver(),
                'Which PHP script or command?',
                'report.php or php artisan test',
                '',
                $allSuggestions,
            );
            if (null === $typed || '' === $typed) {
                return null;
            }
            $cmdTokens = is_file($typed) ? [$typed] : self::splitCommandLine($typed);
            if ([] === $cmdTokens) {
                return null;
            }
        } else {
            $cmdTokens = [$val[1]];
        }

        if (!$askOutput) {
            return ['--', ...$cmdTokens];
        }

        $outMenu = new ChoiceMenu(
            'Output mode',
            'How do you want to view the profile?',
            [
                new ChoiceOption('A', 'Interactive TUI', 'Flamegraph, SQL, HTTP, and source lines', 'tui'),
                new ChoiceOption('B', 'Summary + save profile', 'Print summary and save a .ztp file for diff/check', 'save'),
            ],
        );
        $outChoice = $outMenu->pick($this->createDriver());
        if (null === $outChoice) {
            return null;
        }

        if ('save' === $outChoice->value) {
            $base = preg_replace('/[^a-zA-Z0-9_-]+/', '-', pathinfo($cmdTokens[0], \PATHINFO_FILENAME)) ?: 'profile';
            $defaultOut = trim($base, '-').'.ztp';
            $savePath = ChoiceMenu::text($this->createDriver(), 'Save profile as', $defaultOut, $defaultOut);
            if (null === $savePath || '' === $savePath) {
                return null;
            }

            return ['--summary', '-o', $savePath, '--', ...$cmdTokens];
        }

        return ['--', ...$cmdTokens];
    }

    private function pickInteractiveZtpFile(string $title, ?string $exclude = null): ?string
    {
        $cwd = getcwd() ?: '.';
        $files = self::discoverZtpFiles($cwd, $exclude);
        $allSuggestions = self::discoverZtpFiles($cwd, $exclude, 30);
        $options = [];
        $letters = ['A', 'B', 'C', 'D', 'E', 'F', 'G'];
        foreach ($files as $idx => $file) {
            $meta = is_file($file) ? Format::bytes((int) filesize($file)) : '';
            $options[] = new ChoiceOption($letters[$idx], $file, $meta, ['file', $file]);
        }
        $options[] = new ChoiceOption('T', 'Type a .ztp path', 'Enter a path to any saved profile', ['custom', '']);

        $menu = new ChoiceMenu(
            'Profile',
            [] !== $files ? $title : $title.' (no .ztp files found here)',
            $options,
        );
        $choice = $menu->pick($this->createDriver());
        if (null === $choice) {
            return null;
        }

        /** @var array{0: string, 1: string} $val */
        $val = $choice->value;
        if ('custom' === $val[0]) {
            $typed = ChoiceMenu::text($this->createDriver(), 'Profile path (.ztp)', 'saved.ztp', '', $allSuggestions);

            return null !== $typed && '' !== $typed ? $typed : null;
        }

        return $val[1];
    }

    /**
     * @param list<string> $files
     * @return array{rules: array<string, mixed>, markdown: bool, hint: string}|null
     */
    private function pickInteractiveCheckPreset(array $files): ?array
    {
        $isCompare = 2 === \count($files);

        $choices = $isCompare ? [
            ['A', 'Fail on new SQL N+1 loops', 'no_new_n1', true],
            ['B', 'Fail on new HTTP loops', 'no_new_http_loops', true],
            ['C', 'Zero SQL query growth', 'max_sql_delta', 0],
            ['D', 'Zero HTTP call growth', 'max_http_delta', 0],
        ] : [
            ['A', 'Fail on SQL N+1 queries', 'no_n1', true],
            ['B', 'Fail on repeated HTTP loops', 'no_http_loops', true],
            ['C', 'Max 30 SQL queries', 'max_sql', 30],
            ['D', 'Max 64 MB peak memory', 'max_mem', '64M'],
            ['E', 'Max 200 ms wall time', 'max_wall', '200ms'],
        ];
        $options = [];
        foreach ($choices as [$letter, $label, $key, $value]) {
            $flag = '--'.str_replace('_', '-', $key).(true === $value ? '' : '='.$value);
            $options[] = new ChoiceOption($letter, $label, $flag, [$key, $value]);
        }
        if ($isCompare) {
            $options[] = new ChoiceOption('E', 'Markdown PR table', '--markdown', 'markdown');
        }
        $options[] = new ChoiceOption('F', 'Save to zendtop.json', 'Reuse these checks next time', 'save');

        $menu = new ChoiceMenu(
            implode(' -> ', $files),
            $isCompare ? 'Which regression gates should fail CI?' : 'Which checks should fail CI?',
            $options,
            'Space or A-F toggle · ↑/↓ move · Enter run · Esc cancel',
        );
        $picked = $menu->pickMany($this->createDriver(), [0, 1]);
        if (null === $picked) {
            return null;
        }

        $config = [];
        $flags = [];
        $markdown = $save = false;
        foreach ($picked as $option) {
            if ('save' === $option->value) {
                $save = true;
            } elseif ('markdown' === $option->value) {
                $markdown = true;
            } else {
                [$key, $value] = $option->value;
                $config[$key] = $value;
                $flags[] = $option->detail;
            }
        }
        if ([] === $config) {
            throw new \RuntimeException('Select at least one check.');
        }
        $rules = ConfigLoader::parseRuleMap($config, $isCompare);
        if ($save) {
            ConfigLoader::writeStarter(ConfigLoader::FILENAME, $isCompare ? [] : $config, $isCompare ? $config : []);
            if (!$markdown) {
                fwrite(\STDOUT, "  Saved zendtop.json\n");
            }
        }

        $paths = array_map(static fn (string $file): string => preg_match('/^[\w.\/-]+$/D', $file) ? $file : escapeshellarg($file), $files);

        return [
            'rules' => $rules,
            'markdown' => $markdown,
            'hint' => 'zendtop check '.implode(' ', $paths).($save ? '' : ' '.implode(' ', $flags)),
        ];
    }

    /** @return list<string> */
    public static function discoverPhpScripts(string $dir, int $limit = 6): array
    {
        $found = [];
        $addIfPhp = static function (string $rel, bool $requirePhpCheck = false) use ($dir, &$found): void {
            $clean = ltrim(str_replace('\\', '/', $rel), '/');
            while (str_starts_with($clean, './')) {
                $clean = substr($clean, 2);
            }
            if ('' === $clean || str_contains($clean, '..') || \in_array($clean, $found, true)) {
                return;
            }
            $full = $dir.\DIRECTORY_SEPARATOR.str_replace('/', \DIRECTORY_SEPARATOR, $clean);
            if (!is_file($full)) {
                return;
            }
            if ($requirePhpCheck && !self::looksLikePhpScript($full)) {
                return;
            }
            $found[] = $clean;
        };

        foreach (['artisan', 'bin/console', 'index.php', 'public/index.php'] as $rel) {
            $addIfPhp($rel);
        }

        $composerFile = $dir.\DIRECTORY_SEPARATOR.'composer.json';
        if (is_file($composerFile) && is_readable($composerFile)) {
            $raw = @file_get_contents($composerFile);
            if (\is_string($raw) && '' !== $raw) {
                $json = json_decode($raw, true);
                if (\is_array($json) && isset($json['bin'])) {
                    $bins = \is_string($json['bin']) ? [$json['bin']] : (\is_array($json['bin']) ? $json['bin'] : []);
                    foreach ($bins as $bin) {
                        if (\is_string($bin)) {
                            $addIfPhp($bin, true);
                        }
                    }
                }
            }
        }

        $entries = @scandir($dir) ?: [];
        sort($entries);
        foreach ($entries as $entry) {
            if ('.' === $entry || '..' === $entry || str_starts_with($entry, '.')) {
                continue;
            }
            if (!str_ends_with(strtolower($entry), '.php')) {
                continue;
            }
            $addIfPhp($entry);
        }

        foreach (['phpunit', 'vendor/bin/phpunit', 'vendor/bin/simple-phpunit', 'vendor/bin/pest'] as $runner) {
            $addIfPhp($runner, true);
        }

        return \array_slice($found, 0, $limit);
    }

    private static function looksLikePhpScript(string $path): bool
    {
        if (str_ends_with(strtolower($path), '.php')) {
            return true;
        }
        $head = @file_get_contents($path, false, null, 0, 128);
        if (!\is_string($head) || '' === $head) {
            return false;
        }
        if (str_contains($head, '<?php')) {
            return true;
        }
        $firstLine = strtok($head, "\r\n");

        return \is_string($firstLine) && 1 === preg_match('/^#!.*\bphp(?:\d+(?:\.\d+)*)?(?:\s|$)/i', $firstLine);
    }

    /** @return list<string> */
    public static function discoverZtpFiles(string $dir, ?string $exclude = null, int $limit = 7): array
    {
        $excludeReal = null !== $exclude && is_file($exclude) ? realpath($exclude) : null;
        $candidates = [];

        $scanDir = static function (string $subRel) use ($dir, $exclude, $excludeReal, &$candidates): void {
            $fullDir = '' === $subRel ? $dir : $dir.\DIRECTORY_SEPARATOR.$subRel;
            foreach (@scandir($fullDir) ?: [] as $entry) {
                if ('.' === $entry || '..' === $entry || str_starts_with($entry, '.')) {
                    continue;
                }
                if (!str_ends_with(strtolower($entry), '.ztp')) {
                    continue;
                }
                $full = $fullDir.\DIRECTORY_SEPARATOR.$entry;
                if (!is_file($full)) {
                    continue;
                }
                $rel = '' === $subRel ? $entry : $subRel.'/'.$entry;
                if ($rel === $exclude || (null !== $excludeReal && false !== $excludeReal && realpath($full) === $excludeReal)) {
                    continue;
                }
                $candidates[$rel] = (int) (@filemtime($full) ?: 0);
            }
        };

        $scanDir('');
        foreach (@scandir($dir) ?: [] as $entry) {
            if ('.' === $entry || '..' === $entry || str_starts_with($entry, '.') || 'vendor' === $entry || 'node_modules' === $entry) {
                continue;
            }
            if (is_dir($dir.\DIRECTORY_SEPARATOR.$entry)) {
                $scanDir($entry);
            }
        }

        arsort($candidates);

        return \array_slice(array_keys($candidates), 0, $limit);
    }

    /** @return list<string> */
    public static function splitCommandLine(string $input): array
    {
        $tokens = [];
        $buf = '';
        $quote = null;
        $started = false;
        $len = \strlen($input);

        for ($i = 0; $i < $len; $i++) {
            $ch = $input[$i];
            if (null !== $quote) {
                if ($ch === $quote) {
                    $quote = null;
                } elseif ('"' === $quote && '\\' === $ch && $i + 1 < $len && ('"' === $input[$i + 1] || '\\' === $input[$i + 1])) {
                    $buf .= $input[++$i];
                } else {
                    $buf .= $ch;
                }
                continue;
            }
            if ('"' === $ch || "'" === $ch) {
                $quote = $ch;
                $started = true;
                continue;
            }
            if (' ' === $ch || "\t" === $ch) {
                if ($started) {
                    $tokens[] = $buf;
                    $started = false;
                    $buf = '';
                }
                continue;
            }
            $buf .= $ch;
            $started = true;
        }
        if (null !== $quote) {
            throw new \RuntimeException('Close the quote in the command.');
        }
        if ($started) {
            $tokens[] = $buf;
        }

        return $tokens;
    }

    public function resolveExtensionPath(): ?string
    {
        $override = trim((string) getenv('ZENDTOP_EXTENSION'));
        if ('' !== $override) {
            if (is_file($override) && is_readable($override)) {
                $head = @file_get_contents($override, false, null, 0, 4);
                if (\is_string($head) && self::looksLikeSharedLibrary($head)) {
                    return $override;
                }
            }

            return null;
        }

        $extFile = 'Windows' === \PHP_OS_FAMILY ? 'php_zendtop.dll' : 'zendtop.so';
        $candidates = [
            $this->rootDir.'/ext/modules/'.$extFile,
        ];

        $cached = $this->cachedBinaryPath();
        if (null !== $cached) {
            $candidates[] = $cached;
        }

        foreach ($candidates as $c) {
            if ('' !== $c && is_file($c) && is_readable($c)) {
                $head = @file_get_contents($c, false, null, 0, 4);
                if (\is_string($head) && self::looksLikeSharedLibrary($head)) {
                    return $c;
                }
            }
        }

        return null;
    }

    private function ensureExtensionPath(): ?string
    {
        $existing = $this->resolveExtensionPath();
        if (null !== $existing || '' !== trim((string) getenv('ZENDTOP_EXTENSION'))) {
            return $existing;
        }

        $downloaded = $this->downloadPrebuiltExtension();
        if (null !== $downloaded) {
            return $downloaded;
        }

        if ('Windows' !== \PHP_OS_FAMILY && 0 === $this->cmdBuild()) {
            return $this->resolveExtensionPath();
        }

        return null;
    }

    private function cachedBinaryPath(): ?string
    {
        $asset = $this->prebuiltAssetName();
        if (null === $asset) {
            return null;
        }
        if ('Windows' === \PHP_OS_FAMILY) {
            $base = getenv('LOCALAPPDATA') ?: getenv('USERPROFILE') ?: sys_get_temp_dir();

            return rtrim($base, '\\/').\DIRECTORY_SEPARATOR.'zendtop'.\DIRECTORY_SEPARATOR.'v'.self::VERSION.'-'.$asset;
        }
        $home = getenv('HOME') ?: sys_get_temp_dir();

        return rtrim($home, '/').'/.cache/zendtop/v'.self::VERSION.'-'.$asset;
    }

    private function prebuiltAssetName(): ?string
    {
        if ('Windows' === \PHP_OS_FAMILY) {
            $arch = \PHP_INT_SIZE === 8 ? 'x64' : null;
            if (null === $arch) {
                return null;
            }
            $ts = \PHP_ZTS ? 'ts' : 'nts';

            return sprintf('php_zendtop-php%d.%d-win-%s-%s.dll', \PHP_MAJOR_VERSION, \PHP_MINOR_VERSION, $arch, $ts);
        }

        if (\PHP_ZTS) {
            return null;
        }
        $os = match (\PHP_OS_FAMILY) {
            'Darwin' => 'darwin',
            'Linux' => self::isMuslLinux() ? 'linux-musl' : 'linux',
            default => null,
        };
        if (null === $os) {
            return null;
        }
        $machine = strtolower(php_uname('m'));
        $arch = match (true) {
            str_contains($machine, 'arm64') || str_contains($machine, 'aarch64') => 'arm64',
            str_contains($machine, 'x86_64') || str_contains($machine, 'amd64') => 'x86_64',
            default => null,
        };
        if (null === $arch) {
            return null;
        }

        return sprintf('zendtop-php%d.%d-%s-%s.so', \PHP_MAJOR_VERSION, \PHP_MINOR_VERSION, $os, $arch);
    }

    private static function isMuslLinux(): bool
    {
        if (is_file('/etc/alpine-release')) {
            return true;
        }

        return [] !== (glob('/lib/ld-musl-*.so*') ?: []);
    }

    private function downloadPrebuiltExtension(): ?string
    {
        $asset = $this->prebuiltAssetName();
        $dest = $this->cachedBinaryPath();
        if (null === $asset || null === $dest) {
            return null;
        }

        $dir = \dirname($dest);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            return null;
        }

        $baseUrl = sprintf('https://github.com/prateekbhujel/zendtop/releases/download/v%s', self::VERSION);
        $url = $baseUrl.'/'.$asset;
        fwrite(\STDERR, "Downloading prebuilt {$asset}...\n");

        $bin = self::fetchUrl($url);
        if (null === $bin || \strlen($bin) < 4096 || !self::looksLikeSharedLibrary($bin)) {
            return null;
        }

        $sums = self::fetchUrl($baseUrl.'/SHA256SUMS.txt') ?? self::fetchUrl($baseUrl.'/SHA256SUMS');
        if (null === $sums || !self::verifyAssetChecksum($bin, $sums, $asset)) {
            fwrite(\STDERR, "Checksum verification failed for {$asset}; refusing to install unverified binary.\n");

            return null;
        }

        $tmp = $dest.'.tmp.'.getmypid();
        if (false === @file_put_contents($tmp, $bin)) {
            return null;
        }
        @chmod($tmp, 0755);
        if (!@rename($tmp, $dest)) {
            @unlink($tmp);

            return null;
        }

        return $dest;
    }

    public static function parseSha256Sums(string $content, string $asset): ?string
    {
        foreach (preg_split('/\r?\n/', $content) ?: [] as $line) {
            $line = trim($line);
            if ('' === $line || str_starts_with($line, '#')) {
                continue;
            }
            if (preg_match('/^([0-9a-fA-F]{64})\s+\*?(.+)$/', $line, $m)) {
                $name = basename(trim($m[2]));
                if ($name === $asset) {
                    return strtolower($m[1]);
                }
            }
        }

        return null;
    }

    public static function verifyAssetChecksum(string $bytes, string $sumsContent, string $asset): bool
    {
        $expected = self::parseSha256Sums($sumsContent, $asset);
        if (null === $expected) {
            return false;
        }

        return hash_equals($expected, hash('sha256', $bytes));
    }

    public static function buildServeRouterCode(string $docroot, string $indexFile): string
    {
        $docReal = var_export(realpath($docroot) ?: $docroot, true);
        $indexReal = var_export(realpath($indexFile) ?: $indexFile, true);

        return <<<PHP
<?php
\$docReal = {$docReal};
\$indexReal = {$indexReal};
\$uri = rawurldecode((string) (parse_url(\$_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/'));
\$safeRel = null;
if (!str_contains(\$uri, "\\0") && !str_contains(\$uri, '\\\\')) {
    \$clean = [];
    \$valid = true;
    foreach (explode('/', ltrim(\$uri, '/')) as \$part) {
        if ('' === \$part || '.' === \$part) {
            continue;
        }
        if ('..' === \$part) {
            \$valid = false;
            break;
        }
        \$clean[] = \$part;
    }
    if (\$valid) {
        \$safeRel = implode(DIRECTORY_SEPARATOR, \$clean);
    }
}

if ('/favicon.ico' === \$uri && !is_file(\$docReal . DIRECTORY_SEPARATOR . 'favicon.ico')) {
    if (function_exists('zendtop_discard')) {
        zendtop_discard();
    }
    http_response_code(204);
    return true;
}

if (null !== \$safeRel && '' !== \$safeRel) {
    \$candidate = \$docReal . DIRECTORY_SEPARATOR . \$safeRel;
    \$realTarget = realpath(\$candidate);
    \$insideDocroot = false !== \$realTarget
        && (\$realTarget === \$docReal || str_starts_with(\$realTarget, \$docReal . DIRECTORY_SEPARATOR));

    if (is_file(\$candidate)) {
        \$ext = strtolower(pathinfo(\$candidate, PATHINFO_EXTENSION));
        if ('php' !== \$ext) {
            if (function_exists('zendtop_discard')) {
                zendtop_discard();
            }
            return false;
        }
        if (\$insideDocroot) {
            return false;
        }
    } elseif (is_dir(\$candidate)) {
        if (\$insideDocroot && is_file(\$realTarget . DIRECTORY_SEPARATOR . 'index.php')) {
            return false;
        }
        if (is_file(\$candidate . DIRECTORY_SEPARATOR . 'index.html')) {
            if (function_exists('zendtop_discard')) {
                zendtop_discard();
            }
            return false;
        }
    }
}

\$_SERVER['SCRIPT_FILENAME'] = \$indexReal;
require \$indexReal;
PHP;
    }

    private static function saveProfileFile(string $src, string $dest): bool
    {
        if (@rename($src, $dest)) {
            return true;
        }

        $destDir = \dirname($dest);
        if (!is_dir($destDir) || !is_writable($destDir)) {
            return false;
        }

        $tmp = @tempnam($destDir, '.zendtop-');
        if (false === $tmp) {
            return false;
        }

        if (!@copy($src, $tmp)
            || ('Windows' !== \PHP_OS_FAMILY && !@chmod($tmp, 0640 & ~umask()))
            || !@rename($tmp, $dest)
        ) {
            @unlink($tmp);

            return false;
        }

        @unlink($src);

        return true;
    }

    private static function fetchUrl(string $url): ?string
    {
        if (\filter_var(\ini_get('allow_url_fopen'), \FILTER_VALIDATE_BOOLEAN)) {
            $ctx = stream_context_create([
                'http' => [
                    'timeout' => 20,
                    'follow_location' => 1,
                    'user_agent' => 'zendtop/'.self::VERSION,
                ],
            ]);
            $bin = @file_get_contents($url, false, $ctx);
            if (\is_string($bin) && '' !== $bin) {
                return $bin;
            }
        }

        // Fallback to curl CLI when allow_url_fopen is disabled or TLS streams fail
        $proc = @proc_open(
            ['curl', '-fsSL', '--max-time', '25', $url],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        if (!\is_resource($proc)) {
            return null;
        }
        fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);

        return 0 === $code && \is_string($out) && '' !== $out ? $out : null;
    }

    private static function looksLikeSharedLibrary(string $bytes): bool
    {
        if ('MZ' === substr($bytes, 0, 2)) {
            return true;
        }
        $magic = substr($bytes, 0, 4);

        return "\x7fELF" === $magic
            || "\xcf\xfa\xed\xfe" === $magic
            || "\xfe\xed\xfa\xcf" === $magic
            || "\xca\xfe\xba\xbe" === $magic;
    }

    /**
     * @param list<string> $cmd
     * @return list<string>
     */
    private function injectPhpFlags(array $cmd, ?string $extPath): array
    {
        $flags = [];
        if (null !== $extPath) {
            $flags[] = '-d';
            $flags[] = self::iniSetting('extension', $extPath);
        }
        $flags[] = '-d';
        $flags[] = 'zendtop.output=';
        $flags[] = '-d';
        $flags[] = 'zendtop.output_dir=';
        $flags[] = '-d';
        $flags[] = 'zendtop.trigger=';
        foreach (self::CAPTURE_SETTINGS as $setting) {
            $flags[] = '-d';
            $flags[] = $setting;
        }

        return self::prependPhpFlags($cmd, $flags);
    }

    /**
     * @param list<string> $cmd
     * @return list<string>
     */
    private function buildRunCommand(array $cmd, ?string $extPath, ?string $outDir, bool $allInternals, string $internalsSpec = ''): array
    {
        $flags = [];
        if (null !== $extPath) {
            $flags[] = '-d';
            $flags[] = self::iniSetting('extension', $extPath);
        }
        if (null !== $outDir) {
            $flags[] = '-d';
            $flags[] = 'zendtop.output=';
            $flags[] = '-d';
            $flags[] = self::iniSetting('zendtop.output_dir', $outDir);
            $flags[] = '-d';
            $flags[] = 'zendtop.trigger=';
            if ($allInternals) {
                $flags[] = '-d';
                $flags[] = 'zendtop.all_internals=1';
            }
            if ('' !== $internalsSpec) {
                $flags[] = '-d';
                $flags[] = self::iniSetting('zendtop.internals', $internalsSpec);
            }
        }

        return self::prependPhpFlags($cmd, $flags);
    }

    public static function iniSetting(string $key, string $value): string
    {
        return $key.'="'.self::sanitizeIniValue($value).'"';
    }

    private static function sanitizeIniValue(string $value): string
    {
        return str_replace(['"', "\r", "\n", "\0"], '', $value);
    }

    /**
     * @param list<string> $cmd
     * @param list<string> $flags
     * @return list<string>
     */
    private static function prependPhpFlags(array $cmd, array $flags): array
    {
        $first = $cmd[0];
        $hasDir = str_contains($first, '/') || str_contains($first, '\\');
        $base = strtolower(basename($first));
        if (!$hasDir && ('php' === $base || 'php.exe' === $base)) {
            return [PHP_BINARY, ...$flags, ...\array_slice($cmd, 1)];
        }
        if ('php' === $base || 'php.exe' === $base || str_starts_with($base, 'php8') || str_starts_with($base, 'php@')) {
            return [$first, ...$flags, ...\array_slice($cmd, 1)];
        }

        return [PHP_BINARY, ...$flags, ...$cmd];
    }

    /** @param list<string> $cmd */
    private static function hasNoIniFlag(array $cmd): bool
    {
        $start = 0;
        $base = strtolower(basename($cmd[0] ?? ''));
        if ('php' === $base || 'php.exe' === $base || str_starts_with($base, 'php8') || str_starts_with($base, 'php@')) {
            $start = 1;
        }

        for ($i = $start, $n = \count($cmd); $i < $n; $i++) {
            $tok = $cmd[$i];
            if ('--' === $tok || !str_starts_with($tok, '-')) {
                break;
            }
            if ('-n' === $tok) {
                return true;
            }
            if (\in_array($tok, ['-c', '-d', '-f', '-r', '-B', '-R', '-F', '-E', '-z'], true)) {
                $i++;
            }
        }

        return false;
    }

    private static function removeDirRecursive(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ('.' === $entry || '..' === $entry) {
                continue;
            }
            $path = $dir.\DIRECTORY_SEPARATOR.$entry;
            if (is_dir($path) && !is_link($path)) {
                self::removeDirRecursive($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }

    private function parseTab(string $name): int
    {
        return match (strtolower($name)) {
            'flame', 'flamegraph', '2' => AppState::TAB_FLAME,
            'sql', 'n+1', '3' => AppState::TAB_SQL,
            'diff', '4' => AppState::TAB_DIFF,
            default => AppState::TAB_OVERVIEW,
        };
    }

    /**
     * @param list<string>          $cmd
     * @param array<string, string> $env
     * @return array{0: int, 1: int}
     */
    private function timeCommand(array $cmd, array $env): array
    {
        $nullDev = 'Windows' === \PHP_OS_FAMILY ? 'NUL' : '/dev/null';
        $t0 = hrtime(true);
        $code = -1;
        $proc = proc_open($cmd, [0 => ['file', $nullDev, 'r'], 1 => ['file', $nullDev, 'w'], 2 => ['file', $nullDev, 'w']], $pipes, getcwd() ?: null, $env);
        if (\is_resource($proc)) {
            $code = proc_close($proc);
        }

        return [hrtime(true) - $t0, $code];
    }
}
