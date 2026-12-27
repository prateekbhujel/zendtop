<?php

declare(strict_types=1);

namespace ZendTop\Web;

use ZendTop\Export\HtmlFlamegraphExporter;
use ZendTop\Format;

/**
 * Pure-PHP, read-only, loopback-only HTTP/1.1 server for the optional local zendtop browser view.
 * Serves sanitized view models for known opaque capture IDs only.
 */
final class WebUiServer
{
    private const MAX_HEADER_BYTES = 8192;
    private const MAX_BODY_BYTES = 4096;

    private int $boundPort = 0;

    /** @var resource|null */
    private mixed $serverSocket = null;

    private bool $stopped = false;
    private readonly string $targetLabel;

    public function __construct(
        private readonly CaptureStore $store,
        private readonly string $modeTitle,
        string $targetLabel,
        private readonly ?string $appUrl = null,
    ) {
        $this->targetLabel = Format::sanitizeText('watch' === $modeTitle
            ? basename(str_replace('\\', '/', $targetLabel))
            : $targetLabel);
    }

    public function setBoundPort(int $port): void
    {
        $this->boundPort = $port;
    }

    public function boundPort(): int
    {
        return $this->boundPort;
    }

    public function url(): string
    {
        return 'http://127.0.0.1:'.$this->boundPort;
    }

    /**
     * Binds strictly to 127.0.0.1. If $preferredPort is 0, lets the OS pick a free port.
     */
    public function listen(int $preferredPort = 0): int
    {
        $errno = 0;
        $errstr = '';
        $socket = @stream_socket_server(
            "tcp://127.0.0.1:{$preferredPort}",
            $errno,
            $errstr,
            \STREAM_SERVER_BIND | \STREAM_SERVER_LISTEN,
        );
        if (!\is_resource($socket)) {
            throw new \RuntimeException("Unable to bind zendtop web UI on 127.0.0.1:{$preferredPort}: {$errstr}");
        }

        stream_set_blocking($socket, false);
        $name = stream_socket_get_name($socket, false);
        $port = \is_string($name) ? (int) parse_url('tcp://'.$name, \PHP_URL_PORT) : $preferredPort;
        if ($port <= 0) {
            fclose($socket);
            throw new \RuntimeException('Failed to resolve bound loopback port for zendtop web UI.');
        }

        $this->serverSocket = $socket;
        $this->boundPort = $port;

        return $port;
    }

    /**
     * Runs the loopback accept loop until SIGINT, SIGTERM, stop(), or parent stdin pipe EOF (POSIX).
     */
    public function run(bool $watchStdinEof = false, ?callable $onReady = null): void
    {
        if (!\is_resource($this->serverSocket)) {
            throw new \RuntimeException('WebUiServer::listen() must be called before run().');
        }

        $signalsInstalled = false;
        $winCtrlHandler = null;
        if (\function_exists('pcntl_signal') && \function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
            $onSig = function (): void {
                $this->stopped = true;
            };
            pcntl_signal(\SIGINT, $onSig);
            pcntl_signal(\SIGTERM, $onSig);
            $signalsInstalled = true;
        } elseif ('Windows' === \PHP_OS_FAMILY && \function_exists('sapi_windows_set_ctrl_handler')) {
            $winCtrlHandler = function (): void {
                $this->stopped = true;
            };
            @sapi_windows_set_ctrl_handler($winCtrlHandler, true);
        }

        $stdinWatch = null;
        if ($watchStdinEof && 'Windows' !== \PHP_OS_FAMILY && \defined('STDIN') && \is_resource(\STDIN)) {
            @stream_set_blocking(\STDIN, false);
            $stdinWatch = \STDIN;
        }

        if (null !== $onReady) {
            $onReady($this->url());
        }

        try {
            while (!$this->stopped && \is_resource($this->serverSocket)) {
                $read = [$this->serverSocket];
                if (null !== $stdinWatch) {
                    $read[] = $stdinWatch;
                }
                $write = null;
                $except = null;
                $changed = @stream_select($read, $write, $except, 0, 100_000);
                if (false === $changed) {
                    if ($this->stopped) {
                        break;
                    }
                    continue;
                }
                if (0 === $changed) {
                    continue;
                }

                foreach ($read as $sock) {
                    if (null !== $stdinWatch && $sock === $stdinWatch) {
                        $chunk = @fread($stdinWatch, 64);
                        if (false === $chunk || ('' === $chunk && feof($stdinWatch))) {
                            $this->stopped = true;
                            break 2;
                        }
                        continue;
                    }

                    $client = @stream_socket_accept($this->serverSocket, 0.0);
                    if (!\is_resource($client)) {
                        continue;
                    }
                    $this->serveClient($client);
                }
            }
        } finally {
            if ($signalsInstalled) {
                pcntl_signal(\SIGINT, \SIG_DFL);
                pcntl_signal(\SIGTERM, \SIG_DFL);
            }
            if (null !== $winCtrlHandler && \function_exists('sapi_windows_set_ctrl_handler')) {
                @sapi_windows_set_ctrl_handler($winCtrlHandler, false);
            }
            $this->close();
        }
    }

    public function stop(): void
    {
        $this->stopped = true;
    }

    public function close(): void
    {
        if (\is_resource($this->serverSocket)) {
            @fclose($this->serverSocket);
        }
        $this->serverSocket = null;
    }

    /**
     * Pure request dispatcher for both live sockets and direct unit tests.
     *
     * @param array<string, string> $headers Lowercase header names -> values
     * @return array{status: int, reason: string, contentType: string, body: string, allow?: string, nonce?: string}
     */
    public function handleHttpRequest(string $method, string $rawTarget, array $headers, string $body = ''): array
    {
        $method = strtoupper($method);
        if (!$this->isAllowedHost($headers['host'] ?? null)) {
            return $this->jsonError(403, 'Forbidden', 'Invalid Host header.');
        }

        if (!str_starts_with($rawTarget, '/') || str_starts_with($rawTarget, '//')
            || str_contains($rawTarget, '\\') || preg_match('/[\x00-\x20\x7f#]/', $rawTarget)) {
            return $this->jsonError(400, 'Bad Request', 'Invalid request target.');
        }

        $parsed = parse_url($rawTarget);
        if (!\is_array($parsed) || !isset($parsed['path'])) {
            return $this->jsonError(400, 'Bad Request', 'Malformed URL.');
        }
        $path = $parsed['path'];
        $rawQuery = (string) ($parsed['query'] ?? '');
        $query = [];
        if ('' !== $rawQuery) {
            parse_str($rawQuery, $query);
        }

        if ('POST' === $method && \strlen($body) > self::MAX_BODY_BYTES) {
            return $this->jsonError(413, 'Payload Too Large', 'Request body too large.');
        }
        if ('POST' === $method || str_starts_with($path, '/api/')) {
            $origin = strtolower($headers['origin'] ?? '');
            $site = strtolower($headers['sec-fetch-site'] ?? 'same-origin');
            if ((isset($headers['origin']) || 'POST' === $method) && $origin !== 'http://'.strtolower($headers['host'])) {
                return $this->jsonError(403, 'Forbidden', 'Origin does not match this viewer.');
            }
            if ('same-origin' !== $site && ('none' !== $site || 'POST' === $method)) {
                return $this->jsonError(403, 'Forbidden', 'Cross-origin request rejected.');
            }
        }

        if ('POST' === $method) {
            if (($headers['x-zendtop-ui'] ?? '') !== '1') {
                return $this->jsonError(403, 'Forbidden', 'Missing required UI header.');
            }
        } elseif ('GET' !== $method && 'HEAD' !== $method) {
            return [
                'status' => 405,
                'reason' => 'Method Not Allowed',
                'contentType' => 'application/json; charset=utf-8',
                'body' => '{"error":"Method not allowed."}',
                'allow' => 'GET, HEAD, POST',
            ];
        }

        if (('GET' === $method || 'HEAD' === $method) && ('/' === $path || '/index.html' === $path)) {
            $nonce = base64_encode(random_bytes(18));
            $html = WebUiPage::render($this->modeTitle, $this->targetLabel, $this->appUrl, $nonce);

            return [
                'status' => 200,
                'reason' => 'OK',
                'contentType' => 'text/html; charset=utf-8',
                'nonce' => $nonce,
                'body' => 'HEAD' === $method ? '' : $html,
            ];
        }

        if (('GET' === $method || 'HEAD' === $method) && '/api/health' === $path) {
            return $this->jsonOk(['status' => 'ok', 'mode' => $this->modeTitle], 'HEAD' === $method);
        }

        if (('GET' === $method || 'HEAD' === $method) && '/api/requests' === $path) {
            $app = isset($query['app']) && \is_string($query['app']) ? Format::sanitizeText($query['app']) : null;
            $list = $this->store->listRequests($app);

            return $this->jsonOk([
                'mode' => $this->modeTitle,
                'target' => $this->targetLabel,
                'appUrl' => $this->appUrl,
                'apps' => $list['apps'],
                'total' => $list['total'],
                'requests' => $list['requests'],
            ], 'HEAD' === $method);
        }

        if (('GET' === $method || 'HEAD' === $method) && str_starts_with($path, '/api/capture/')) {
            $id = substr($path, \strlen('/api/capture/'));
            if (!CaptureStore::isValidOpaqueId($id)) {
                return $this->jsonError(404, 'Not Found', 'Unknown capture ID.');
            }
            $loaded = $this->store->loadCapture($id);
            if (null === $loaded) {
                return $this->jsonError(404, 'Not Found', 'Capture is not available.');
            }

            return $this->jsonOk([
                'capture' => self::captureSummary($loaded),
                'report' => HtmlFlamegraphExporter::buildViewModel($loaded['profile']),
            ], 'HEAD' === $method);
        }

        if (('GET' === $method || 'HEAD' === $method) && str_starts_with($path, '/api/pin/')) {
            $pinId = substr($path, \strlen('/api/pin/'));
            if (!CaptureStore::isValidOpaqueId($pinId)) {
                return $this->jsonError(404, 'Not Found', 'Unknown baseline ID.');
            }
            $pin = $this->store->getPin($pinId);
            if (null === $pin) {
                return $this->jsonError(404, 'Not Found', 'Pinned baseline not found.');
            }

            return $this->jsonOk([
                'pinId' => $pin['pinId'],
                'capture' => self::captureSummary($pin),
                'report' => HtmlFlamegraphExporter::buildViewModel($pin['profile']),
            ], 'HEAD' === $method);
        }

        if (('GET' === $method || 'HEAD' === $method) && '/api/compare' === $path) {
            $pinId = isset($query['pin']) && \is_string($query['pin']) ? $query['pin'] : '';
            $targetId = isset($query['target']) && \is_string($query['target']) ? $query['target'] : '';
            if (!CaptureStore::isValidOpaqueId($pinId) || !CaptureStore::isValidOpaqueId($targetId)) {
                return $this->jsonError(404, 'Not Found', 'Unknown baseline or target ID.');
            }
            $cmp = $this->store->compare($pinId, $targetId);
            if (null === $cmp) {
                return $this->jsonError(404, 'Not Found', 'Pinned baseline or target capture is not available.');
            }

            return $this->jsonOk([
                'pinId' => $cmp['pin']['pinId'],
                'baseline' => self::captureSummary($cmp['pin']),
                'target' => ['id' => $targetId, 'seq' => $cmp['targetSeq']] + $cmp['targetEntry'],
                'report' => HtmlFlamegraphExporter::buildViewModel($cmp['targetProfile'], $cmp['diff']),
            ], 'HEAD' === $method);
        }

        if ('POST' === $method && '/api/pin' === $path) {
            $data = json_decode($body, true);
            $id = \is_array($data) && isset($data['id']) && \is_string($data['id']) ? $data['id'] : '';
            if (!CaptureStore::isValidOpaqueId($id)) {
                return $this->jsonError(400, 'Bad Request', 'Valid capture id is required.');
            }
            $pin = $this->store->pin($id);
            if (null === $pin) {
                return $this->jsonError(404, 'Not Found', 'Capture is not available to pin.');
            }

            return $this->jsonOk([
                'pinId' => $pin['pinId'],
                'baseline' => self::captureSummary($pin),
            ]);
        }

        if ('POST' === $method && '/api/unpin' === $path) {
            $data = json_decode($body, true);
            $pinId = \is_array($data) && isset($data['pinId']) && \is_string($data['pinId']) ? $data['pinId'] : '';
            if (!CaptureStore::isValidOpaqueId($pinId)) {
                return $this->jsonError(400, 'Bad Request', 'Valid pinId is required.');
            }
            $this->store->unpin($pinId);

            return $this->jsonOk(['ok' => true]);
        }

        return $this->jsonError(404, 'Not Found', 'Not found.');
    }

    private static function captureSummary(array $capture): array
    {
        return ['id' => $capture['id'] ?? $capture['captureId'], 'seq' => $capture['seq']] + $capture['entry'];
    }

    /** @param resource $client */
    private function serveClient(mixed $client): void
    {
        $drainBeforeClose = false;
        try {
            stream_set_blocking($client, true);
            stream_set_timeout($client, 1, 500_000);

            $raw = '';
            $headerEnd = false;
            while (\strlen($raw) < self::MAX_HEADER_BYTES) {
                $chunk = @fread($client, 2048);
                if (false === $chunk || '' === $chunk) {
                    break;
                }
                $raw .= $chunk;
                $headerEnd = strpos($raw, "\r\n\r\n");
                if (false !== $headerEnd) {
                    break;
                }
            }

            if (false === $headerEnd || $headerEnd + 4 > self::MAX_HEADER_BYTES) {
                if ('' !== $raw) {
                    $status = \strlen($raw) >= self::MAX_HEADER_BYTES ? 431 : 400;
                    $reason = 431 === $status ? 'Request Header Fields Too Large' : 'Bad Request';
                    $drainBeforeClose = true;
                    $this->writeResponse($client, $this->jsonError($status, $reason, $reason));
                }

                return;
            }

            $headStr = substr($raw, 0, $headerEnd);
            $body = substr($raw, $headerEnd + 4);
            $lines = explode("\r\n", $headStr);
            $reqLine = array_shift($lines);
            if (!\is_string($reqLine) || 1 !== preg_match('/^([A-Z]+) (\S+) HTTP\/1\.[01]\z/', $reqLine, $m)) {
                $drainBeforeClose = true;
                $this->writeResponse($client, $this->jsonError(400, 'Bad Request', 'Malformed HTTP request line.'));

                return;
            }

            $headers = [];
            foreach ($lines as $line) {
                if (!preg_match('/^([a-z0-9!#$%&\'*+.^_`|~-]+):([^\x00-\x08\x0a-\x1f\x7f]*)\z/i', $line, $parts)) {
                    $drainBeforeClose = true;
                    $this->writeResponse($client, $this->jsonError(400, 'Bad Request', 'Malformed header.'));

                    return;
                }
                $name = strtolower($parts[1]);
                if (isset($headers[$name]) && \in_array($name, ['host', 'origin', 'sec-fetch-site', 'x-zendtop-ui', 'content-length'], true)) {
                    $drainBeforeClose = true;
                    $this->writeResponse($client, $this->jsonError(400, 'Bad Request', 'Duplicate header.'));

                    return;
                }
                $headers[$name] = trim($parts[2], " \t");
            }

            $length = $headers['content-length'] ?? '0';
            if (isset($headers['transfer-encoding']) || !preg_match('/^\d+\z/', $length)) {
                $drainBeforeClose = true;
                $this->writeResponse($client, $this->jsonError(400, 'Bad Request', 'Invalid body framing.'));

                return;
            }
            $contentLength = (int) $length;
            if ($contentLength > self::MAX_BODY_BYTES) {
                $drainBeforeClose = true;
                $this->writeResponse($client, $this->jsonError(413, 'Payload Too Large', 'Request body too large.'));

                return;
            }
            while (\strlen($body) < $contentLength) {
                $need = $contentLength - \strlen($body);
                $chunk = @fread($client, min(2048, $need));
                if (false === $chunk || '' === $chunk) {
                    break;
                }
                $body .= $chunk;
            }
            if (\strlen($body) !== $contentLength) {
                $drainBeforeClose = true;
                $this->writeResponse($client, $this->jsonError(400, 'Bad Request', 'Body length mismatch.'));

                return;
            }

            $response = $this->handleHttpRequest($m[1], $m[2], $headers, $body);
            if ('HEAD' === $m[1]) {
                $response['body'] = '';
            }
            $acceptsGzip = str_contains(strtolower($headers['accept-encoding'] ?? ''), 'gzip');
            $this->writeResponse($client, $response, $acceptsGzip && 'HEAD' !== $m[1]);
        } catch (\Throwable) {
            $drainBeforeClose = true;
            $this->writeResponse($client, $this->jsonError(500, 'Internal Server Error', 'Internal error.'));
        } finally {
            @stream_socket_shutdown($client, \STREAM_SHUT_WR);
            if ($drainBeforeClose) {
                @stream_set_blocking($client, false);
                $deadline = microtime(true) + 0.05;
                $drained = 0;
                while ($drained < 65536 && microtime(true) < $deadline && !@feof($client)) {
                    $r = [$client];
                    $w = $e = null;
                    if (1 !== @stream_select($r, $w, $e, 0, 10_000)) {
                        break;
                    }
                    $discard = @fread($client, 4096);
                    if (false === $discard || '' === $discard) {
                        break;
                    }
                    $drained += \strlen($discard);
                }
            }
            @fclose($client);
        }
    }

    /**
     * @param resource $client
     * @param array{status: int, reason: string, contentType: string, body: string, allow?: string, nonce?: string} $res
     */
    private function writeResponse(mixed $client, array $res, bool $allowGzip = false): void
    {
        $scripts = isset($res['nonce']) ? "'nonce-{$res['nonce']}'" : "'none'";
        $body = $res['body'];
        $compressed = false;
        if ($allowGzip && \strlen($body) >= 4096 && \function_exists('gzencode')) {
            $gz = @gzencode($body, 1);
            if (\is_string($gz) && \strlen($gz) < \strlen($body)) {
                $body = $gz;
                $compressed = true;
            }
        }
        $len = \strlen($body);
        $headers = [
            "HTTP/1.1 {$res['status']} {$res['reason']}",
            "Content-Type: {$res['contentType']}",
            "Content-Length: {$len}",
            "Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; script-src {$scripts}; connect-src 'self'; img-src 'self' data:; base-uri 'none'; frame-ancestors 'none'; form-action 'none'",
            'X-Content-Type-Options: nosniff',
            'Cross-Origin-Resource-Policy: same-origin',
            'Referrer-Policy: no-referrer',
            'Cache-Control: no-store',
            'Connection: close',
        ];
        if ($compressed) {
            $headers[] = 'Content-Encoding: gzip';
            $headers[] = 'Vary: Accept-Encoding';
        }
        if (isset($res['allow'])) {
            $headers[] = 'Allow: '.$res['allow'];
        }
        $payload = implode("\r\n", $headers)."\r\n\r\n".$body;
        $total = \strlen($payload);
        $written = 0;
        while ($written < $total) {
            $n = @fwrite($client, substr($payload, $written));
            if (false === $n || 0 === $n) {
                break;
            }
            $written += $n;
        }
    }

    private function isAllowedHost(?string $host): bool
    {
        if (null === $host || '' === $host) {
            return false;
        }
        $host = strtolower($host);
        if ($this->boundPort > 0) {
            return $host === '127.0.0.1:'.$this->boundPort || $host === 'localhost:'.$this->boundPort;
        }

        return 1 === preg_match('/^(127\.0\.0\.1|localhost)(:\d{1,5})?\z/', $host);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{status: int, reason: string, contentType: string, body: string}
     */
    private function jsonOk(array $payload, bool $headOnly = false): array
    {
        $body = $headOnly
            ? ''
            : json_encode($payload, \JSON_THROW_ON_ERROR | \JSON_INVALID_UTF8_SUBSTITUTE);

        return [
            'status' => 200,
            'reason' => 'OK',
            'contentType' => 'application/json; charset=utf-8',
            'body' => $body,
        ];
    }

    /** @return array{status: int, reason: string, contentType: string, body: string} */
    private function jsonError(int $status, string $reason, string $message): array
    {
        return [
            'status' => $status,
            'reason' => $reason,
            'contentType' => 'application/json; charset=utf-8',
            'body' => json_encode(['error' => $message], \JSON_THROW_ON_ERROR),
        ];
    }
}
