<?php

declare(strict_types=1);

/**
 * Child-process entrypoint for the optional local loopback zendtop web UI.
 * Launched via `php -n src/Web/server.php` with JSON configuration in ZENDTOP_WEB_CONFIG.
 */

$root = dirname(__DIR__, 2);
spl_autoload_register(static function (string $class) use ($root): void {
    $prefix = 'ZendTop\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $file = $root.'/src/'.str_replace('\\', '/', substr($class, \strlen($prefix))).'.php';
    if (is_file($file)) {
        require $file;
    }
});

$raw = getenv('ZENDTOP_WEB_CONFIG');
if (!\is_string($raw) || '' === $raw) {
    fwrite(\STDERR, "Missing ZENDTOP_WEB_CONFIG.\n");
    exit(2);
}

$cfg = json_decode($raw, true);
if (!\is_array($cfg) || !isset($cfg['watchDirs'], $cfg['mode'], $cfg['target'])) {
    fwrite(\STDERR, "Invalid ZENDTOP_WEB_CONFIG.\n");
    exit(2);
}

$watchDirs = $cfg['watchDirs'];
$mode = (string) $cfg['mode'];
$target = (string) $cfg['target'];
$appUrl = isset($cfg['appUrl']) && \is_string($cfg['appUrl']) && '' !== $cfg['appUrl'] ? $cfg['appUrl'] : null;
$preferredPort = isset($cfg['port']) && \is_int($cfg['port']) && $cfg['port'] > 0 ? $cfg['port'] : 0;
$strictPort = !empty($cfg['strictPort']);

$store = new \ZendTop\Web\CaptureStore($watchDirs);
$server = new \ZendTop\Web\WebUiServer($store, $mode, $target, $appUrl);

try {
    if ($preferredPort > 0) {
        try {
            $server->listen($preferredPort);
        } catch (\RuntimeException $e) {
            if ($strictPort) {
                throw $e;
            }
            $server->listen(0);
        }
    } else {
        $server->listen(0);
    }
} catch (\Throwable $e) {
    fwrite(\STDERR, $e->getMessage()."\n");
    exit(1);
}

$server->run(true, static function (string $url): void {
    fwrite(\STDOUT, "ZENDTOP_WEB_READY {$url}\n");
    fflush(\STDOUT);
});
