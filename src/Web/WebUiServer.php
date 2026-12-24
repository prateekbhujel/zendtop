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
        $this->targetLabel = Format::sanitizeText($targetLabel);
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
        if (\function_exists('pcntl_signal') && \function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
            $onSig = function (): void {
                $this->stopped = true;
            };
            pcntl_signal(\SIGINT, $onSig);
            pcntl_signal(\SIGTERM, $onSig);
            $signalsInstalled = true;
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
     * @return array{status: int, reason: string, contentType: string, body: string, allow?: string}
     */
    public function handleHttpRequest(string $method, string $rawTarget, array $headers, string $body = ''): array
    {
        $method = strtoupper($method);
        if (!$this->isAllowedHost($headers['host'] ?? null)) {
            return $this->jsonError(403, 'Forbidden', 'Invalid Host header.');
        }

        if (str_contains($rawTarget, "\0") || str_contains($rawTarget, '\\')) {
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

        if ('POST' === $method) {
            if (($headers['x-zendtop-ui'] ?? '') !== '1') {
                return $this->jsonError(403, 'Forbidden', 'Missing required UI header.');
            }
            if (!$this->isAllowedOrigin($headers['origin'] ?? null, $headers['sec-fetch-site'] ?? null)) {
                return $this->jsonError(403, 'Forbidden', 'Cross-origin request rejected.');
            }
            if (\strlen($body) > self::MAX_BODY_BYTES) {
                return $this->jsonError(413, 'Payload Too Large', 'Request body too large.');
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
            $html = WebUiPage::render($this->modeTitle, $this->targetLabel, $this->appUrl);

            return [
                'status' => 200,
                'reason' => 'OK',
                'contentType' => 'text/html; charset=utf-8',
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
                'capture' => CaptureStore::serializeEntry($loaded['id'], $loaded['seq'], $loaded['entry']),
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
                'capture' => CaptureStore::serializeEntry($pin['captureId'], $pin['seq'], $pin['entry']),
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
                'baseline' => CaptureStore::serializeEntry($cmp['pin']['captureId'], $cmp['pin']['seq'], $cmp['pin']['entry']),
                'target' => CaptureStore::serializeEntry($targetId, $cmp['targetSeq'], $cmp['targetEntry']),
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
                'baseline' => CaptureStore::serializeEntry($pin['captureId'], $pin['seq'], $pin['entry']),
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

    /** @param resource $client */
    private function serveClient(mixed $client): void
    {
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

            if (false === $headerEnd) {
                if ('' !== $raw) {
                    $status = \strlen($raw) >= self::MAX_HEADER_BYTES ? 431 : 400;
                    $reason = 431 === $status ? 'Request Header Fields Too Large' : 'Bad Request';
                    $this->writeResponse($client, $this->jsonError($status, $reason, $reason));
                }

                return;
            }

            $headStr = substr($raw, 0, $headerEnd);
            $body = substr($raw, $headerEnd + 4);
            $lines = explode("\r\n", $headStr);
            $reqLine = array_shift($lines);
            if (!\is_string($reqLine) || 1 !== preg_match('/^([A-Z]+)\s+(\S+)\s+HTTP\/1\.[01]$/', $reqLine, $m)) {
                $this->writeResponse($client, $this->jsonError(400, 'Bad Request', 'Malformed HTTP request line.'));

                return;
            }

            $headers = [];
            foreach ($lines as $line) {
                $colon = strpos($line, ':');
                if (false === $colon) {
                    continue;
                }
                $name = strtolower(trim(substr($line, 0, $colon)));
                $val = trim(substr($line, $colon + 1));
                if ('' !== $name) {
                    $headers[$name] = $val;
                }
            }

            $contentLength = isset($headers['content-length']) && ctype_digit($headers['content-length'])
                ? (int) $headers['content-length']
                : 0;
            if ($contentLength > self::MAX_BODY_BYTES) {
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
            if (\strlen($body) > $contentLength) {
                $body = substr($body, 0, $contentLength);
            }

            $response = $this->handleHttpRequest($m[1], $m[2], $headers, $body);
            $this->writeResponse($client, $response);
        } catch (\Throwable) {
            $this->writeResponse($client, $this->jsonError(500, 'Internal Server Error', 'Internal error.'));
        } finally {
            @fclose($client);
        }
    }

    /**
     * @param resource $client
     * @param array{status: int, reason: string, contentType: string, body: string, allow?: string} $res
     */
    private function writeResponse(mixed $client, array $res): void
    {
        $len = \strlen($res['body']);
        $headers = [
            "HTTP/1.1 {$res['status']} {$res['reason']}",
            "Content-Type: {$res['contentType']}",
            "Content-Length: {$len}",
            "Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; script-src 'unsafe-inline'; connect-src 'self'; img-src 'self' data:; base-uri 'none'; frame-ancestors 'none'; form-action 'none'",
            'X-Content-Type-Options: nosniff',
            'Referrer-Policy: no-referrer',
            'Cache-Control: no-store',
            'Connection: close',
        ];
        if (isset($res['allow'])) {
            $headers[] = 'Allow: '.$res['allow'];
        }
        $payload = implode("\r\n", $headers)."\r\n\r\n".$res['body'];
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
            return $this->boundPort <= 0;
        }
        $host = strtolower(trim($host));
        if ($this->boundPort > 0) {
            return $host === '127.0.0.1:'.$this->boundPort || $host === 'localhost:'.$this->boundPort;
        }

        return 1 === preg_match('/^(127\.0\.0\.1|localhost)(:\d{1,5})?$/', $host);
    }

    private function isAllowedOrigin(?string $origin, ?string $secFetchSite): bool
    {
        if (null !== $secFetchSite && '' !== $secFetchSite) {
            $sfs = strtolower(trim($secFetchSite));
            if ('same-origin' !== $sfs && 'none' !== $sfs) {
                return false;
            }
        }
        if (null === $origin || '' === $origin) {
            return true;
        }
        $origin = strtolower(trim($origin));
        if ($this->boundPort > 0) {
            return $origin === 'http://127.0.0.1:'.$this->boundPort || $origin === 'http://localhost:'.$this->boundPort;
        }

        return 1 === preg_match('/^http:\/\/(127\.0\.0\.1|localhost)(:\d{1,5})?$/', $origin);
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
