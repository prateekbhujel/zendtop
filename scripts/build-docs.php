#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Static docs builder for GitHub Pages.
 * Reads docs/*.md, llms.txt, and skills/zendtop/SKILL.md into _site/.
 */

$root = dirname(__DIR__);
$outDir = $argv[1] ?? ($root.'/_site');
$baseUrl = rtrim($argv[2] ?? '/zendtop', '/');

require $root.'/src/Cli/Application.php';
$version = \ZendTop\Cli\Application::VERSION;

function rmTree(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $item) {
        if ('.' === $item || '..' === $item) {
            continue;
        }
        $path = $dir.'/'.$item;
        is_dir($path) ? rmTree($path) : unlink($path);
    }
    rmdir($dir);
}

function writeOut(string $path, string $content): void
{
    $dir = dirname($path);
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
    file_put_contents($path, $content);
}

function slugify(string $text): string
{
    $s = strtolower(trim(strip_tags($text)));
    $s = preg_replace('/[^a-z0-9]+/', '-', $s) ?? '';

    return trim($s, '-') ?: 'section';
}

function escapeHtml(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function renderInline(string $text, string $baseUrl): string
{
    $tokens = [];
    $text = preg_replace_callback('/`([^`]+)`/', static function (array $m) use (&$tokens): string {
        $key = "\x00CODE".count($tokens)."\x00";
        $tokens[$key] = '<code>'.escapeHtml($m[1]).'</code>';

        return $key;
    }, $text) ?? $text;

    $text = escapeHtml($text);

    $text = preg_replace_callback('/!\[([^\]]*)\]\(([^)]+)\)/', static function (array $m) use ($baseUrl): string {
        $alt = $m[1];
        $src = $m[2];
        if (!str_starts_with($src, 'http://') && !str_starts_with($src, 'https://') && !str_starts_with($src, '/')) {
            $src = $baseUrl.'/'.ltrim($src, './');
        }

        return '<img src="'.$src.'" alt="'.$alt.'" loading="lazy">';
    }, $text) ?? $text;

    $text = preg_replace_callback('/\[([^\]]+)\]\(([^)]+)\)/', static function (array $m) use ($baseUrl): string {
        $label = $m[1];
        $href = $m[2];
        $docMap = [
            'docs/getting-started.md' => $baseUrl.'/getting-started/',
            'getting-started.md' => $baseUrl.'/getting-started/',
            'docs/workflows.md' => $baseUrl.'/workflows/',
            'workflows.md' => $baseUrl.'/workflows/',
            'docs/production.md' => $baseUrl.'/production/',
            'production.md' => $baseUrl.'/production/',
            'docs/ci.md' => $baseUrl.'/ci/',
            'ci.md' => $baseUrl.'/ci/',
            'skills/zendtop/SKILL.md' => $baseUrl.'/agents/',
            'llms.txt' => $baseUrl.'/llms.txt',
        ];
        if (isset($docMap[$href])) {
            $href = $docMap[$href];
        }
        $ext = str_starts_with($href, 'http://') || str_starts_with($href, 'https://');
        $attrs = $ext ? ' target="_blank" rel="noopener"' : '';

        return '<a href="'.$href.'"'.$attrs.'>'.$label.'</a>';
    }, $text) ?? $text;

    $text = preg_replace('/\*\*([^*]+)\*\*/', '<strong>$1</strong>', $text) ?? $text;
    $text = preg_replace('/(?<!\*)\*([^*]+)\*(?!\*)/', '<em>$1</em>', $text) ?? $text;

    return strtr($text, $tokens);
}

function renderCodeBlock(string $lang, string $code): string
{
    $langLabel = '' !== $lang ? '<span class="code-lang">'.escapeHtml($lang).'</span>' : '<span></span>';
    $escaped = escapeHtml(rtrim($code, "\n"));

    return '<div class="code-wrap">'
        .'<div class="code-bar">'.$langLabel.'<button type="button" class="copy-btn" data-copy>Copy</button></div>'
        .'<pre><code>'.$escaped.'</code></pre>'
        .'</div>';
}

function markdownToHtml(string $md, string $baseUrl): string
{
    $md = preg_replace('/\A---\r?\n.*?\r?\n---\r?\n/s', '', $md) ?? $md;
    $lines = preg_split('/\r?\n/', $md) ?: [];
    $count = count($lines);
    $html = [];
    $i = 0;

    while ($i < $count) {
        $line = $lines[$i];
        $trim = trim($line);

        if ('' === $trim) {
            $i++;
            continue;
        }

        if (preg_match('/^```([a-zA-Z0-9_-]*)\s*$/', $trim, $m)) {
            $lang = $m[1];
            $buf = [];
            $i++;
            while ($i < $count && !preg_match('/^```\s*$/', trim($lines[$i]))) {
                $buf[] = $lines[$i];
                $i++;
            }
            $i++;
            $html[] = renderCodeBlock($lang, implode("\n", $buf));
            continue;
        }

        if (preg_match('/^(#{1,4})\s+(.+)$/', $trim, $m)) {
            $lvl = strlen($m[1]);
            $id = slugify($m[2]);
            $html[] = sprintf('<h%d id="%s">%s</h%d>', $lvl, $id, renderInline($m[2], $baseUrl), $lvl);
            $i++;
            continue;
        }

        if (str_starts_with($trim, '>')) {
            $qLines = [];
            while ($i < $count && str_starts_with(trim($lines[$i]), '>')) {
                $qLines[] = ltrim(substr(trim($lines[$i]), 1));
                $i++;
            }
            $html[] = '<blockquote><p>'.renderInline(implode(' ', $qLines), $baseUrl).'</p></blockquote>';
            continue;
        }

        if (str_starts_with($trim, '|') && ($i + 1) < $count && preg_match('/^\|[\s:|-]+\|$/', trim($lines[$i + 1]))) {
            $splitRow = static function (string $row): array {
                $row = trim($row, " \t|");

                return array_map('trim', explode('|', $row));
            };
            $headers = $splitRow($line);
            $alignRow = $splitRow($lines[$i + 1]);
            $aligns = [];
            foreach ($alignRow as $cell) {
                if (str_starts_with($cell, ':') && str_ends_with($cell, ':')) {
                    $aligns[] = 'center';
                } elseif (str_ends_with($cell, ':')) {
                    $aligns[] = 'right';
                } else {
                    $aligns[] = 'left';
                }
            }
            $i += 2;
            $rows = [];
            while ($i < $count && str_starts_with(trim($lines[$i]), '|')) {
                $rows[] = $splitRow($lines[$i]);
                $i++;
            }
            $t = '<div class="table-wrap"><table><thead><tr>';
            foreach ($headers as $idx => $h) {
                $al = $aligns[$idx] ?? 'left';
                $t .= '<th style="text-align:'.$al.'">'.renderInline($h, $baseUrl).'</th>';
            }
            $t .= '</tr></thead><tbody>';
            foreach ($rows as $r) {
                $t .= '<tr>';
                foreach ($r as $idx => $c) {
                    $al = $aligns[$idx] ?? 'left';
                    $t .= '<td style="text-align:'.$al.'">'.renderInline($c, $baseUrl).'</td>';
                }
                $t .= '</tr>';
            }
            $t .= '</tbody></table></div>';
            $html[] = $t;
            continue;
        }

        if (($i + 1) < $count && str_starts_with(ltrim($lines[$i + 1]), ': ')) {
            $dl = ['<dl>'];
            while ($i < $count && '' !== trim($lines[$i]) && ($i + 1) < $count && str_starts_with(ltrim($lines[$i + 1]), ': ')) {
                $term = trim($lines[$i]);
                $def = substr(ltrim($lines[$i + 1]), 2);
                $dl[] = '<dt>'.renderInline($term, $baseUrl).'</dt>';
                $dl[] = '<dd>'.renderInline($def, $baseUrl).'</dd>';
                $i += 2;
                while ($i < $count && '' === trim($lines[$i])) {
                    $i++;
                }
            }
            $dl[] = '</dl>';
            $html[] = implode("\n", $dl);
            continue;
        }

        if (preg_match('/^[-*]\s+(.+)$/', $trim)) {
            $items = [];
            while ($i < $count && preg_match('/^[-*]\s+(.+)$/', trim($lines[$i]), $m)) {
                $itemHtml = renderInline($m[1], $baseUrl);
                $i++;
                while ($i < $count && (preg_match('/^\s{2,}```/', $lines[$i]) || ('' !== trim($lines[$i]) && preg_match('/^\s{2,}\S/', $lines[$i]) && !preg_match('/^\s*[-*]\s+/', $lines[$i])))) {
                    if (preg_match('/^\s{2,}```([a-zA-Z0-9_-]*)\s*$/', $lines[$i], $cm)) {
                        $lang = $cm[1];
                        $buf = [];
                        $i++;
                        while ($i < $count && !preg_match('/^\s*```\s*$/', $lines[$i])) {
                            $buf[] = preg_replace('/^\s{2,4}/', '', $lines[$i]) ?? $lines[$i];
                            $i++;
                        }
                        $i++;
                        $itemHtml .= renderCodeBlock($lang, implode("\n", $buf));
                    } else {
                        $itemHtml .= ' '.renderInline(trim($lines[$i]), $baseUrl);
                        $i++;
                    }
                }
                $items[] = '<li>'.$itemHtml.'</li>';
            }
            $html[] = '<ul>'.implode("\n", $items).'</ul>';
            continue;
        }

        if (preg_match('/^\d+\.\s+(.+)$/', $trim)) {
            $items = [];
            while ($i < $count && preg_match('/^\d+\.\s+(.+)$/', trim($lines[$i]), $m)) {
                $itemHtml = renderInline($m[1], $baseUrl);
                $i++;
                while ($i < $count) {
                    if (preg_match('/^\s{2,}```([a-zA-Z0-9_-]*)\s*$/', $lines[$i], $cm)) {
                        $lang = $cm[1];
                        $buf = [];
                        $i++;
                        while ($i < $count && !preg_match('/^\s*```\s*$/', $lines[$i])) {
                            $buf[] = preg_replace('/^\s{2,4}/', '', $lines[$i]) ?? $lines[$i];
                            $i++;
                        }
                        $i++;
                        $itemHtml .= renderCodeBlock($lang, implode("\n", $buf));
                    } elseif ('' !== trim($lines[$i]) && preg_match('/^\s{2,}\S/', $lines[$i]) && !preg_match('/^\s*\d+\.\s+/', $lines[$i])) {
                        $itemHtml .= '<p class="li-cont">'.renderInline(trim($lines[$i]), $baseUrl).'</p>';
                        $i++;
                    } else {
                        break;
                    }
                }
                $items[] = '<li>'.$itemHtml.'</li>';
            }
            $html[] = '<ol>'.implode("\n", $items).'</ol>';
            continue;
        }

        $pLines = [];
        while ($i < $count) {
            $t = trim($lines[$i]);
            if ('' === $t
                || str_starts_with($t, '#')
                || str_starts_with($t, '```')
                || str_starts_with($t, '>')
                || str_starts_with($t, '|')
                || preg_match('/^[-*]\s+/', $t)
                || preg_match('/^\d+\.\s+/', $t)
                || (($i + 1) < $count && str_starts_with(ltrim($lines[$i + 1]), ': '))
            ) {
                break;
            }
            $pLines[] = $t;
            $i++;
        }
        $html[] = '<p>'.renderInline(implode(' ', $pLines), $baseUrl).'</p>';
    }

    return implode("\n\n", $html);
}

function renderLayout(string $title, string $activeNav, string $bodyHtml, string $baseUrl, string $version): string
{
    $navItems = [
        ['id' => 'home', 'label' => 'Overview', 'href' => $baseUrl.'/'],
        ['id' => 'getting-started', 'label' => 'Getting started', 'href' => $baseUrl.'/getting-started/'],
        ['id' => 'workflows', 'label' => 'Workflows', 'href' => $baseUrl.'/workflows/'],
        ['id' => 'production', 'label' => 'Production', 'href' => $baseUrl.'/production/'],
        ['id' => 'ci', 'label' => 'CI/CD', 'href' => $baseUrl.'/ci/'],
    ];

    $navHtml = '';
    foreach ($navItems as $item) {
        $cls = $item['id'] === $activeNav ? ' class="active"' : '';
        $navHtml .= '<a href="'.$item['href'].'"'.$cls.'>'.escapeHtml($item['label']).'</a>';
    }

    $pageTitle = 'home' === $activeNav ? 'zendtop - Terminal profiler for PHP' : $title.' - zendtop';

    return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{$pageTitle}</title>
<link rel="icon" type="image/svg+xml" href="{$baseUrl}/demo/icon.svg">
<meta name="description" content="PHP profiler built on zend_observer. Automatic SQL EXPLAIN, 1ms line sampling, O(N^2) scaling checks, worker memory leak detection, terminal and local web UI, and CI gates.">
<style>
:root {
  --bg: #faf9f5;
  --surface: #f7f7f5;
  --border: #e5e5e2;
  --text: #27272a;
  --ink: #09090b;
  --muted: #646468;
  --accent: #a44918;
  --code-bg: #f4f4f1;
  --mono: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, "Liberation Mono", monospace;
  --sans: ui-sans-serif, -apple-system, BlinkMacSystemFont, "Segoe UI", Helvetica, Arial, sans-serif;
}
@media (prefers-color-scheme: dark) {
  :root {
    --bg: #131315;
    --surface: #1a1a1d;
    --border: #333339;
    --text: #e4e2dc;
    --ink: #f5f3ed;
    --muted: #a6a39b;
    --accent: #e08e4a;
    --code-bg: #222226;
  }
}
* { box-sizing: border-box; }
html, body {
  margin: 0;
  padding: 0;
  background: var(--bg);
  color: var(--text);
  font-family: var(--sans);
  font-size: 15px;
  line-height: 1.65;
  -webkit-font-smoothing: antialiased;
}
a { color: var(--accent); text-decoration: none; }
a:hover { text-decoration: underline; }
.shell {
  max-width: 1080px;
  margin: 0 auto;
  display: grid;
  grid-template-columns: 204px minmax(0, 1fr);
  min-height: 100vh;
}
.sidebar {
  border-right: 1px solid var(--border);
  padding: 28px 20px;
  position: sticky;
  top: 0;
  height: 100vh;
  display: flex;
  flex-direction: column;
  justify-content: space-between;
  overflow-y: auto;
}
.brand {
  display: flex;
  align-items: center;
  gap: 8px;
  font-family: var(--mono);
  font-weight: 700;
  font-size: 16px;
  color: var(--ink);
  margin-bottom: 22px;
}
.brand-icon {
  width: 24px;
  height: 24px;
  margin: 0;
  border: none;
  border-radius: 5px;
  flex-shrink: 0;
}
.brand:hover { text-decoration: none; }
.ver {
  font-size: 12px;
  font-weight: 400;
  color: var(--muted);
}
.nav {
  display: flex;
  flex-direction: column;
  gap: 2px;
}
.nav a {
  display: block;
  padding: 5px 0 5px 10px;
  border-left: 2px solid transparent;
  color: var(--muted);
  font-size: 14px;
}
.nav a:hover {
  color: var(--ink);
  text-decoration: none;
}
.nav a.active {
  border-left-color: var(--accent);
  color: var(--ink);
  font-weight: 600;
}
.side-meta {
  border-top: 1px solid var(--border);
  padding-top: 14px;
  margin-top: 24px;
  display: flex;
  flex-direction: column;
  gap: 5px;
  font-size: 13px;
}
.side-meta a {
  color: var(--muted);
  font-family: var(--mono);
  font-size: 12.5px;
}
.side-meta a:hover { color: var(--ink); }
main {
  padding: 36px 40px 56px;
  min-width: 0;
  overflow-wrap: anywhere;
  max-width: 860px;
  width: 100%;
}
h1 {
  font-size: 28px;
  line-height: 1.25;
  color: var(--ink);
  margin: 0 0 12px;
  letter-spacing: -0.02em;
}
h2 {
  font-size: 19px;
  color: var(--ink);
  margin: 34px 0 12px;
  padding-bottom: 6px;
  border-bottom: 1px solid var(--border);
  letter-spacing: -0.01em;
}
h3 {
  font-size: 15.5px;
  color: var(--ink);
  margin: 22px 0 8px;
}
p { margin: 0 0 14px; }
ul, ol { margin: 0 0 16px; padding-left: 20px; }
li { margin-bottom: 6px; }
.li-cont { margin: 6px 0 8px; color: var(--muted); }
code {
  font-family: var(--mono);
  font-size: 13px;
  background: var(--code-bg);
  border-radius: 3px;
  padding: 1px 5px;
  color: var(--ink);
}
.code-wrap {
  margin: 10px 0 18px;
  border: 1px solid var(--border);
  border-radius: 5px;
  background: var(--surface);
  overflow: hidden;
}
.code-bar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 4px 10px;
  border-bottom: 1px solid var(--border);
  font-family: var(--mono);
  font-size: 11.5px;
  color: var(--muted);
}
.copy-btn {
  background: transparent;
  border: none;
  color: var(--muted);
  font-family: var(--mono);
  font-size: 11.5px;
  padding: 2px 4px;
  cursor: pointer;
}
.copy-btn:hover { color: var(--ink); }
pre {
  margin: 0;
  padding: 12px 14px;
  overflow-x: auto;
  font-family: var(--mono);
  font-size: 13px;
  line-height: 1.55;
}
pre code {
  background: none;
  padding: 0;
  color: var(--ink);
}
blockquote {
  margin: 14px 0;
  padding: 4px 0 4px 14px;
  border-left: 2px solid var(--border);
  color: var(--muted);
}
blockquote p:last-child { margin-bottom: 0; }
.table-wrap { overflow-x: auto; margin: 14px 0 20px; }
table { width: 100%; border-collapse: collapse; font-size: 14px; }
th, td { border-bottom: 1px solid var(--border); padding: 8px 10px; }
th { color: var(--ink); font-weight: 600; text-align: left; }
dl { margin: 14px 0 18px; }
dt { font-weight: 600; color: var(--ink); margin-top: 14px; }
dd { margin: 4px 0 0 0; padding-left: 14px; border-left: 2px solid var(--border); color: var(--muted); }
img {
  max-width: 100%;
  height: auto;
  border-radius: 4px;
  border: 1px solid var(--border);
  display: block;
  margin: 14px 0;
}
.lead {
  font-size: 16px;
  color: var(--text);
  margin-bottom: 16px;
}
.tabs {
  display: flex;
  flex-wrap: wrap;
  gap: 16px;
  border-bottom: 1px solid var(--border);
  margin: 14px 0 0;
}
.tab-btn {
  background: none;
  border: none;
  border-bottom: 2px solid transparent;
  margin-bottom: -1px;
  padding: 6px 2px;
  color: var(--muted);
  font-family: var(--mono);
  font-size: 13px;
  cursor: pointer;
}
.tab-btn:hover { color: var(--ink); }
.tab-btn.active {
  border-bottom-color: var(--accent);
  color: var(--ink);
  font-weight: 600;
}
.tab-panel { display: none; }
.tab-panel.active { display: block; }
figure { margin: 16px 0 24px; }
figure img { width: 100%; margin: 0; }
figcaption { margin-top: 8px; font-size: 14px; color: var(--muted); }
.tab-btn:focus-visible, a:focus-visible, .copy-btn:focus-visible { outline: 2px solid var(--accent); }
.site-footer {
  margin-top: 48px;
  padding-top: 16px;
  border-top: 1px solid var(--border);
  font-size: 13px;
  color: var(--muted);
  display: flex;
  flex-wrap: wrap;
  gap: 8px 16px;
}
.site-footer a { color: var(--muted); }
.site-footer a:hover { color: var(--ink); }
@media (max-width: 780px) {
  .shell { grid-template-columns: minmax(0, 1fr); }
  .sidebar {
    position: static;
    height: auto;
    border-right: none;
    border-bottom: 1px solid var(--border);
    padding: 16px 18px;
  }
  .brand { margin-bottom: 10px; }
  .nav { flex-direction: row; flex-wrap: wrap; gap: 6px 14px; }
  .nav a { border-left: none; padding: 3px 0; }
  .nav a.active { border-left: none; color: var(--accent); }
  .side-meta { display:none; }
  main { padding: 24px 18px 40px; }
  .tabs { gap: 10px; }
  .tab-btn { font-size: 12px; }
  pre { white-space: pre-wrap; overflow-wrap: anywhere; }
}
</style>
</head>
<body>
<div class="shell">
  <aside class="sidebar">
    <div>
      <a class="brand" href="{$baseUrl}/"><img class="brand-icon" src="{$baseUrl}/demo/icon.svg" alt="" width="24" height="24"><span>zendtop</span> <span class="ver">v{$version}</span></a>
      <nav class="nav">{$navHtml}</nav>
    </div>
    <div class="side-meta">
      <a href="https://github.com/prateekbhujel/zendtop" target="_blank" rel="noopener">GitHub</a>
      <a href="https://packagist.org/packages/prateekbhujel/zendtop" target="_blank" rel="noopener">Packagist</a>
      <a href="https://github.com/prateekbhujel/zendtop/releases" target="_blank" rel="noopener">Releases</a>

    </div>
  </aside>
  <main>
    {$bodyHtml}
    <footer class="site-footer">
      <span>MIT License</span>
      <a href="{$baseUrl}/agents/">Agent setup</a>
      <a href="https://github.com/prateekbhujel/zendtop/blob/main/CONTRIBUTING.md" target="_blank" rel="noopener">Contributing</a>
      <a href="https://github.com/prateekbhujel/zendtop/blob/main/SECURITY.md" target="_blank" rel="noopener">Security</a>
      <a href="mailto:prateekbhujelpb@gmail.com">prateekbhujelpb@gmail.com</a>
    </footer>
  </main>
</div>
<script>
document.querySelectorAll('[data-copy]').forEach(function(btn) {
  btn.addEventListener('click', function() {
    var code = btn.closest('.code-wrap').querySelector('code');
    function selectCode() {
      var range = document.createRange();
      range.selectNodeContents(code);
      var selection = window.getSelection();
      selection.removeAllRanges();
      selection.addRange(range);
      btn.textContent = 'Selected';
    }
    if (navigator.clipboard) {
      navigator.clipboard.writeText(code.textContent).then(function() {
        btn.textContent = 'Copied';
      }, selectCode);
    } else {
      selectCode();
    }
    setTimeout(function() { btn.textContent = 'Copy'; }, 1400);
  });
});
document.querySelectorAll('[data-tabs]').forEach(function(group) {
  var btns = group.querySelectorAll('.tab-btn');
  var panels = group.querySelectorAll('.tab-panel');
  btns.forEach(function(btn, idx) {
    btn.setAttribute('aria-pressed', String(btn.classList.contains('active')));
    btn.addEventListener('click', function() {
      btns.forEach(function(b) { b.classList.remove('active'); b.setAttribute('aria-pressed', 'false'); });
      panels.forEach(function(p) { p.classList.remove('active'); });
      btn.classList.add('active');
      btn.setAttribute('aria-pressed', 'true');
      panels[idx].classList.add('active');
    });
  });
});
</script>
</body>
</html>
HTML;
}

rmTree($outDir);
mkdir($outDir, 0755, true);

mkdir($outDir.'/demo', 0755, true);
foreach (scandir($root.'/demo') ?: [] as $entry) {
    if (str_ends_with($entry, '.png') || str_ends_with($entry, '.gif') || str_ends_with($entry, '.svg') || 'flamegraph.html' === $entry || 'diff.html' === $entry) {
        copy($root.'/demo/'.$entry, $outDir.'/demo/'.$entry);
    }
}

copy($root.'/llms.txt', $outDir.'/llms.txt');
copy($root.'/skills/zendtop/SKILL.md', $outDir.'/SKILL.md');

$install = [
    'Composer' => ['sh', "composer require --dev prateekbhujel/zendtop\nvendor/bin/zendtop serve --web"],
    'Windows' => ['powershell', "composer require --dev prateekbhujel/zendtop\n.\\vendor\\bin\\zendtop.bat serve --web"],
    'Linux / macOS' => ['sh', "curl -fsSL https://raw.githubusercontent.com/prateekbhujel/zendtop/main/install.sh | sh\nzendtop serve --web"],
    'Source' => ['sh', "git clone https://github.com/prateekbhujel/zendtop.git\ncd zendtop\nmake build\n./bin/zendtop serve --web examples/demo_web.php"],
];
$installTabs = $installPanels = '';
foreach ($install as $label => [$language, $command]) {
    $active = array_key_first($install) === $label ? ' active' : '';
    $installTabs .= '<button type="button" class="tab-btn'.$active.'">'.$label.'</button>';
    $installPanels .= '<div class="tab-panel'.$active.'">'.renderCodeBlock($language, $command).'</div>';
}

$views = [
    'Findings & EXPLAIN' => ['1-overview', 'Automatic read-only SQL EXPLAIN catches a Laravel 13 correlated subquery in a 13.9us local query before it reaches production.'],
    'Flamegraph' => ['2-flamegraph', 'Real Laravel 13 request flamegraph with one-click N+1 and SUBQ caller jump chips.'],
    'I/O Waterfall' => ['3-sql', 'Timeline of 181 SQL queries cascading from OrderController.php:31.'],
    'Classes' => ['8-classes', 'Self time and signed net memory grouped by full class name across Eloquent and app scopes.'],
    'Diff' => ['4-diff', 'Before/after comparison cutting Laravel wall time by 67.6%, SQL from 181 to 2, and plan issues from 1 to 0.'],
    'Writes & TX' => ['5-tx-diff', 'Cutting 50 queries to 1 still flags dropped audit_log inserts and an HTTP call inside a PDO transaction.'],
    'Interactive CI' => ['7-check', 'Save zendtop.json from the checkbox menu, or launch any workflow from bare zendtop.'],
];
$viewTabs = $viewPanels = '';
foreach ($views as $label => [$file, $caption]) {
    $active = array_key_first($views) === $label ? ' active' : '';
    $src = $baseUrl.'/demo/screen-'.$file.'.png';
    $viewTabs .= '<button type="button" class="tab-btn'.$active.'">'.$label.'</button>';
    $viewPanels .= '<figure class="tab-panel'.$active.'"><a href="'.$src.'"><img src="'.$src.'" alt="zendtop · '.$label.'" width="1360" height="840"></a><figcaption>'.$caption.'</figcaption></figure>';
}

$homeHtml = <<<HTML
<h1>PHP profiler for your terminal and browser</h1>
<p class="lead">Automatic SQL EXPLAIN, 1ms line sampling, O(N^2) scaling checks, worker memory leak proof, and flamegraphs. No Xdebug. Requires PHP 8.2 or newer.</p>

<div data-tabs id="install">
  <div class="tabs">{$installTabs}</div>
  {$installPanels}
</div>
<p>Open <a href="http://127.0.0.1:8000">127.0.0.1:8000</a> and inspect requests in the terminal or local browser viewer, or run bare <code>zendtop</code> for the interactive menu. <a href="{$baseUrl}/getting-started/">Setup guide</a></p>

<div data-tabs id="views">
  <div class="tabs">{$viewTabs}</div>
  {$viewPanels}
</div>
<p><a href="{$baseUrl}/demo/flamegraph.html">Open the interactive Laravel 13 report</a> · <a href="{$baseUrl}/demo/diff.html">Open before/after diff</a></p>

<p id="commands"><a href="{$baseUrl}/workflows/">Workflows</a> · <a href="{$baseUrl}/production/">PHP-FPM</a> · <a href="{$baseUrl}/ci/">CI/CD</a> · <a href="https://github.com/prateekbhujel/zendtop">GitHub</a></p>
HTML;

writeOut($outDir.'/index.html', renderLayout('Overview', 'home', $homeHtml, $baseUrl, $version));

$guides = [
    ['slug' => 'getting-started', 'title' => 'Getting started', 'file' => $root.'/docs/getting-started.md'],
    ['slug' => 'workflows', 'title' => 'Workflows', 'file' => $root.'/docs/workflows.md'],
    ['slug' => 'production', 'title' => 'Production', 'file' => $root.'/docs/production.md'],
    ['slug' => 'ci', 'title' => 'CI/CD', 'file' => $root.'/docs/ci.md'],
];

foreach ($guides as $g) {
    $md = file_get_contents($g['file']);
    if (false === $md) {
        fwrite(STDERR, "Missing doc file: {$g['file']}\n");
        exit(1);
    }
    $html = markdownToHtml($md, $baseUrl);
    writeOut($outDir.'/'.$g['slug'].'/index.html', renderLayout($g['title'], $g['slug'], $html, $baseUrl, $version));
}

$skillMd = file_get_contents($root.'/skills/zendtop/SKILL.md') ?: '';
$skillMd = preg_replace('/\A---\r?\n.*?\r?\n---\r?\n/s', '', $skillMd) ?? $skillMd;
$skillMd = preg_replace('/\A\s*#\s+[^\r\n]+\r?\n/', '', $skillMd) ?? $skillMd;
$siteOrigin = 'https://prateekbhujel.github.io/zendtop';
$agentsHeader = <<<HTML
<h1>AI agents</h1>
<p><code>zendtop run --summary</code> (and piped non-TTY runs) returns a compact ~8-12 line summary (~120 tokens) with wall and CPU time, peak memory, counts, top findings (automatic SQL <code>EXPLAIN</code> subqueries/scans/sorts, SQL N+1, Redis loops/batches, HTTP loops/chains, <code>[TX]</code> database transaction overlap, slow sessions), and top hotspots with <code>file:line</code> callsites so coding agents can measure instead of guessing. Also supports <code>zendtop scale</code>, <code>zendtop leaks</code>, and <code>--sample-only</code>.</p>
<ul>
  <li>Index: <a href="{$baseUrl}/llms.txt"><code>{$siteOrigin}/llms.txt</code></a></li>
  <li>Skill file: <a href="{$baseUrl}/SKILL.md"><code>{$siteOrigin}/SKILL.md</code></a></li>
</ul>
HTML
.renderCodeBlock('sh', "mkdir -p .claude/skills/zendtop\ncurl -fsSL {$siteOrigin}/SKILL.md -o .claude/skills/zendtop/SKILL.md");

$agentsHtml = $agentsHeader."\n".markdownToHtml($skillMd, $baseUrl);
writeOut($outDir.'/agents/index.html', renderLayout('AI agents', 'agents', $agentsHtml, $baseUrl, $version));

fwrite(STDOUT, "Built static docs site in {$outDir}\n");
