<?php

declare(strict_types=1);

/**
 * Multi-route demo web app for `zendtop serve examples/demo_web.php`.
 * Routes:
 *   GET /            -> landing page with links
 *   GET /orders      -> unoptimized N+1 + high memory endpoint
 *   GET /orders-fast -> optimized batch-loaded endpoint
 *   GET /api/health  -> fast JSON healthcheck
 */

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', \PHP_URL_PATH) ?: '/';

if ('/api/health' === $path) {
    header('Content-Type: application/json');
    echo json_encode(['status' => 'ok', 'php' => PHP_VERSION]);

    return;
}

if ('/orders' === $path) {
    header('Content-Type: text/plain');
    require __DIR__.'/demo_slow.php';

    return;
}

if ('/orders-fast' === $path) {
    header('Content-Type: text/plain');
    require __DIR__.'/demo_fast.php';

    return;
}

header('Content-Type: text/html; charset=utf-8');
echo <<<'HTML'
<!doctype html>
<html>
<head><meta charset="utf-8"><title>zendtop serve demo</title></head>
<body style="font-family:system-ui;background:#0d1117;color:#e6edf3;padding:40px">
  <h1>zendtop live HTTP profiler demo</h1>
  <p>Click any endpoint below and watch it stream live in your terminal:</p>
  <ul>
    <li><a style="color:#ff7b72" href="/orders">GET /orders (Slow: 607 SQL queries, 2 N+1 loops, 8 MB RAM)</a></li>
    <li><a style="color:#56d364" href="/orders-fast">GET /orders-fast (Optimized: 9 SQL queries, 0 N+1, 1.4 MB RAM)</a></li>
    <li><a style="color:#79c0ff" href="/api/health">GET /api/health (Fast JSON healthcheck)</a></li>
  </ul>
</body>
</html>
HTML;
