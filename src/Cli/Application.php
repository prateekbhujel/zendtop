<?php

declare(strict_types=1);

namespace ZendTop\Cli;

use ZendTop\Export\HtmlFlamegraphExporter;
use ZendTop\Export\MarkdownDiffExporter;
use ZendTop\Format;
use ZendTop\Profile\Profile;
use ZendTop\Profile\ProfileDiff;
use ZendTop\Profile\ProfileLoader;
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

class Application
{
    public const VERSION = '0.4.4';

    // An explicit CLI capture should also work with a worker's php.ini.
    public const CAPTURE_SETTINGS = ['zendtop.worker=0', 'zendtop.sample_rate=1', 'zendtop.min_wall_ms=0'];

    protected ?ExtensionManager $extensions = null;

    public function __construct(
        protected readonly string $rootDir,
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
                $reexecTermSig = 0;
                $reexecExit = $this->runChildProcess($reexecCmd, [0 => \STDIN, 1 => \STDOUT, 2 => \STDERR], getcwd() ?: null, $env, $reexecSig, $reexecTermSig);
                if (null !== $reexecExit) {
                    return $reexecTermSig > 0 ? 128 + $reexecTermSig : $reexecExit;
                }
            }
        }

        if ('Windows' === \PHP_OS_FAMILY
            && '1' !== trim((string) getenv('ZENDTOP_WINPTY_REEXEC'))
            && '1' !== trim((string) getenv('ZENDTOP_NO_REEXEC'))
            && $this->isMinttyTty()
            && $this->commandWantsInteractiveTty($cmd, $args)
        ) {
            $winpty = self::findWinptyBinary();
            if (null !== $winpty) {
                $env = getenv();
                unset($env['ZENDTOP_OUT'], $env['ZENDTOP_OUT_DIR'], $env['ZENDTOP_TRIGGER']);
                $env['ZENDTOP_WINPTY_REEXEC'] = '1';
                $env['ZENDTOP_TUI_REEXEC'] = '1';
                $env['MSYS_NO_PATHCONV'] = '1';
                $env['MSYS2_ARG_CONV_EXCL'] = '*';
                $extPath = $this->isPreloadedGlobally() ? null : $this->resolveExtensionPath();
                $winptyCmd = [$winpty, PHP_BINARY];
                if (null !== $extPath) {
                    $winptyCmd[] = '-d';
                    $winptyCmd[] = self::iniSetting('extension', $extPath);
                }
                $winptyCmd[] = '-d';
                $winptyCmd[] = 'zendtop.output=';
                $winptyCmd[] = '-d';
                $winptyCmd[] = 'zendtop.output_dir=';
                $winptyCmd[] = '-d';
                $winptyCmd[] = 'zendtop.trigger=';
                array_push($winptyCmd, ...$argv);
                $winptyTermSig = 0;
                $winptyExit = $this->runChildProcess($winptyCmd, [0 => \STDIN, 1 => \STDOUT, 2 => \STDERR], getcwd() ?: null, $env, $winptySig, $winptyTermSig);
                if (null !== $winptyExit) {
                    return $winptyTermSig > 0 ? 128 + $winptyTermSig : $winptyExit;
                }
            }
            fwrite(\STDERR, "zendtop: Git Bash (mintty) needs winpty or ConPTY for interactive TUI. Run `winpty vendor/bin/zendtop` or use Windows Terminal / PowerShell.\n");
        }

        return $this->dispatch($cmd, $args, $hasCmd);
    }

    /** @param list<string> $args */
    protected function dispatch(string $cmd, array $args, bool $hasCmd): int
    {
        return match ($cmd) {
            '' => $this->isInteractiveTty() ? $this->cmdInteractiveHome() : $this->cmdHelp(false),
            'run' => $this->cmdRun($args),
            'request' => RequestCommand::run($this, $args),
            'serve' => $this->cmdServe($args),
            'watch' => $this->cmdWatch($args),
            'view' => $this->cmdView($args),
            'diff' => $this->cmdDiff($args),
            'scale' => $this->cmdScale($args),
            'leaks' => LeaksCommand::run($args),
            'check' => $this->cmdCheck($args),
            'html' => $this->cmdHtml($args),
            'bench' => $this->cmdBench($args),
            'build' => $this->cmdBuild($args),
            'doctor' => $this->cmdDoctor(),
            '-v', '--version', 'version' => $this->cmdVersion(),
            'help', '-h', '--help' => $this->cmdHelp($hasCmd),
            default => $this->cmdUnknown($cmd, $args),
        };
    }

    /** @param list<string> $args */
    protected function cmdUnknown(string $cmd, array $args = []): int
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
        $commands = ['run', 'request', 'serve', 'watch', 'view', 'diff', 'scale', 'leaks', 'check', 'html', 'bench', 'build', 'doctor', 'version', 'help'];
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
    protected function cmdRun(array $args): int
    {
        $outPath = null;
        $htmlPath = null;
        $appLogPath = null;
        $quietApp = false;
        $summaryOnly = false;
        $jsonOutput = false;
        $allInternals = false;
        $extraInternals = [];
        $sampleMs = 0;
        $sampleOnly = false;
        $noExplain = false;
        $redisStreams = false;
        $appOnly = false;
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
                fwrite(\STDOUT, "Usage: zendtop run [-o saved.ztp] [--summary] [--json] [--app-only] [--app-log=file.log|--quiet-app] [--html=flame.html] [--tab=overview|flame|sql] [--lines] [--sample-ms=N] [--sample-only] [--no-explain] [--redis-streams] [--internals=fn*] [--all-internals] [--] <script.php | php ...>\n");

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
            if ('--app-log' === $a) {
                $appLogPath = $args[++$i] ?? '';
                continue;
            }
            if (str_starts_with($a, '--app-log=')) {
                $appLogPath = substr($a, 10);
                continue;
            }
            if ('--quiet-app' === $a) {
                $quietApp = true;
                continue;
            }
            if ('--summary' === $a) {
                $summaryOnly = true;
                continue;
            }
            if ('--json' === $a) {
                $jsonOutput = true;
                continue;
            }
            if ('--all-internals' === $a) {
                $allInternals = true;
                continue;
            }
            if ('--lines' === $a) {
                $sampleMs = $sampleMs > 0 ? $sampleMs : 2;
                continue;
            }
            if ('--sample-only' === $a) {
                $sampleOnly = true;
                $sampleMs = $sampleMs > 0 ? $sampleMs : 2;
                continue;
            }
            if ('--no-explain' === $a) {
                $noExplain = true;
                continue;
            }
            if ('--redis-streams' === $a) {
                $redisStreams = true;
                continue;
            }
            if ('--app-only' === $a) {
                $appOnly = true;
                continue;
            }
            if ('--sample-ms' === $a) {
                $sampleMs = max(1, min(1000, (int) ($args[++$i] ?? 2)));
                continue;
            }
            if (str_starts_with($a, '--sample-ms=')) {
                $sampleMs = max(1, min(1000, (int) substr($a, 12)));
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
            if ('--tab' === $a) {
                $initialTabRaw = $args[++$i] ?? '';
                $initialTab = $this->parseTab($initialTabRaw);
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
            if ($jsonOutput) {
                $preserved[] = '--json';
            }
            if (null !== $appLogPath) {
                $preserved[] = '--app-log='.$appLogPath;
            }
            if ($quietApp) {
                $preserved[] = '--quiet-app';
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
            if ($sampleMs > 0) {
                $preserved[] = '--sample-ms='.$sampleMs;
            }
            if ($sampleOnly) {
                $preserved[] = '--sample-only';
            }
            if ($noExplain) {
                $preserved[] = '--no-explain';
            }
            if ($redisStreams) {
                $preserved[] = '--redis-streams';
            }
            if ($appOnly) {
                $preserved[] = '--app-only';
            }

            return $this->cmdRun([...$preserved, ...$picked]);
        }

        if ([] === $cmdTokens || '' === $outPath || '' === $htmlPath || '' === $appLogPath) {
            fwrite(\STDERR, "Usage: zendtop run [--out=file.ztp] [--summary] [--json] [--app-log=file.log|--quiet-app] [--html=flame.html] -- php <script.php> [args...]\n");

            return 2;
        }

        $appStdoutDesc = \STDOUT;
        if (null !== $appLogPath) {
            $logDir = dirname($appLogPath);
            if (!is_dir($logDir) || !is_writable($logDir) || (is_file($appLogPath) && !is_writable($appLogPath))) {
                fwrite(\STDERR, "Cannot write app stdout log to {$appLogPath}.\n");

                return 2;
            }
            $appStdoutDesc = ['file', $appLogPath, 'w'];
        } elseif ($quietApp) {
            $appStdoutDesc = ['file', 'Windows' === \PHP_OS_FAMILY ? 'NUL' : '/dev/null', 'w'];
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
        $tempFile = false;
        if (null === $outPath) {
            $outPath = $runDir.\DIRECTORY_SEPARATOR.'merged.ztp';
            $tempFile = true;
        }

        $enableExplain = !$sampleOnly && !$noExplain && '0' !== trim((string) getenv('ZENDTOP_EXPLAIN'));
        $enableRedisStreams = $redisStreams || '1' === trim((string) getenv('ZENDTOP_REDIS_STREAMS'));
        $prepared = $this->prepareProcessCapture(
            $cmdTokens,
            $runDir,
            $preloaded,
            $extPath,
            $enableExplain,
            $allInternals,
            $internalsSpec,
            $sampleMs,
            $sampleOnly,
            [],
            $enableRedisStreams,
        );
        if (null === $prepared) {
            self::removeDirRecursive($runDir);

            return 1;
        }
        $execCmd = $prepared['cmd'];
        $env = $prepared['env'];

        try {
            $t0 = hrtime(true);
            $descriptors = [0 => \STDIN, 1 => $appStdoutDesc, 2 => \STDERR];
            $receivedSignal = null;
            $termSignal = 0;
            $exitCode = $this->runChildProcess(
                $execCmd,
                $descriptors,
                getcwd() ?: null,
                $env,
                $receivedSignal,
                $termSignal,
            );
            if (null === $exitCode) {
                fwrite(\STDERR, "Failed to launch target command.\n");

                return 1;
            }
            $cmdWallNs = max(0, hrtime(true) - $t0);

            $captured = glob($runDir.\DIRECTORY_SEPARATOR.'*.ztp') ?: [];
            sort($captured);

            if ([] === $captured) {
                if ($termSignal > 0) {
                    return 128 + $termSignal;
                }
                if (null !== $receivedSignal) {
                    return $exitCode > 0 ? $exitCode : 128 + $receivedSignal;
                }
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

            if (null !== $htmlPath && !self::writeHtml($profile, $htmlPath, $jsonOutput)) {
                $exitCode = $exitCode ?: 1;
            }

            if ($jsonOutput) {
                fwrite(\STDOUT, json_encode(
                    SummaryPrinter::toJsonArray($profile, $tempFile ? null : $outPath, $appOnly),
                    \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR,
                )."\n");
            } elseif ($summaryOnly || null !== $receivedSignal || !stream_isatty(\STDOUT) || !stream_isatty(\STDIN)) {
                $this->printNonTtyView($profile, $tempFile ? null : $outPath, $initialTab, $appOnly);
            } else {
                $app = new App($this->createDriver());
                $app->run($profile, null, $initialTab);
            }
        } finally {
            self::removeDirRecursive($runDir);
        }

        if ($termSignal > 0) {
            return 128 + $termSignal;
        }

        return $exitCode;
    }

    /**
     * Launches a child process, forwards termination signals to it, and waits until it exits.
     *
     * @param list<string>            $cmd
     * @param array<int, mixed>       $descriptors
     * @param array<string, string>   $env
     */
    protected function runChildProcess(
        array $cmd,
        array $descriptors,
        ?string $cwd,
        array $env,
        ?int &$receivedSignal = null,
        int &$termSignal = 0,
    ): ?int {
        $receivedSignal = null;
        $termSignal = 0;
        $proc = null;
        $pendingSignals = [];
        $posixSignals = [];
        $prevHandlers = [];
        $prevAsync = null;
        $winCtrlHandler = null;

        if (\function_exists('pcntl_signal') && \function_exists('pcntl_async_signals')) {
            $prevAsync = pcntl_async_signals(true);
            $posixSignals = [\SIGTERM, \SIGINT];
            if (\defined('SIGHUP')) {
                $posixSignals[] = \SIGHUP;
            }
            $onSignal = static function (int $sig) use (&$receivedSignal, &$pendingSignals, &$proc): void {
                $receivedSignal ??= $sig;
                if (\is_resource($proc)) {
                    @proc_terminate($proc, $sig);
                } else {
                    $pendingSignals[] = $sig;
                }
            };
            foreach ($posixSignals as $sig) {
                $prevHandlers[$sig] = \function_exists('pcntl_signal_get_handler')
                    ? pcntl_signal_get_handler($sig)
                    : \SIG_DFL;
                pcntl_signal($sig, $onSignal);
            }
        } elseif ('Windows' === \PHP_OS_FAMILY && \function_exists('sapi_windows_set_ctrl_handler')) {
            $winCtrlHandler = static function (int $event) use (&$receivedSignal, &$pendingSignals, &$proc): void {
                $sig = (\defined('PHP_WINDOWS_EVENT_CTRL_BREAK') && \PHP_WINDOWS_EVENT_CTRL_BREAK === $event) ? 15 : 2;
                $receivedSignal ??= $sig;
                if (\is_resource($proc)) {
                    @proc_terminate($proc);
                } else {
                    $pendingSignals[] = $sig;
                }
            };
            @sapi_windows_set_ctrl_handler($winCtrlHandler, true);
        }

        try {
            $proc = @proc_open($cmd, $descriptors, $pipes, $cwd, $env);
            if (!\is_resource($proc)) {
                return null;
            }

            if ([] === $posixSignals && null === $winCtrlHandler) {
                return proc_close($proc);
            }

            $exitCode = -1;
            $sleepUs = 1_000;
            while (true) {
                if ([] !== $pendingSignals) {
                    $queued = $pendingSignals;
                    $pendingSignals = [];
                    foreach ($queued as $sig) {
                        if ('Windows' === \PHP_OS_FAMILY) {
                            @proc_terminate($proc);
                        } else {
                            @proc_terminate($proc, $sig);
                        }
                    }
                }
                $status = proc_get_status($proc);
                if (!$status['running']) {
                    $exitCode = (int) $status['exitcode'];
                    if (!empty($status['signaled']) && !empty($status['termsig'])) {
                        $termSignal = (int) $status['termsig'];
                    }
                    break;
                }
                usleep($sleepUs);
                if ($sleepUs < 10_000) {
                    $sleepUs = min(10_000, $sleepUs * 2);
                }
            }

            $closeCode = proc_close($proc);
            if ($exitCode < 0 && $closeCode >= 0) {
                $exitCode = $closeCode;
            }

            return $exitCode;
        } finally {
            foreach ($prevHandlers as $sig => $handler) {
                pcntl_signal($sig, $handler);
            }
            if (null !== $prevAsync) {
                pcntl_async_signals($prevAsync);
            }
            if (null !== $winCtrlHandler && \function_exists('sapi_windows_set_ctrl_handler')) {
                @sapi_windows_set_ctrl_handler($winCtrlHandler, false);
            }
        }
    }

    /** @param list<string> $args */
    protected function cmdServe(array $args): int
    {
        $host = '127.0.0.1';
        $port = 8000;
        $docroot = null;
        $router = null;
        $allInternals = false;
        $extraInternals = [];
        $sampleMs = 0;
        $sampleOnly = false;
        $noExplain = false;
        $redisStreams = false;
        $webEnabled = false;
        $webPort = 0;
        $webStrictPort = false;

        for ($i = 0, $n = \count($args); $i < $n; $i++) {
            $a = $args[$i];
            if ('-h' === $a || '--help' === $a) {
                fwrite(\STDOUT, "Usage: zendtop serve [--host=127.0.0.1] [--port=8000] [--docroot=public] [--web[=PORT]] [--lines] [--sample-ms=2] [--sample-only] [--no-explain] [--redis-streams] [--internals=fn*] [--all-internals] [router.php]\n");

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
            } elseif ('--lines' === $a) {
                $sampleMs = $sampleMs > 0 ? $sampleMs : 2;
            } elseif ('--sample-only' === $a) {
                $sampleOnly = true;
                $sampleMs = $sampleMs > 0 ? $sampleMs : 2;
            } elseif ('--no-explain' === $a) {
                $noExplain = true;
            } elseif ('--redis-streams' === $a) {
                $redisStreams = true;
            } elseif ('--sample-ms' === $a) {
                $sampleMs = max(1, min(1000, (int) ($args[++$i] ?? 2)));
            } elseif (str_starts_with($a, '--sample-ms=')) {
                $sampleMs = max(1, min(1000, (int) substr($a, 12)));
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

        $enableExplain = !$sampleOnly && !$noExplain && '0' !== trim((string) getenv('ZENDTOP_EXPLAIN'));
        $enableRedisStreams = $redisStreams || '1' === trim((string) getenv('ZENDTOP_REDIS_STREAMS'));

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
        $serverCmd[] = '-d';
        $serverCmd[] = 'zendtop.explain='.($enableExplain ? '1' : '0');
        if ($enableRedisStreams) {
            $serverCmd[] = '-d';
            $serverCmd[] = 'zendtop.redis_streams=1';
        }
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
        if ($sampleMs > 0) {
            $serverCmd[] = '-d';
            $serverCmd[] = 'zendtop.sample_interval_ms='.$sampleMs;
        }
        if ($sampleOnly) {
            $serverCmd[] = '-d';
            $serverCmd[] = 'zendtop.sample_only=1';
        }
        $serverCmd[] = '-S';
        $serverCmd[] = "{$host}:{$port}";
        $serverCmd[] = '-t';
        $serverCmd[] = $docroot;
        if (null !== $router) {
            $serverCmd[] = $router;
        }

        $env = getenv();
        unset($env['ZENDTOP_OUT'], $env['ZENDTOP_TRIGGER'], $env['ZENDTOP_INTERNALS'], $env['ZENDTOP_ALL_INTERNALS'], $env['ZENDTOP_SAMPLE_MS'], $env['ZENDTOP_SAMPLE_ONLY'], $env['ZENDTOP_EXPLAIN'], $env['ZENDTOP_REDIS_STREAMS']);
        $env['ZENDTOP_OUT_DIR'] = $watchDir;
        if ($allInternals) {
            $env['ZENDTOP_ALL_INTERNALS'] = '1';
        }
        if ('' !== $internalsSpec) {
            $env['ZENDTOP_INTERNALS'] = self::sanitizeIniValue($internalsSpec);
        }
        if ($sampleMs > 0) {
            $env['ZENDTOP_SAMPLE_MS'] = (string) $sampleMs;
        }
        if ($sampleOnly) {
            $env['ZENDTOP_SAMPLE_ONLY'] = '1';
        }
        if ($enableExplain) {
            $env['ZENDTOP_EXPLAIN'] = '1';
        }
        if ($enableRedisStreams) {
            $env['ZENDTOP_REDIS_STREAMS'] = '1';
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
        $winCtrlHandler = null;
        if (\function_exists('pcntl_signal') && \function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
            $onSignal = static function () use (&$stopped): void {
                $stopped = true;
            };
            pcntl_signal(\SIGINT, $onSignal);
            pcntl_signal(\SIGTERM, $onSignal);
            $signalsInstalled = true;
        } elseif ('Windows' === \PHP_OS_FAMILY && \function_exists('sapi_windows_set_ctrl_handler')) {
            $winCtrlHandler = static function () use (&$stopped): void {
                $stopped = true;
            };
            @sapi_windows_set_ctrl_handler($winCtrlHandler, true);
        }

        try {
            // A socket probe can succeed against a different server already on this port.
            $bound = false;
            $deadline = microtime(true) + 3.0;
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
            if (null !== $winCtrlHandler && \function_exists('sapi_windows_set_ctrl_handler')) {
                @sapi_windows_set_ctrl_handler($winCtrlHandler, false);
            }
            if (null !== $webUi) {
                $webUi->stop();
            }
            if (\is_resource($proc)) {
                self::stopServerProcess($proc);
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
     * Stops a proc_open server process and any child worker processes it forked.
     *
     * @param resource $proc
     */
    public static function stopServerProcess($proc): void
    {
        $st = proc_get_status($proc);
        $pid = (int) ($st['pid'] ?? 0);
        if ('Windows' === \PHP_OS_FAMILY) {
            @proc_terminate($proc);
            if ($pid > 0) {
                @exec('taskkill /F /T /PID '.$pid.' >NUL 2>&1');
            }
            @proc_close($proc);

            return;
        }

        // Snapshot descendants before terminating the parent so forked workers reparented to PID 1 are still cleaned up.
        $descendants = $pid > 0 ? self::findDescendantPids($pid) : [];
        @proc_terminate($proc);
        self::signalPids($descendants, 15);

        if ($pid > 0) {
            $killDeadline = microtime(true) + 1.0;
            while (microtime(true) < $killDeadline && (proc_get_status($proc)['running'] || self::anyPidAlive($descendants))) {
                usleep(20_000);
            }
            if (proc_get_status($proc)['running']) {
                $descendants = array_values(array_unique(array_merge($descendants, self::findDescendantPids($pid))));
                @proc_terminate($proc, 9);
            }
            self::signalPids($descendants, 9);
        }
        @proc_close($proc);
    }

    /**
     * @return list<int>
     */
    private static function findDescendantPids(int $rootPid): array
    {
        if ($rootPid <= 0) {
            return [];
        }

        /** @var array<int, list<int>> $childrenByParent */
        $childrenByParent = [];
        if (is_dir('/proc')) {
            foreach (@scandir('/proc') ?: [] as $entry) {
                if (!ctype_digit($entry)) {
                    continue;
                }
                $childPid = (int) $entry;
                $status = @file_get_contents("/proc/{$entry}/status");
                if (!\is_string($status)) {
                    continue;
                }
                if (1 === preg_match('/^PPid:\s*(\d+)/m', $status, $m)) {
                    $childrenByParent[(int) $m[1]][] = $childPid;
                }
            }
        } else {
            $lines = [];
            @exec('ps -ax -o pid=,ppid= 2>/dev/null', $lines);
            foreach ($lines as $line) {
                if (1 === preg_match('/^\s*(\d+)\s+(\d+)\s*$/', $line, $m)) {
                    $childrenByParent[(int) $m[2]][] = (int) $m[1];
                }
            }
        }

        $found = [];
        $seen = [$rootPid => true];
        $queue = [$rootPid];
        while ([] !== $queue) {
            $parent = array_shift($queue);
            foreach ($childrenByParent[$parent] ?? [] as $child) {
                if (isset($seen[$child]) || $child <= 0) {
                    continue;
                }
                $seen[$child] = true;
                $found[] = $child;
                $queue[] = $child;
            }
        }

        return $found;
    }

    /**
     * @param list<int> $pids
     */
    private static function signalPids(array $pids, int $signal): void
    {
        $valid = [];
        foreach ($pids as $pid) {
            if ($pid > 0) {
                $valid[] = $pid;
            }
        }
        if ([] === $valid) {
            return;
        }
        if (\function_exists('posix_kill')) {
            foreach ($valid as $pid) {
                @posix_kill($pid, $signal);
            }

            return;
        }
        $sigFlag = 9 === $signal ? '-KILL' : '-TERM';
        @exec('kill '.$sigFlag.' '.implode(' ', $valid).' 2>/dev/null');
    }

    /**
     * @param list<int> $pids
     */
    private static function anyPidAlive(array $pids): bool
    {
        if ([] === $pids) {
            return false;
        }
        if (\function_exists('posix_kill')) {
            foreach ($pids as $pid) {
                if ($pid > 0 && @posix_kill($pid, 0)) {
                    return true;
                }
            }

            return false;
        }
        foreach ($pids as $pid) {
            if ($pid <= 0) {
                continue;
            }
            if (is_dir('/proc')) {
                if (is_dir("/proc/{$pid}")) {
                    return true;
                }
                continue;
            }
            $out = [];
            $rc = 1;
            @exec('kill -0 '.$pid.' 2>/dev/null', $out, $rc);
            if (0 === $rc) {
                return true;
            }
        }

        return false;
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
    protected function cmdWatch(array $args): int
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
        $winCtrlHandler = null;
        if ($webEnabled && (!stream_isatty(\STDOUT) || !stream_isatty(\STDIN))) {
            if (\function_exists('pcntl_signal') && \function_exists('pcntl_async_signals')) {
                pcntl_async_signals(true);
                $onSignal = static function () use (&$stopped): void {
                    $stopped = true;
                };
                pcntl_signal(\SIGINT, $onSignal);
                pcntl_signal(\SIGTERM, $onSignal);
                $signalsInstalled = true;
            } elseif ('Windows' === \PHP_OS_FAMILY && \function_exists('sapi_windows_set_ctrl_handler')) {
                $winCtrlHandler = static function () use (&$stopped): void {
                    $stopped = true;
                };
                @sapi_windows_set_ctrl_handler($winCtrlHandler, true);
            }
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
            if (null !== $winCtrlHandler && \function_exists('sapi_windows_set_ctrl_handler')) {
                @sapi_windows_set_ctrl_handler($winCtrlHandler, false);
            }
            if (null !== $webUi) {
                $webUi->stop();
            }
        }
    }

    protected static function parseWebPort(string $raw): ?int
    {
        if (1 !== preg_match('/^\d+$/D', $raw)) {
            return null;
        }
        $port = (int) $raw;

        return ($port >= 1 && $port <= 65535) ? $port : null;
    }

    protected static function openBrowserUrl(string $url): void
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
    protected function cmdView(array $args): int
    {
        $path = null;
        $summaryOnly = false;
        $jsonOutput = false;
        $appOnly = false;
        $initialTab = null;

        for ($i = 0, $n = \count($args); $i < $n; $i++) {
            $a = $args[$i];
            if ('-h' === $a || '--help' === $a) {
                fwrite(\STDOUT, "Usage: zendtop view <profile.ztp> [--tab=overview|flame|sql] [--summary] [--json] [--app-only]\n");

                return 0;
            }
            if ('--summary' === $a) {
                $summaryOnly = true;
            } elseif ('--json' === $a) {
                $jsonOutput = true;
            } elseif ('--app-only' === $a) {
                $appOnly = true;
            } elseif ('--tab' === $a) {
                $initialTab = $this->parseTab($args[++$i] ?? '');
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
                fwrite(\STDERR, "Usage: zendtop view <profile.ztp> [--tab=overview|flame|sql] [--summary] [--json] [--app-only]\n");

                return 2;
            }
        }

        $profile = ProfileLoader::loadFile($path);
        if ($jsonOutput) {
            fwrite(\STDOUT, json_encode(
                SummaryPrinter::toJsonArray($profile, $path, $appOnly),
                \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR,
            )."\n");

            return 0;
        }
        if ($summaryOnly || !stream_isatty(\STDOUT) || !stream_isatty(\STDIN)) {
            $this->printNonTtyView($profile, $path, $initialTab, $appOnly);

            return 0;
        }

        $app = new App($this->createDriver());
        $app->run($profile, null, $initialTab);

        return 0;
    }

    public function printNonTtyView(Profile $profile, ?string $savedPath, ?int $tab, bool $appOnly): void
    {
        if (AppState::TAB_SQL === $tab) {
            SummaryPrinter::printSqlTab($profile, $savedPath);

            return;
        }
        if (AppState::TAB_FLAME === $tab) {
            SummaryPrinter::printFlameTab($profile, $savedPath, $appOnly);

            return;
        }
        $this->printSummary($profile, $savedPath, $appOnly);
    }

    /** @param list<string> $args */
    protected function cmdDiff(array $args): int
    {
        $markdown = false;
        $jsonOutput = false;
        $files = [];
        foreach ($args as $a) {
            if ('-h' === $a || '--help' === $a) {
                fwrite(\STDOUT, "Usage: zendtop diff <before.ztp> <after.ztp> [--markdown] [--json]\n");

                return 0;
            }
            if ('--markdown' === $a || '--md' === $a) {
                $markdown = true;
            } elseif ('--json' === $a) {
                $jsonOutput = true;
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
                fwrite(\STDERR, "Usage: zendtop diff <before.ztp> <after.ztp> [--markdown] [--json]\n");

                return 2;
            }
        }

        $before = ProfileLoader::loadFile($files[0]);
        $after = ProfileLoader::loadFile($files[1]);
        $diff = ProfileDiff::compare($before, $after);

        if ($jsonOutput) {
            fwrite(\STDOUT, json_encode(
                SummaryPrinter::diffToJsonArray($diff),
                \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR,
            )."\n");

            return 0;
        }

        if ($markdown || !stream_isatty(\STDOUT) || !stream_isatty(\STDIN)) {
            fwrite(\STDOUT, MarkdownDiffExporter::export($diff));

            return 0;
        }

        $app = new App($this->createDriver());
        $app->run($after, $diff, AppState::TAB_DIFF);

        return 0;
    }

    /** @param list<string> $args */
    protected function cmdCheck(array $args): int
    {
        return CheckCommand::run($this, $args);
    }

    /** @param list<string> $args */
    protected function cmdHtml(array $args): int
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

    public static function writeHtml(Profile $profile, string $out, bool $toStderr = false): bool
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
        fwrite($toStderr ? \STDERR : \STDOUT, "Wrote HTML to {$out}\n");

        return true;
    }

    /** @param list<string> $args */
    protected function cmdScale(array $args): int
    {
        return ScaleCommand::run($this, $args);
    }

    /** @param list<string> $args */
    protected function cmdBench(array $args): int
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

        $profCmd = $this->injectPhpFlags($cmdTokens, $extPath, false);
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

    /** @param list<string> $args */
    protected function cmdBuild(array $args = []): int
    {
        if (\in_array('-h', $args, true) || \in_array('--help', $args, true)) {
            fwrite(\STDOUT, "Usage: zendtop build\n\nCompile the zendtop C extension from local source with phpize.\n");

            return 0;
        }

        return $this->extensions()->buildFromSource();
    }

    protected function cmdDoctor(): int
    {
        $preloaded = $this->isPreloadedGlobally();
        $override = trim((string) getenv('ZENDTOP_EXTENSION'));
        $extPath = $preloaded ? 'loaded via php.ini' : $this->resolveExtensionPath();
        $extValid = $preloaded || (null !== $extPath && $this->canLoadExtension($extPath));
        $hasTerm = NativeTerminalDriver::isAvailable();
        $hasNativeTty = ZendTopTerminalDriver::isAvailable();
        $tuiLabel = match (true) {
            $hasNativeTty => ('Windows' === \PHP_OS_FAMILY ? 'zendtop-win32 (native Win32)' : 'zendtop-tty (native C)'),
            $extValid => ('Windows' === \PHP_OS_FAMILY ? 'zendtop-win32 (on TUI launch)' : 'zendtop-tty (on TUI launch)'),
            $hasTerm => method_exists(\Io\Terminal\Terminal::class, 'fromStdio') ? 'Io\\Terminal' : 'ext-terminal (native C)',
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

    protected function canLoadExtension(string $path): bool
    {
        return $this->extensions()->canLoadExtension($path);
    }

    protected function cmdVersion(): int
    {
        fwrite(\STDOUT, 'zendtop '.self::VERSION."\n");

        return 0;
    }

    protected function cmdHelp(bool $full): int
    {
        $ver = self::VERSION;
        fwrite(\STDOUT, <<<TEXT
zendtop v{$ver} - PHP profiler

  zendtop serve                     Profile a local web app
  zendtop request /path             Profile one HTTP route non-interactively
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
  zendtop leaks <dir-or-files>      Prove or rule out worker memory leaks across GC runs
  zendtop check pr.ztp --no-n1      Fail CI on budgets or regressions
  zendtop bench -- php report.php   Measure overhead
  zendtop build                     Compile the extension
  zendtop doctor                    Check the installation

  serve      --host=127.0.0.1  --port=8000  --docroot=public  --web[=PORT]  [router.php]
  request    -X GET  -H "K: V"  -b "k=v"  -d BODY  --docroot=public  --router=FILE  -o out.ztp  <path>
  serve/run  --lines  --sample-ms=2  --sample-only  --no-explain  --redis-streams  --internals=ob_*  --all-internals
  run        -o saved.ztp  --html=report.html  --app-log=file.log|--quiet-app  -- php <command>
  run/view   --summary  --json  --app-only  --tab=overview|flame|sql
  diff       --markdown  --json
  scale      N1=a.ztp N2=b.ztp ... | --sizes=10,50,200 -- php script.php {n}
  leaks      <dir | files...>  --json  --fail-on-leak  --fail-on-likely
  check      [base.ztp] pr.ztp  --no-n1  --no-full-scans  --max-sql=30  --max-mem=64M  --exclude-file=PAT  --only-under=DIR  --markdown|--json  --verbose
  html       -o report.html
  bench      --runs=5

  Run bare `zendtop` in a terminal for the interactive A/B menu.
  Add `zendtop.json` in your project root to run `zendtop check` with no flags.

TEXT);

        return 0;
    }

    /**
     * Print a compact plain-text summary of a captured profile.
     */
    public function printSummary(Profile $p, ?string $savedPath = null, bool $appOnly = false): void
    {
        SummaryPrinter::print($p, $savedPath, $appOnly);
    }

    public function createDriver(): TerminalDriver
    {
        if (ZendTopTerminalDriver::isAvailable()) {
            return new ZendTopTerminalDriver();
        }
        if (NativeTerminalDriver::isAvailable()) {
            try {
                return new NativeTerminalDriver();
            } catch (\Throwable) {
            }
        }
        if ('Windows' === \PHP_OS_FAMILY) {
            return new WindowsTerminalDriver();
        }

        return new PosixTerminalDriver();
    }

    public function isPreloadedGlobally(): bool
    {
        return \extension_loaded('zendtop') && '1' !== getenv('ZENDTOP_TUI_REEXEC');
    }

    public function isInteractiveTty(): bool
    {
        if ('1' === trim((string) getenv('ZENDTOP_NON_INTERACTIVE'))) {
            return false;
        }

        return stream_isatty(\STDIN) && stream_isatty(\STDOUT);
    }

    protected function isMinttyCandidateEnv(): bool
    {
        if ('Windows' !== \PHP_OS_FAMILY || '1' === trim((string) getenv('ZENDTOP_NON_INTERACTIVE'))) {
            return false;
        }
        if (stream_isatty(\STDIN) && stream_isatty(\STDOUT)) {
            return false;
        }

        return '' !== trim((string) getenv('MSYSTEM'))
            || 'mintty' === strtolower(trim((string) getenv('TERM_PROGRAM')))
            || '' !== trim((string) getenv('CYGWIN'));
    }

    protected function isMinttyTty(): bool
    {
        return 'Windows' === \PHP_OS_FAMILY
            && '1' !== trim((string) getenv('ZENDTOP_NON_INTERACTIVE'))
            && \function_exists('zendtop_tty_is_mintty')
            && \zendtop_tty_is_mintty();
    }

    protected static function findWinptyBinary(): ?string
    {
        $candidates = [];
        $pathEnv = (string) getenv('PATH');
        if ('' !== $pathEnv) {
            foreach (explode(\PATH_SEPARATOR, $pathEnv) as $dir) {
                $dir = trim($dir, " \t\n\r\0\x0B\"");
                if ('' !== $dir) {
                    $candidates[] = rtrim($dir, '/\\').\DIRECTORY_SEPARATOR.'winpty.exe';
                }
            }
        }
        $exePath = trim((string) getenv('EXEPATH'));
        if ('' !== $exePath) {
            $candidates[] = rtrim($exePath, '/\\').'\usr\bin\winpty.exe';
        }
        $msysPrefix = trim((string) getenv('MSYSTEM_PREFIX'));
        if ('' !== $msysPrefix && preg_match('/^[A-Za-z]:[\\\\\/]/', $msysPrefix)) {
            $candidates[] = \dirname(rtrim($msysPrefix, '/\\')).'\usr\bin\winpty.exe';
        }
        $candidates[] = 'C:\Program Files\Git\usr\bin\winpty.exe';
        $candidates[] = 'C:\Program Files (x86)\Git\usr\bin\winpty.exe';

        foreach ($candidates as $candidate) {
            if (is_file($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /** @param list<string> $args */
    protected function shouldReexecForNativeTty(string $cmd, array $args): bool
    {
        if ('1' === trim((string) getenv('ZENDTOP_TUI_REEXEC')) || '1' === trim((string) getenv('ZENDTOP_NO_REEXEC'))) {
            return false;
        }
        if (ZendTopTerminalDriver::isAvailable()) {
            return false;
        }
        if (!$this->isInteractiveTty() && !$this->isMinttyCandidateEnv()) {
            return false;
        }

        return $this->commandWantsInteractiveTty($cmd, $args);
    }

    /** @param list<string> $args */
    protected function commandWantsInteractiveTty(string $cmd, array $args): bool
    {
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
                if ('--summary' === $a || '--json' === $a) {
                    $hasSummary = true;
                }
            }
            if ($hasSummary && self::runArgsHaveCommand($args)) {
                return false;
            }

            return true;
        }
        if ('request' === $cmd) {
            $hasPositional = false;
            $nonTty = false;
            for ($i = 0, $n = \count($args); $i < $n; $i++) {
                $a = $args[$i];
                if ('--' === $a) {
                    $hasPositional = $hasPositional || ($i + 1 < $n);
                    break;
                }
                if (\in_array($a, ['-h', '--help', '--summary', '--json'], true) || '--tab' === $a || str_starts_with($a, '--tab=')) {
                    $nonTty = true;
                }
                if (\in_array($a, ['-X', '--method', '-H', '--header', '-b', '--cookie', '-d', '--data', '-t', '--docroot', '--router', '--host', '--port', '-p', '--timeout', '-o', '--out', '--html', '--tab', '--sample-ms', '--internals'], true)) {
                    $i++;
                    continue;
                }
                if (!str_starts_with($a, '-')) {
                    $hasPositional = true;
                }
            }

            return $hasPositional && !$nonTty;
        }
        if (\in_array($cmd, ['serve', 'watch', 'view', 'diff'], true)) {
            foreach ($args as $a) {
                if (\in_array($a, ['-h', '--help', '--summary', '--markdown', '--md', '--json'], true)) {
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
    protected static function runArgsHaveCommand(array $args): bool
    {
        for ($i = 0, $n = \count($args); $i < $n; $i++) {
            $a = $args[$i];
            if ('--' === $a) {
                return $i + 1 < $n;
            }
            if (\in_array($a, ['-o', '--out', '--html', '--internals', '--app-log', '--sample-ms', '--tab'], true)) {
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

    protected function cmdInteractiveHome(): int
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

    protected function cmdInteractiveServe(): int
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

    protected function cmdInteractiveWatch(): int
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

    protected function promptInteractiveMultiProjectWatch(): int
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
    protected function pickInteractiveRunArgs(bool $askOutput = true): ?array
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

    public function pickInteractiveZtpFile(string $title, ?string $exclude = null): ?string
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
    public function pickInteractiveCheckPreset(array $files): ?array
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
            ['G', 'Fail on SQL full table scans', 'no_full_scans', true],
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
            'Space or A-G toggle · ↑/↓ move · Enter run · Esc cancel',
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

    protected static function looksLikePhpScript(string $path): bool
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
        return $this->extensions()->resolveExtensionPath();
    }

    public function ensureExtensionPath(): ?string
    {
        return $this->extensions()->ensureExtensionPath();
    }

    public static function parseSha256Sums(string $content, string $asset): ?string
    {
        return ExtensionManager::parseSha256Sums($content, $asset);
    }

    public static function verifyAssetChecksum(string $bytes, string $sumsContent, string $asset): bool
    {
        return ExtensionManager::verifyAssetChecksum($bytes, $sumsContent, $asset);
    }

    protected function extensions(): ExtensionManager
    {
        return $this->extensions ??= new ExtensionManager($this->rootDir);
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

    public static function saveProfileFile(string $src, string $dest): bool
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

    public function injectPhpFlags(array $cmd, ?string $extPath, ?bool $explain = null): array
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
        if (null !== $explain) {
            $flags[] = '-d';
            $flags[] = 'zendtop.explain='.($explain ? '1' : '0');
        }
        foreach (self::CAPTURE_SETTINGS as $setting) {
            $flags[] = '-d';
            $flags[] = $setting;
        }

        return self::prependPhpFlags($cmd, $flags);
    }

    /**
     * Prepares a temporary scan-dir INI and environment so both the parent command
     * and spawned PHP subprocesses inherit zendtop configuration.
     *
     * @param list<string>          $cmdTokens
     * @param array<string, string> $extraEnv
     * @return array{cmd: list<string>, env: array<string, string>}|null
     */
    public function prepareProcessCapture(
        array $cmdTokens,
        string $runDir,
        bool $preloaded,
        ?string $extPath,
        bool $enableExplain,
        bool $allInternals = false,
        string $internalsSpec = '',
        int $sampleMs = 0,
        bool $sampleOnly = false,
        array $extraEnv = [],
        bool $redisStreams = false,
    ): ?array {
        $iniDir = $runDir.\DIRECTORY_SEPARATOR.'ini';
        if (!@mkdir($iniDir, 0700, true)) {
            fwrite(\STDERR, "Cannot create temporary directory {$iniDir}.\n");

            return null;
        }

        $iniLines = [];
        if (!$preloaded && null !== $extPath) {
            $iniLines[] = self::iniSetting('extension', $extPath);
        }
        $iniLines[] = 'zendtop.output=""';
        $iniLines[] = self::iniSetting('zendtop.output_dir', $runDir);
        // Keep every process's capture until the merge completes.
        $iniLines[] = 'zendtop.max_files=0';
        $iniLines[] = 'zendtop.trigger=""';
        $iniLines[] = 'zendtop.explain='.($enableExplain ? '1' : '0');
        if ($redisStreams) {
            $iniLines[] = 'zendtop.redis_streams=1';
        }
        array_push($iniLines, ...self::CAPTURE_SETTINGS);
        if ($allInternals) {
            $iniLines[] = 'zendtop.all_internals=1';
        }
        if ('' !== $internalsSpec) {
            $iniLines[] = self::iniSetting('zendtop.internals', $internalsSpec);
        }
        if ($sampleMs > 0) {
            $iniLines[] = 'zendtop.sample_interval_ms='.$sampleMs;
        }
        if ($sampleOnly) {
            $iniLines[] = 'zendtop.sample_only=1';
        }
        $ini = implode("\n", $iniLines)."\n";
        if (\strlen($ini) !== @file_put_contents($iniDir.\DIRECTORY_SEPARATOR.'99-zendtop.ini', $ini)) {
            fwrite(\STDERR, "Cannot write temporary PHP configuration in {$iniDir}.\n");

            return null;
        }

        $usesNoIni = self::hasNoIniFlag($cmdTokens);
        $execCmd = $this->buildRunCommand(
            $cmdTokens,
            $usesNoIni ? $extPath : null,
            $usesNoIni ? $runDir : null,
            $usesNoIni && $allInternals,
            $usesNoIni ? $internalsSpec : '',
            $usesNoIni ? $sampleMs : 0,
            $usesNoIni && $sampleOnly,
            $usesNoIni ? $enableExplain : null,
            $usesNoIni && $redisStreams,
        );

        $env = getenv();
        unset($env['ZENDTOP_OUT'], $env['ZENDTOP_TRIGGER'], $env['ZENDTOP_INTERNALS'], $env['ZENDTOP_ALL_INTERNALS'], $env['ZENDTOP_SAMPLE_MS'], $env['ZENDTOP_SAMPLE_ONLY'], $env['ZENDTOP_EXPLAIN'], $env['ZENDTOP_REDIS_STREAMS']);
        $env['ZENDTOP_OUT_DIR'] = $runDir;
        $existingScan = getenv('PHP_INI_SCAN_DIR');
        foreach (array_keys($env) as $envKey) {
            if (0 === strcasecmp((string) $envKey, 'PHP_INI_SCAN_DIR')) {
                unset($env[$envKey]);
            }
        }
        if (false === $existingScan) {
            // Unset: leading PATH_SEPARATOR preserves PHP's compiled-in PHP_CONFIG_FILE_SCAN_DIR.
            $env['PHP_INI_SCAN_DIR'] = \PATH_SEPARATOR.$iniDir;
        } elseif ('' === $existingScan) {
            // Explicitly empty: scan only zendtop's temporary configuration.
            $env['PHP_INI_SCAN_DIR'] = $iniDir;
        } else {
            $env['PHP_INI_SCAN_DIR'] = $existingScan.\PATH_SEPARATOR.$iniDir;
        }
        if ($allInternals) {
            $env['ZENDTOP_ALL_INTERNALS'] = '1';
        }
        if ('' !== $internalsSpec) {
            $env['ZENDTOP_INTERNALS'] = self::sanitizeIniValue($internalsSpec);
        }
        if ($sampleMs > 0) {
            $env['ZENDTOP_SAMPLE_MS'] = (string) $sampleMs;
        }
        if ($sampleOnly) {
            $env['ZENDTOP_SAMPLE_ONLY'] = '1';
        }
        if ($enableExplain) {
            $env['ZENDTOP_EXPLAIN'] = '1';
        }
        if ($redisStreams) {
            $env['ZENDTOP_REDIS_STREAMS'] = '1';
        }
        foreach ($extraEnv as $k => $v) {
            $env[$k] = $v;
        }

        return ['cmd' => $execCmd, 'env' => $env];
    }

    /**
     * @param list<string> $cmd
     * @return list<string>
     */
    protected function buildRunCommand(
        array $cmd,
        ?string $extPath,
        ?string $outDir,
        bool $allInternals,
        string $internalsSpec = '',
        int $sampleMs = 0,
        bool $sampleOnly = false,
        ?bool $explain = null,
        bool $redisStreams = false,
    ): array {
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
            $flags[] = 'zendtop.max_files=0';
            $flags[] = '-d';
            $flags[] = 'zendtop.trigger=';
            if (null !== $explain) {
                $flags[] = '-d';
                $flags[] = 'zendtop.explain='.($explain ? '1' : '0');
            }
            foreach (self::CAPTURE_SETTINGS as $setting) {
                $flags[] = '-d';
                $flags[] = $setting;
            }
            if ($allInternals) {
                $flags[] = '-d';
                $flags[] = 'zendtop.all_internals=1';
            }
            if ('' !== $internalsSpec) {
                $flags[] = '-d';
                $flags[] = self::iniSetting('zendtop.internals', $internalsSpec);
            }
            if ($sampleMs > 0) {
                $flags[] = '-d';
                $flags[] = 'zendtop.sample_interval_ms='.$sampleMs;
            }
            if ($sampleOnly) {
                $flags[] = '-d';
                $flags[] = 'zendtop.sample_only=1';
            }
            if ($redisStreams) {
                $flags[] = '-d';
                $flags[] = 'zendtop.redis_streams=1';
            }
        }

        return self::prependPhpFlags($cmd, $flags);
    }

    public static function iniSetting(string $key, string $value): string
    {
        return $key.'="'.self::sanitizeIniValue($value).'"';
    }

    public static function sanitizeIni(string $value): string
    {
        return self::sanitizeIniValue($value);
    }

    protected static function sanitizeIniValue(string $value): string
    {
        return str_replace(['"', "\r", "\n", "\0"], '', $value);
    }

    /**
     * @param list<string> $cmd
     * @param list<string> $flags
     * @return list<string>
     */
    protected static function prependPhpFlags(array $cmd, array $flags): array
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
    public static function hasNoIniFlag(array $cmd): bool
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

    public static function removeDirRecursive(string $dir): void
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

    public function parseTabOption(string $name): int
    {
        return $this->parseTab($name);
    }

    protected function parseTab(string $name): int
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
    protected function timeCommand(array $cmd, array $env): array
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
