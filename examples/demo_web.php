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
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>zendtop · Orders demo</title>
  <style>
    body { font: 16px/1.6 system-ui; background: #131315; color: #e4e2dc; margin: 6vh auto; max-width: 38rem; padding: 1rem; }
    a { color: #e08e4a; }
  </style>
</head>
<body>
  <h1>300 orders, two ways</h1>
  <p>Open both reports. In the terminal, press <kbd>b</kbd> on the first request and <kbd>d</kbd> on the second.</p>
  <ul>
    <li><a href="/orders">Load each order separately</a></li>
    <li><a href="/orders-fast">Load customers and items in batches</a></li>
    <li><a href="/api/health">Check server health</a></li>
  </ul>
</body>
</html>
HTML;
