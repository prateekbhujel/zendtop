<?php

declare(strict_types=1);

namespace ZendTop\Web;

use ZendTop\Export\HtmlFlamegraphExporter;

/**
 * Renders the self-contained local browser UI shell for `zendtop serve` and `zendtop watch`.
 *
 * Uses a full-width Requests table and full-width tabbed Detail view with zero third-party assets.
 */
class WebUiPage
{
    /** @var array<string, string> */
    protected static array $assetCache = [];

    /**
     * Render the complete HTML document for the local browser viewer.
     */
    public static function render(string $modeTitle, string $targetLabel, ?string $appUrl = null, string $nonce = ''): string
    {
        $sharedCss = HtmlFlamegraphExporter::sharedCss();
        $sharedJs = HtmlFlamegraphExporter::sharedReportJs();
        $appCss = self::loadAsset('app.css');
        $appJs = self::loadAsset('app.js');
        $title = htmlspecialchars('zendtop '.$modeTitle.' · '.$targetLabel, \ENT_QUOTES, 'UTF-8');
        $modeEsc = htmlspecialchars($modeTitle, \ENT_QUOTES, 'UTF-8');
        $targetSpanHtml = ($appUrl !== $targetLabel && '' !== $targetLabel)
            ? '<span class="target-label">'.htmlspecialchars($targetLabel, \ENT_QUOTES, 'UTF-8').'</span>'
            : '';
        $appLinkHtml = null !== $appUrl && '' !== $appUrl
            ? '<a class="app-link" href="'.htmlspecialchars($appUrl, \ENT_QUOTES, 'UTF-8').'" target="_blank" rel="noopener noreferrer">Open app &#8599;</a>'
            : '';

        $template = <<<'HTML'
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<link rel="icon" href="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 64 64'%3E%3Crect x='2' y='2' width='60' height='60' rx='12' fill='%230d0e11' stroke='%23262830' stroke-width='2'/%3E%3Crect x='12' y='14' width='40' height='9' rx='2' fill='%23e0243c'/%3E%3Crect x='12' y='27' width='28' height='9' rx='2' fill='%23e05b38'/%3E%3Crect x='43' y='27' width='9' height='9' rx='2' fill='%232d3039'/%3E%3Crect x='12' y='40' width='18' height='9' rx='2' fill='%23d98236'/%3E%3Crect x='33' y='40' width='11' height='9' rx='2' fill='%232d3039'/%3E%3C/svg%3E">
<title>{{TITLE}}</title>
<style>
{{SHARED_CSS}}
{{APP_CSS}}
</style>
</head>
<body>
<header class="shell-bar">
  <div class="shell-inner">
    <div class="shell-left">
      <button id="btn-brand" type="button" class="brand-btn"><span>zend<span class="brand-accent">top</span> {{MODE}}</span></button>
      <span id="live-pill" class="live-pill">&#9679; live</span>
      {{TARGET_SPAN}}
    </div>
    <div class="shell-right">
      {{APP_LINK}}
      <button id="btn-poll" type="button" aria-pressed="false">Pause</button>
      <button id="btn-refresh" type="button">Refresh</button>
      <button id="btn-theme" type="button">Light / Dark</button>
    </div>
  </div>
</header>

<main class="page-wrap">
  <section id="view-list" aria-label="Recent Requests">
    <div class="list-head">
      <div class="list-head-left">
        <h1>Recent Requests</h1>
        <span id="req-count" class="count-pill">0</span>
      </div>
      <div id="app-filters" class="app-filters" role="group" aria-label="Filter by app" hidden></div>
    </div>

    <div id="pin-strip-list" class="pin-strip" hidden></div>
    <div id="list-banner" class="banner" role="status" aria-live="polite" hidden></div>

    <div id="req-table-wrap" class="req-table-wrap" hidden>
      <table class="req-table">
        <thead>
          <tr>
            <th>Time</th>
            <th>Request</th>
            <th class="num" title="Bars are relative to the slowest request in this list">Wall</th>
            <th class="num">Memory</th>
            <th class="num">I/O</th>
            <th>Warnings</th>
            <th class="col-act">Actions</th>
          </tr>
        </thead>
        <tbody id="req-tbody"></tbody>
      </table>
    </div>

    <div id="list-empty" class="empty-state">
      <h2>No requests yet</h2>
      <p>Open a page in your app or wait for a new <code>.ztp</code> capture.</p>
    </div>
  </section>

  <section id="view-detail" aria-label="Request detail" hidden>
    <div class="detail-top">
      <div class="detail-nav">
        <button id="btn-back" type="button" class="back-btn">&larr; Requests <span id="back-count" class="count-pill">0</span></button>
        <select id="req-switcher" class="req-switcher" aria-label="Switch request" hidden></select>
      </div>
      <div class="detail-actions">
        <button id="btn-pin" type="button">Pin as baseline</button>
        <button id="btn-compare" type="button" class="primary" hidden>Compare with baseline</button>
        <button id="btn-single" type="button" hidden>View single</button>
      </div>
    </div>

    <div id="pin-strip-detail" class="pin-strip" hidden></div>

    <div id="detail-bar" class="detail-bar" hidden>
      <div class="detail-title">
        <h1 id="detail-label" class="script"></h1>
        <span id="detail-sub" class="php-ver"></span>
      </div>
    </div>

    <div id="status-banner" class="banner" role="status" aria-live="polite" hidden></div>
    <div id="detail-root"></div>
  </section>
</main>

<script nonce="{{NONCE}}">
if (window.matchMedia && window.matchMedia('(prefers-color-scheme: light)').matches) {
  document.documentElement.setAttribute('data-theme', 'light');
}
{{SHARED_JS}}
{{APP_JS}}
</script>
</body>
</html>
HTML;

        return strtr($template, [
            '{{TITLE}}' => $title,
            '{{NONCE}}' => htmlspecialchars($nonce, \ENT_QUOTES, 'UTF-8'),
            '{{MODE}}' => $modeEsc,
            '{{TARGET_SPAN}}' => $targetSpanHtml,
            '{{APP_LINK}}' => $appLinkHtml,
            '{{SHARED_CSS}}' => $sharedCss,
            '{{APP_CSS}}' => $appCss,
            '{{SHARED_JS}}' => $sharedJs,
            '{{APP_JS}}' => $appJs,
        ]);
    }

    /**
     * Load and memoize a static web UI asset file from disk.
     */
    protected static function loadAsset(string $name): string
    {
        if (isset(self::$assetCache[$name])) {
            return self::$assetCache[$name];
        }
        $path = __DIR__.'/assets/'.$name;
        $contents = @file_get_contents($path);
        if (false === $contents) {
            throw new \RuntimeException("Unable to read zendtop web UI asset: {$path}");
        }

        return self::$assetCache[$name] = rtrim($contents, "\r\n");
    }
}
