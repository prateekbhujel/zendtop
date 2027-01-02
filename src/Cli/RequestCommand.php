<?php

declare(strict_types=1);

namespace ZendTop\Cli;

use ZendTop\Profile\ProfileLoader;
use ZendTop\Tui\App;

/**
 * Profiles a single local HTTP route non-interactively using an ephemeral PHP built-in server.
 */
final class RequestCommand
{
    /** @param list<string> $args */
    public static function run(Application $app, array $args): int
    {
        $method = null;
        $headers = [];
        $cookies = [];
        $body = null;
        $host = '127.0.0.1';
        $port = 0;
        $docroot = null;
        $router = null;
        $timeout = 30.0;
        $outPath = null;
        $htmlPath = null;
        $summaryOnly = false;
        $jsonOutput = false;
        $appOnly = false;
        $initialTab = null;
        $initialTabRaw = null;
        $allInternals = false;
        $extraInternals = [];
        $sampleMs = 0;
        $sampleOnly = false;
        $noExplain = false;
        $redisStreams = false;
        $positionals = [];

        $usage = <<<'TEXT'
Usage:
  zendtop request [options] <path-or-url> [router.php]

Examples:
  zendtop request /orders
  zendtop request --summary -o route.ztp /orders examples/demo_web.php
  zendtop request -X POST -H "Accept: application/json" -b "sid=abc" -d '{"ok":1}' /api/orders

Options:
  -X, --method=METHOD          HTTP method (default GET, or POST when --data is set)
  -H, --header="Name: Value"   Request header (repeatable)
  -b, --cookie="k=v; ..."      Cookie header value (repeatable)
  -d, --data=BODY              Request body
  -t, --docroot=DIR            Document root (default: public/ if present, else cwd)
  --router=FILE                Custom PHP router script
  --host=127.0.0.1             Bind address for the ephemeral server
  --port=PORT                  Bind port (default: auto-selected free port)
  --timeout=30                 HTTP request timeout in seconds
  -o, --out=FILE               Save captured profile to FILE
  --html=FILE                  Export standalone HTML report
  --summary                    Print compact plain-text summary
  --json                       Print structured JSON output
  --tab=overview|flame|sql     Print non-TTY view for a tab (or open that tab in TUI)
  --app-only                   Hide vendor/ library functions in summary/flame output
  --lines                      Enable 1ms/2ms line-level sampling
  --sample-ms=N                Line sampling interval in ms (1-1000)
  --sample-only                Sample-only mode without per-call observer hooks
  --no-explain                 Disable automatic SQL EXPLAIN
  --redis-streams              Enable Redis Streams consumer group profiling
  --internals=fn*              Trace specific internal PHP functions
  --all-internals              Trace all internal PHP functions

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
                $positionals[] = $a;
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
            if ('--summary' === $a) {
                $summaryOnly = true;
                continue;
            }
            if ('--json' === $a) {
                $jsonOutput = true;
                continue;
            }
            if ('--app-only' === $a) {
                $appOnly = true;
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

            $flag = str_contains($a, '=') ? substr($a, 0, strpos($a, '=')) : $a;
            if ('-X' === $flag || '--method' === $flag) {
                $raw = $nextValue($args, $i, $flag);
                if (null === $raw) {
                    return 2;
                }
                $upper = strtoupper(trim($raw));
                if (1 !== preg_match('/^[A-Z]+$/', $upper)) {
                    fwrite(\STDERR, "Invalid HTTP method: {$raw}\n");

                    return 2;
                }
                $method = $upper;
                continue;
            }
            if ('-H' === $flag || '--header' === $flag) {
                $raw = $nextValue($args, $i, $flag);
                if (null === $raw) {
                    return 2;
                }
                $parsed = self::parseHeaderLine($raw);
                if (null === $parsed) {
                    fwrite(\STDERR, "Invalid header (expected \"Name: Value\" without CR/LF): {$raw}\n");

                    return 2;
                }
                $headers[] = $parsed;
                continue;
            }
            if ('-b' === $flag || '--cookie' === $flag) {
                $raw = $nextValue($args, $i, $flag);
                if (null === $raw) {
                    return 2;
                }
                if ('' === trim($raw) || str_contains($raw, "\r") || str_contains($raw, "\n")) {
                    fwrite(\STDERR, "Invalid cookie header value.\n");

                    return 2;
                }
                $cookies[] = trim($raw);
                continue;
            }
            if ('-d' === $flag || '--data' === $flag) {
                $raw = $nextValue($args, $i, $flag);
                if (null === $raw) {
                    return 2;
                }
                $body = $raw;
                continue;
            }
            if ('-t' === $flag || '--docroot' === $flag) {
                $raw = $nextValue($args, $i, $flag);
                if (null === $raw) {
                    return 2;
                }
                $docroot = $raw;
                continue;
            }
            if ('--router' === $flag) {
                $raw = $nextValue($args, $i, $flag);
                if (null === $raw) {
                    return 2;
                }
                $router = $raw;
                continue;
            }
            if ('--host' === $flag) {
                $raw = $nextValue($args, $i, $flag);
                if (null === $raw) {
                    return 2;
                }
                $host = trim($raw);
                if ('' === $host || preg_match('/[\s\r\n]/', $host)) {
                    fwrite(\STDERR, "Invalid --host value: {$raw}\n");

                    return 2;
                }
                continue;
            }
            if ('--port' === $flag || '-p' === $flag) {
                $raw = $nextValue($args, $i, $flag);
                if (null === $raw) {
                    return 2;
                }
                if (1 !== preg_match('/^\d+$/D', trim($raw))) {
                    fwrite(\STDERR, "Invalid --port value: {$raw}\n");

                    return 2;
                }
                $p = (int) trim($raw);
                if ($p < 1 || $p > 65535) {
                    fwrite(\STDERR, "Invalid --port value: {$raw} (expected 1-65535)\n");

                    return 2;
                }
                $port = $p;
                continue;
            }
            if ('--timeout' === $flag) {
                $raw = $nextValue($args, $i, $flag);
                if (null === $raw) {
                    return 2;
                }
                if (!is_numeric(trim($raw)) || (float) trim($raw) <= 0.0) {
                    fwrite(\STDERR, "Invalid --timeout value: {$raw}\n");

                    return 2;
                }
                $timeout = (float) trim($raw);
                continue;
            }
            if ('-o' === $flag || '--out' === $flag) {
                $raw = $nextValue($args, $i, $flag);
                if (null === $raw) {
                    return 2;
                }
                $outPath = $raw;
                continue;
            }
            if ('--html' === $flag) {
                $raw = $nextValue($args, $i, $flag);
                if (null === $raw) {
                    return 2;
                }
                $htmlPath = $raw;
                continue;
            }
            if ('--tab' === $flag) {
                $raw = $nextValue($args, $i, $flag);
                if (null === $raw) {
                    return 2;
                }
                $initialTabRaw = $raw;
                continue;
            }
            if ('--sample-ms' === $flag) {
                $raw = $nextValue($args, $i, $flag);
                if (null === $raw) {
                    return 2;
                }
                $sampleMs = max(1, min(1000, (int) $raw));
                continue;
            }
            if ('--internals' === $flag) {
                $raw = $nextValue($args, $i, $flag);
                if (null === $raw) {
                    return 2;
                }
                if ('' !== $raw) {
                    $extraInternals[] = $raw;
                }
                continue;
            }
            if (str_starts_with($a, '-')) {
                fwrite(\STDERR, "Unknown option: {$a}\n{$usage}");

                return 2;
            }
            $positionals[] = $a;
        }

        if (0 === \count($positionals) || \count($positionals) > 2) {
            fwrite(\STDERR, $usage);

            return 2;
        }

        $targetRaw = $positionals[0];
        if (isset($positionals[1])) {
            if (null !== $router) {
                fwrite(\STDERR, "Specify a router once (either --router=FILE or positional [router.php]).\n");

                return 2;
            }
            $router = $positionals[1];
        }

        $parsedTarget = self::parseTarget($targetRaw);
        if (null === $parsedTarget) {
            fwrite(\STDERR, "Invalid target path or URL: {$targetRaw} (expected /path or http://host/path)\n");

            return 2;
        }
        $requestPath = $parsedTarget['path'];
        $urlHostHeader = $parsedTarget['host'];

        if (null !== $initialTabRaw) {
            $parsedTab = $app->parseTabOption($initialTabRaw);
            if ($parsedTab < 0) {
                fwrite(\STDERR, "Unknown --tab value: {$initialTabRaw} (expected overview, flame, or sql)\n");

                return 2;
            }
            $initialTab = $parsedTab;
        }

        $method ??= (null !== $body ? 'POST' : 'GET');

        $cwd = getcwd() ?: '.';
        if (null === $docroot) {
            $docroot = is_dir($cwd.'/public') ? $cwd.'/public' : $cwd;
        }
        if (!is_dir($docroot)) {
            fwrite(\STDERR, "Document root \"{$docroot}\" does not exist.\n");

            return 2;
        }
        if (null !== $router && !is_file($router)) {
            fwrite(\STDERR, "Router script \"{$router}\" does not exist.\n");

            return 2;
        }

        $preloaded = $app->isPreloadedGlobally();
        $extPath = $preloaded ? null : $app->ensureExtensionPath();
        if (!$preloaded && null === $extPath) {
            fwrite(\STDERR, "zendtop extension not found and could not be downloaded or built. Run `zendtop build`.\n");

            return 1;
        }

        $connectHost = ('0.0.0.0' === $host || '::' === $host || '[::]' === $host) ? '127.0.0.1' : trim($host, '[]');
        if (0 === $port) {
            $port = self::allocateFreePort($connectHost);
            if (null === $port) {
                fwrite(\STDERR, "Failed to allocate a free local TCP port on {$connectHost}.\n");

                return 1;
            }
        }

        $watchDir = sys_get_temp_dir().'/zendtop-req-'.getmypid().'-'.bin2hex(random_bytes(3));
        if (!@mkdir($watchDir, 0700, true)) {
            fwrite(\STDERR, "Cannot create temporary directory {$watchDir}.\n");

            return 1;
        }

        $proc = null;
        try {
            if (null === $router && is_file($docroot.'/index.php')) {
                $tempRouter = $watchDir.'/.router.php';
                $code = Application::buildServeRouterCode($docroot, $docroot.'/index.php');
                if (\strlen($code) !== @file_put_contents($tempRouter, $code)) {
                    fwrite(\STDERR, "Cannot write temporary router {$tempRouter}.\n");

                    return 1;
                }
                $router = $tempRouter;
            }

            $enableExplain = !$sampleOnly && !$noExplain && '0' !== trim((string) getenv('ZENDTOP_EXPLAIN'));
            $enableRedisStreams = $redisStreams || '1' === trim((string) getenv('ZENDTOP_REDIS_STREAMS'));
            $internalsSpec = implode(',', $extraInternals);
            $bindAddr = str_contains($host, ':') && !str_starts_with($host, '[') ? "[{$host}]:{$port}" : "{$host}:{$port}";

            $serverCmd = [PHP_BINARY];
            if (null !== $extPath) {
                $serverCmd[] = '-d';
                $serverCmd[] = Application::iniSetting('extension', $extPath);
            }
            $serverCmd[] = '-d';
            $serverCmd[] = 'zendtop.output=';
            $serverCmd[] = '-d';
            $serverCmd[] = Application::iniSetting('zendtop.output_dir', $watchDir);
            $serverCmd[] = '-d';
            $serverCmd[] = 'zendtop.max_files=0';
            $serverCmd[] = '-d';
            $serverCmd[] = 'zendtop.trigger=';
            $serverCmd[] = '-d';
            $serverCmd[] = 'zendtop.explain='.($enableExplain ? '1' : '0');
            if ($enableRedisStreams) {
                $serverCmd[] = '-d';
                $serverCmd[] = 'zendtop.redis_streams=1';
            }
            foreach (Application::CAPTURE_SETTINGS as $setting) {
                $serverCmd[] = '-d';
                $serverCmd[] = $setting;
            }
            if ($allInternals) {
                $serverCmd[] = '-d';
                $serverCmd[] = 'zendtop.all_internals=1';
            }
            if ('' !== $internalsSpec) {
                $serverCmd[] = '-d';
                $serverCmd[] = Application::iniSetting('zendtop.internals', $internalsSpec);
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
            $serverCmd[] = $bindAddr;
            $serverCmd[] = '-t';
            $serverCmd[] = $docroot;
            if (null !== $router) {
                $serverCmd[] = $router;
            }

            $env = getenv();
            unset($env['ZENDTOP_OUT'], $env['ZENDTOP_TRIGGER'], $env['ZENDTOP_INTERNALS'], $env['ZENDTOP_ALL_INTERNALS'], $env['ZENDTOP_SAMPLE_MS'], $env['ZENDTOP_SAMPLE_ONLY'], $env['ZENDTOP_EXPLAIN'], $env['ZENDTOP_REDIS_STREAMS'], $env['PHP_CLI_SERVER_WORKERS']);
            $env['ZENDTOP_OUT_DIR'] = $watchDir;
            if ($allInternals) {
                $env['ZENDTOP_ALL_INTERNALS'] = '1';
            }
            if ('' !== $internalsSpec) {
                $env['ZENDTOP_INTERNALS'] = Application::sanitizeIni($internalsSpec);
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
                fwrite(\STDERR, "Failed to start PHP server on {$bindAddr}.\n");

                return 1;
            }

            $bound = false;
            $deadline = microtime(true) + 5.0;
            while (microtime(true) < $deadline) {
                $status = proc_get_status($proc);
                if (!$status['running']) {
                    $log = is_file($errLog) ? trim((string) file_get_contents($errLog)) : '';
                    fwrite(\STDERR, "PHP server failed to start on {$bindAddr}.\n");
                    if ('' !== $log) {
                        fwrite(\STDERR, $log."\n");
                    }

                    return 1;
                }
                if (is_file($errLog) && str_contains((string) file_get_contents($errLog), 'Development Server (')) {
                    $bound = true;
                    break;
                }
                usleep(25_000);
            }
            if (!$bound) {
                fwrite(\STDERR, "Timed out waiting for PHP server to start on {$bindAddr}.\n");

                return 1;
            }

            $defaultHostHeader = $urlHostHeader ?? (str_contains($connectHost, ':') ? "[{$connectHost}]:{$port}" : "{$connectHost}:{$port}");
            $t0 = hrtime(true);
            $httpResult = self::sendHttpRequest(
                $connectHost,
                $port,
                $method,
                $requestPath,
                $defaultHostHeader,
                $headers,
                $cookies,
                $body,
                $timeout,
            );
            $reqWallNs = max(0, hrtime(true) - $t0);

            if (null !== $httpResult['error']) {
                fwrite(\STDERR, 'zendtop request: '.$httpResult['error']."\n");

                return 1;
            }

            $captured = [];
            $waitDeadline = microtime(true) + 1.5;
            while (microtime(true) < $waitDeadline) {
                $captured = glob($watchDir.\DIRECTORY_SEPARATOR.'*.ztp') ?: [];
                if ([] !== $captured) {
                    break;
                }
                usleep(15_000);
            }

            self::stopServer($proc);
            $proc = null;

            $captured = glob($watchDir.\DIRECTORY_SEPARATOR.'*.ztp') ?: [];
            sort($captured);

            if ([] === $captured) {
                $statusNote = $httpResult['status'] > 0 ? " (HTTP {$httpResult['status']})" : '';
                fwrite(\STDERR, "No profile was captured for {$method} {$requestPath}{$statusNote}. Static files are not profiled; verify the route path or pass --router.\n");

                return 1;
            }

            $tempOut = null === $outPath;
            $targetPath = $tempOut ? ($watchDir.\DIRECTORY_SEPARATOR.'merged.ztp') : $outPath;

            if (1 === \count($captured)) {
                $loadPath = $captured[0];
                if (!$tempOut) {
                    if (!Application::saveProfileFile($captured[0], $targetPath)) {
                        fwrite(\STDERR, "Could not save profile to {$targetPath}.\n");

                        return 1;
                    }
                    $loadPath = $targetPath;
                }
            } else {
                $mergedCount = ProfileLoader::mergeFilesToFile($captured, $targetPath, $reqWallNs);
                if (0 === $mergedCount) {
                    fwrite(\STDERR, "Could not merge captured profiles into {$targetPath}.\n");

                    return 1;
                }
                $loadPath = $targetPath;
            }

            $profile = ProfileLoader::loadFile($loadPath);
            $exitCode = 0;

            if (null !== $htmlPath && !Application::writeHtml($profile, $htmlPath, $jsonOutput)) {
                $exitCode = 1;
            }

            $savedForDisplay = $tempOut ? null : $targetPath;
            if ($jsonOutput) {
                fwrite(\STDOUT, json_encode(
                    SummaryPrinter::toJsonArray($profile, $savedForDisplay, $appOnly),
                    \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR,
                )."\n");
            } elseif ($summaryOnly || null !== $initialTab || !stream_isatty(\STDOUT) || !stream_isatty(\STDIN)) {
                $app->printNonTtyView($profile, $savedForDisplay, $initialTab, $appOnly);
            } else {
                $tui = new App($app->createDriver());
                $tui->run($profile, null, $initialTab);
            }

            return $exitCode;
        } finally {
            if (\is_resource($proc)) {
                self::stopServer($proc);
            }
            Application::removeDirRecursive($watchDir);
        }
    }

    /**
     * @return array{path: string, host: ?string}|null
     */
    public static function parseTarget(string $raw): ?array
    {
        $trimmed = trim($raw);
        if ('' === $trimmed || preg_match('/[\r\n\s]/', $trimmed)) {
            return null;
        }
        if (preg_match('#^([a-z][a-z0-9+.-]*)://#i', $trimmed, $sm)) {
            if ('http' !== strtolower($sm[1])) {
                return null;
            }
            $parts = parse_url($trimmed);
            if (!\is_array($parts) || empty($parts['host'])) {
                return null;
            }
            $path = $parts['path'] ?? '/';
            if ('' === $path || '/' !== $path[0]) {
                $path = '/'.$path;
            }
            if (isset($parts['query']) && '' !== $parts['query']) {
                $path .= '?'.$parts['query'];
            }
            $host = $parts['host'];
            if (isset($parts['port'])) {
                $host .= ':'.$parts['port'];
            }

            return ['path' => $path, 'host' => $host];
        }

        $path = '/' === $trimmed[0] ? $trimmed : '/'.$trimmed;

        return ['path' => $path, 'host' => null];
    }

    /**
     * @return array{0: string, 1: string}|null
     */
    public static function parseHeaderLine(string $raw): ?array
    {
        if (str_contains($raw, "\r") || str_contains($raw, "\n")) {
            return null;
        }
        $pos = strpos($raw, ':');
        if (false === $pos) {
            return null;
        }
        $name = trim(substr($raw, 0, $pos));
        $value = trim(substr($raw, $pos + 1));
        if ('' === $name || 1 !== preg_match('/^[A-Za-z0-9!#$%&\'*+.^_`|~-]+$/', $name)) {
            return null;
        }

        return [$name, $value];
    }

    private static function allocateFreePort(string $connectHost): ?int
    {
        $target = str_contains($connectHost, ':') ? "tcp://[{$connectHost}]:0" : "tcp://{$connectHost}:0";
        $sock = @stream_socket_server($target, $errno, $errstr);
        if (!\is_resource($sock)) {
            return null;
        }
        $name = stream_socket_get_name($sock, false);
        fclose($sock);
        if (!\is_string($name)) {
            return null;
        }
        $pos = strrpos($name, ':');
        if (false === $pos) {
            return null;
        }
        $port = (int) substr($name, $pos + 1);

        return $port > 0 ? $port : null;
    }

    /**
     * @param list<array{0: string, 1: string}> $headers
     * @param list<string>                      $cookies
     * @return array{status: int, error: ?string}
     */
    private static function sendHttpRequest(
        string $connectHost,
        int $port,
        string $method,
        string $path,
        string $defaultHostHeader,
        array $headers,
        array $cookies,
        ?string $body,
        float $timeout,
    ): array {
        $addr = str_contains($connectHost, ':') ? "tcp://[{$connectHost}]:{$port}" : "tcp://{$connectHost}:{$port}";
        $sock = @stream_socket_client($addr, $errno, $errstr, min(5.0, $timeout));
        if (!\is_resource($sock)) {
            return ['status' => 0, 'error' => "Could not connect to {$addr}: {$errstr} ({$errno})"];
        }

        try {
            $deadline = microtime(true) + $timeout;
            $applyRemainingTimeout = static function ($stream) use ($deadline): bool {
                $remaining = $deadline - microtime(true);
                if ($remaining <= 0.0) {
                    return false;
                }
                $sec = (int) floor($remaining);
                $usec = (int) round(($remaining - $sec) * 1_000_000);
                if ($usec >= 1_000_000) {
                    ++$sec;
                    $usec = 0;
                } elseif ($sec <= 0 && $usec <= 0) {
                    $usec = 1;
                }
                stream_set_timeout($stream, $sec, $usec);

                return true;
            };

            $hasHost = false;
            $hasConnection = false;
            $hasContentLength = false;
            $hasContentType = false;
            $cookieParts = $cookies;
            $finalHeaders = [];

            foreach ($headers as [$name, $value]) {
                $lower = strtolower($name);
                if ('host' === $lower) {
                    $hasHost = true;
                } elseif ('connection' === $lower) {
                    $hasConnection = true;
                } elseif ('content-length' === $lower) {
                    $hasContentLength = true;
                } elseif ('content-type' === $lower) {
                    $hasContentType = true;
                } elseif ('cookie' === $lower) {
                    if ('' !== $value) {
                        $cookieParts[] = $value;
                    }
                    continue;
                }
                $finalHeaders[] = "{$name}: {$value}";
            }

            $lines = ["{$method} {$path} HTTP/1.1"];
            if (!$hasHost) {
                $lines[] = "Host: {$defaultHostHeader}";
            }
            if (!$hasConnection) {
                $lines[] = 'Connection: close';
            }
            if ([] !== $cookieParts) {
                $lines[] = 'Cookie: '.implode('; ', $cookieParts);
            }
            $payload = $body ?? '';
            if (null !== $body) {
                if (!$hasContentType) {
                    $lines[] = 'Content-Type: application/x-www-form-urlencoded';
                }
                if (!$hasContentLength) {
                    $lines[] = 'Content-Length: '.\strlen($payload);
                }
            } elseif (\in_array($method, ['POST', 'PUT', 'PATCH'], true) && !$hasContentLength) {
                $lines[] = 'Content-Length: 0';
            }
            foreach ($finalHeaders as $line) {
                $lines[] = $line;
            }

            $rawReq = implode("\r\n", $lines)."\r\n\r\n".$payload;
            $written = 0;
            $total = \strlen($rawReq);
            while ($written < $total) {
                if (!$applyRemainingTimeout($sock)) {
                    return ['status' => 0, 'error' => "HTTP request {$method} {$path} timed out after {$timeout}s."];
                }
                $n = @fwrite($sock, substr($rawReq, $written));
                if (false === $n || 0 === $n) {
                    $meta = stream_get_meta_data($sock);
                    if (!empty($meta['timed_out']) || microtime(true) >= $deadline) {
                        return ['status' => 0, 'error' => "HTTP request {$method} {$path} timed out after {$timeout}s."];
                    }

                    return ['status' => 0, 'error' => "Failed writing HTTP request for {$method} {$path}."];
                }
                $written += $n;
            }

            $headBuf = '';
            $receivedAny = false;
            while (!feof($sock)) {
                if (!$applyRemainingTimeout($sock)) {
                    return ['status' => 0, 'error' => "HTTP request {$method} {$path} timed out after {$timeout}s."];
                }
                $chunk = @fread($sock, 8192);
                if (false === $chunk || '' === $chunk) {
                    $meta = stream_get_meta_data($sock);
                    if (!empty($meta['timed_out']) || microtime(true) >= $deadline) {
                        return ['status' => 0, 'error' => "HTTP request {$method} {$path} timed out after {$timeout}s."];
                    }
                    if (false === $chunk) {
                        if (!$receivedAny) {
                            return ['status' => 0, 'error' => "HTTP request {$method} {$path} failed while reading response."];
                        }
                        break;
                    }
                    continue;
                }
                $receivedAny = true;
                if (\strlen($headBuf) < 4096) {
                    $headBuf .= substr($chunk, 0, 4096 - \strlen($headBuf));
                }
            }

            if (!$receivedAny) {
                if (microtime(true) >= $deadline) {
                    return ['status' => 0, 'error' => "HTTP request {$method} {$path} timed out after {$timeout}s."];
                }

                return ['status' => 0, 'error' => "HTTP request {$method} {$path} closed without a response."];
            }

            $status = 0;
            if (1 === preg_match('#^HTTP/\d+\.\d+\s+(\d{3})\b#', $headBuf, $m)) {
                $status = (int) $m[1];
            }

            return ['status' => $status, 'error' => null];
        } finally {
            fclose($sock);
        }
    }

    /** @param resource $proc */
    private static function stopServer($proc): void
    {
        Application::stopServerProcess($proc);
    }
}
