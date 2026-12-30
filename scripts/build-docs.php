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
        ['id' => 'agents', 'label' => 'AI agents', 'href' => $baseUrl.'/agents/'],
    ];

    $navHtml = '';
    foreach ($navItems as $item) {
        $cls = $item['id'] === $activeNav ? ' class="active"' : '';
        $navHtml .= '<a href="'.$item['href'].'"'.$cls.'>'.escapeHtml($item['label']).'</a>';
    }

    $pageTitle = 'home' === $activeNav ? 'zendtop - PHP profiler with automatic SQL EXPLAIN' : $title.' - zendtop';
    $inkCss = file_get_contents(__DIR__.'/../src/Export/assets/ink.css');

    return <<<HTML
<!DOCTYPE html>
<html lang="en" data-theme="dark">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{$pageTitle}</title>
<link rel="icon" type="image/svg+xml" href="{$baseUrl}/demo/icon.svg">
<meta name="description" content="PHP profiler that catches bad SQL plans, O(N^2) loops, and worker memory leaks before prod. Built on zend_observer.">
<script>
try {
  var saved = localStorage.getItem('zt-docs-theme');
  if (saved === 'light' || saved === 'dark') document.documentElement.setAttribute('data-theme', saved);
} catch (e) {}
</script>
<style>
{$inkCss}
:root, html[data-theme="dark"] {
  --bg: #0a0a0d;
  --surface: #111116;
  --surface-2: #17171f;
  --border: #24242d;
  --border-strong: #353543;
  --text: #dbd8e2;
  --ink: #f5f3f8;
  --muted: #8a8796;
  --accent: #e0243c;
  --accent-hover: #ff4760;
  --accent-soft: rgba(224, 36, 60, 0.13);
  --accent-border: rgba(224, 36, 60, 0.42);
  --code-bg: #15151c;
  --mono: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, "Liberation Mono", monospace;
  --sans: ui-sans-serif, -apple-system, BlinkMacSystemFont, "Segoe UI", Helvetica, Arial, sans-serif;
}
html[data-theme="light"] {
  --bg: #fbfaf9;
  --surface: #f4f2f0;
  --surface-2: #ebe8e5;
  --border: #e1ddda;
  --border-strong: #cdc7c2;
  --text: #27252b;
  --ink: #100f13;
  --muted: #65606c;
  --accent: #c41a31;
  --accent-hover: #9d1225;
  --accent-soft: rgba(196, 26, 49, 0.08);
  --accent-border: rgba(196, 26, 49, 0.34);
  --code-bg: #efeae7;
}
* { box-sizing: border-box; }
html { border-top: 2px solid var(--accent); }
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
a { color: var(--accent-hover); text-decoration: none; }
a:hover { text-decoration: underline; }
.shell {
  max-width: 1100px;
  margin: 0 auto;
  display: grid;
  grid-template-columns: 218px minmax(0, 1fr);
  min-height: calc(100vh - 2px);
}
.sidebar {
  border-right: 1px solid var(--border);
  padding: 28px 20px;
  position: sticky;
  top: 0;
  height: calc(100vh - 2px);
  display: flex;
  flex-direction: column;
  justify-content: space-between;
  overflow-y: auto;
}
.brand-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  margin-bottom: 24px;
}
.brand {
  display: flex;
  align-items: center;
  gap: 8px;
  font-family: var(--mono);
  font-weight: 700;
  font-size: 16px;
  letter-spacing: -0.02em;
  color: var(--ink);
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
  font-family: var(--mono);
  font-size: 11px;
  font-weight: 600;
  color: var(--accent-hover);
  background: var(--accent-soft);
  border: 1px solid var(--accent-border);
  border-radius: 4px;
  padding: 1px 6px;
}
.nav {
  display: flex;
  flex-direction: column;
  gap: 2px;
}
.nav a {
  display: block;
  padding: 6px 0 6px 11px;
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
  background: linear-gradient(90deg, var(--accent-soft), transparent);
}
.side-meta {
  border-top: 1px solid var(--border);
  padding-top: 14px;
  margin-top: 24px;
  display: flex;
  flex-direction: column;
  gap: 6px;
  font-size: 13px;
}
.side-meta a {
  color: var(--muted);
  font-family: var(--mono);
  font-size: 12.5px;
}
.side-meta a:hover { color: var(--ink); text-decoration: none; }
.theme-btn {
  margin-top: 8px;
  align-self: flex-start;
  background: var(--surface);
  border: 1px solid var(--border);
  border-radius: 4px;
  color: var(--muted);
  font-family: var(--mono);
  font-size: 11.5px;
  padding: 4px 9px;
  cursor: pointer;
}
.theme-btn:hover { color: var(--ink); border-color: var(--accent-border); }
main {
  padding: 36px 44px 60px;
  min-width: 0;
  overflow-wrap: anywhere;
  max-width: 880px;
  width: 100%;
}
.kicker {
  font-family: var(--mono);
  font-size: 11.5px;
  font-weight: 600;
  letter-spacing: 0.08em;
  text-transform: uppercase;
  color: var(--accent-hover);
  margin: 0 0 10px;
}
h1 {
  font-size: 30px;
  line-height: 1.2;
  color: var(--ink);
  margin: 0 0 12px;
  letter-spacing: -0.025em;
}
h2 {
  font-size: 19px;
  color: var(--ink);
  margin: 36px 0 12px;
  padding-bottom: 7px;
  border-bottom: 1px solid var(--border);
  letter-spacing: -0.015em;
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
  border: 1px solid var(--border);
  border-radius: 3px;
  padding: 1px 5px;
  color: var(--ink);
}
kbd {
  font-family: var(--mono);
  font-size: 12px;
  background: var(--surface-2);
  border: 1px solid var(--border-strong);
  border-radius: 3px;
  padding: 1px 5px;
  color: var(--ink);
}
.code-wrap {
  margin: 10px 0 18px;
  border: 1px solid var(--border);
  border-left: 2px solid var(--accent);
  border-radius: 4px;
  background: var(--surface);
  overflow: hidden;
}
.code-bar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 5px 12px;
  background: var(--surface-2);
  border-bottom: 1px solid var(--border);
  font-family: var(--mono);
  font-size: 11.5px;
  color: var(--muted);
}
.copy-btn {
  background: transparent;
  border: 1px solid transparent;
  border-radius: 3px;
  color: var(--muted);
  font-family: var(--mono);
  font-size: 11.5px;
  padding: 2px 6px;
  cursor: pointer;
}
.copy-btn:hover { color: var(--ink); border-color: var(--border-strong); }
pre {
  margin: 0;
  padding: 13px 14px;
  overflow-x: auto;
  font-family: var(--mono);
  font-size: 13px;
  line-height: 1.55;
}
pre code {
  background: none;
  border: none;
  padding: 0;
  color: var(--ink);
}
blockquote {
  margin: 14px 0;
  padding: 8px 14px;
  background: var(--surface);
  border-left: 2px solid var(--accent);
  border-radius: 0 4px 4px 0;
  color: var(--muted);
}
blockquote p:last-child { margin-bottom: 0; }
.table-wrap { overflow-x: auto; margin: 14px 0 20px; }
table { width: 100%; border-collapse: collapse; font-size: 14px; }
th, td { border-bottom: 1px solid var(--border); padding: 9px 10px; vertical-align: top; }
th { color: var(--ink); font-weight: 600; text-align: left; background: var(--surface); }
dl { margin: 14px 0 18px; }
dt { font-weight: 600; color: var(--ink); margin-top: 14px; }
dd { margin: 4px 0 0 0; padding-left: 14px; border-left: 2px solid var(--accent); color: var(--muted); }
img {
  max-width: 100%;
  height: auto;
  border-radius: 4px;
  border: 1px solid var(--border);
  display: block;
  margin: 14px 0;
}
.intro {
  font: 700 clamp(26px, 3.1vw, 39px)/1.3 var(--mono);
  letter-spacing: -.065em;
  margin-bottom: 16px;
}
.lead {
  font: 15px/1.7 var(--mono);
  color: var(--text);
  max-width: 78ch;
  margin-bottom: 22px;
}
.sample {
  margin: 32px 0 26px;
  font: 13px/1.5 var(--mono);
  font-variant-numeric: tabular-nums;
}
.sample h2 {
  display: flex;
  align-items: baseline;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 6px 12px;
  margin: 0 0 8px;
  font: 600 15px/1.5 var(--mono);
}
.sample h2 a { font-size: 13px; font-weight: 500; }
.sample-line {
  display: grid;
  align-items: center;
  grid-template-columns: 13ch 1fr 10ch 10ch;
  gap: 14px;
  padding: 6px 0;
  text-align: right;
}
.sample-line > :first-child { text-align: left; }
.sample-line b { color: var(--ink); }
.sample-head { color: var(--muted); font-size: inherit; }
.sample-head > :nth-child(2) { text-align: left; }
.sample-line .ink-meter { height: 14px; }
@media (max-width: 600px) {
  .sample { font-size: 12px; }
  .sample-line { grid-template-columns: 1fr 9ch 9ch; gap: 6px; }
  .sample-line .ink-meter { grid-column: 1/-1; grid-row: 2; height: 9px; }
  .sample-head > :nth-child(2) { display: none; }
}
.card-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 20px 30px;
  margin: 22px 0 26px;
}
.card {
  border-top: 1px solid var(--border-strong);
  padding-top: 12px;
}
.card-tag {
  font-family: var(--mono);
  font-size: 11px;
  font-weight: 700;
  letter-spacing: 0.06em;
  color: var(--accent-hover);
  text-transform: uppercase;
  margin-bottom: 4px;
}
.card h3 {
  margin: 0 0 5px;
  font-size: 15px;
  color: var(--ink);
}
.card p {
  margin: 0;
  font-size: 13.5px;
  color: var(--muted);
  line-height: 1.5;
}
.cta-row {
  display: flex;
  flex-wrap: wrap;
  gap: 10px;
  margin: 16px 0 22px;
}
.cta-primary, .cta-secondary {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  font-family: var(--mono);
  font-size: 13px;
  font-weight: 600;
  padding: 8px 14px;
  border-radius: 4px;
  text-decoration: none;
}
.cta-primary {
  background: var(--accent);
  color: #ffffff;
  border: 1px solid var(--accent);
}
.cta-primary:hover { background: var(--accent-hover); border-color: var(--accent-hover); text-decoration: none; }
.cta-secondary {
  background: var(--surface);
  color: var(--ink);
  border: 1px solid var(--border-strong);
}
.cta-secondary:hover { border-color: var(--accent); color: var(--ink); text-decoration: none; }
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
  padding: 7px 2px;
  color: var(--muted);
  font-family: var(--mono);
  font-size: 13px;
  cursor: pointer;
}
.tab-btn:hover { color: var(--ink); }
.tab-btn.active {
  color: var(--ink);
  font-weight: 600;
}
.tab-panel { display: none; }
.tab-panel.active { display: block; }
figure { margin: 16px 0 24px; }
figure img { width: 100%; margin: 0; border-color: var(--border-strong); }
figcaption { margin-top: 8px; font-size: 13.5px; color: var(--muted); }
.tab-btn:focus-visible, a:focus-visible, .copy-btn:focus-visible, .theme-btn:focus-visible { outline: 2px solid var(--accent); outline-offset: 2px; }
.site-footer {
  margin-top: 52px;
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
  .shell { grid-template-columns: minmax(0, 1fr); width: 100%; overflow-x: clip; }
  .sidebar {
    position: static;
    height: auto;
    min-width: 0;
    width: 100%;
    border-right: none;
    border-bottom: 1px solid var(--border);
    padding: 16px 18px;
  }
  .brand-row { margin-bottom: 10px; }
  .nav { flex-direction: row; flex-wrap: wrap; gap: 6px 14px; }
  .nav a { border-left: none; padding: 3px 0; background: none; }
  .nav a.active { border-left: none; color: var(--accent-hover); background: none; }
  .side-meta { position: absolute; top: 15px; right: 18px; margin: 0; padding: 0; border: 0; }
  .side-meta a { display: none; }
  .sidebar { position: relative; }
  .brand-row { justify-content: flex-start; gap: 14px; }
  main { padding: 24px 18px 40px; max-width: 100%; }
  h1 { font-size: 24px; }
  .card-grid { grid-template-columns: minmax(0, 1fr); }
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
      <div class="brand-row">
        <a class="brand" href="{$baseUrl}/"><img class="brand-icon" src="{$baseUrl}/demo/icon.svg" alt="" width="24" height="24"><span>zend<span class="brand-accent">top</span></span></a>
        <span class="ver">v{$version}</span>
      </div>
      <nav class="nav">{$navHtml}</nav>
    </div>
    <div class="side-meta">
      <a href="https://github.com/prateekbhujel/zendtop" target="_blank" rel="noopener">GitHub</a>
      <a href="https://packagist.org/packages/prateekbhujel/zendtop" target="_blank" rel="noopener">Packagist</a>
      <a href="https://github.com/prateekbhujel/zendtop/releases" target="_blank" rel="noopener">Releases</a>
      <button type="button" class="theme-btn" id="theme-toggle">Light mode</button>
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
(function() {
  var btn = document.getElementById('theme-toggle');
  if (!btn) return;
  function sync() {
    var cur = document.documentElement.getAttribute('data-theme') || 'dark';
    btn.textContent = cur === 'dark' ? 'Light mode' : 'Dark mode';
  }
  sync();
  btn.addEventListener('click', function() {
    var cur = document.documentElement.getAttribute('data-theme') || 'dark';
    var next = cur === 'dark' ? 'light' : 'dark';
    document.documentElement.setAttribute('data-theme', next);
    try { localStorage.setItem('zt-docs-theme', next); } catch (e) {}
    sync();
  });
})();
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
<p class="kicker">PHP 8.2 to 8.6 · zend_observer · MIT</p>
<h1 class="intro">See where PHP <mark class="ink-mark">spends its time.</mark></h1>
<p class="lead">Trace a request from a slow SQL query back to the PHP line that called it. Inspect the flamegraph in your terminal or browser, then check the fix in CI.</p>

<div data-tabs id="install">
  <div class="tabs">{$installTabs}</div>
  {$installPanels}
</div>
<p>Visit <a href="http://127.0.0.1:8000">127.0.0.1:8000</a> to capture a request. <a href="{$baseUrl}/getting-started/">Getting started guide</a></p>

<section class="sample" aria-label="Laravel 13 example">
  <h2>Laravel 13 · GET /orders/report <a href="{$baseUrl}/demo/diff.html">Inspect the diff ↗</a></h2>
  <div class="sample-line sample-head"><span>Metric</span><span>After / before</span><span>Before</span><span>After</span></div>
  <div class="sample-line"><span>Wall time</span><span class="ink-meter" aria-hidden="true" style="--share:32.43%"></span><span>20.13 ms</span><b>6.53 ms</b></div>
  <div class="sample-line"><span>SQL time</span><span class="ink-meter" aria-hidden="true" style="--share:4.83%"></span><span>763.2 µs</span><b>36.9 µs</b></div>
  <div class="sample-line"><span>SQL queries</span><span class="ink-meter" aria-hidden="true" style="--share:1.10%"></span><span>181</span><b>2</b></div>
</section>

<div class="card-grid">
  <div class="card">
    <div class="card-tag">SUBQ · SCAN · SORT</div>
    <h3>Read the query plan</h3>
    <p>See which tables SQLite, MySQL or PostgreSQL scanned and which indexes it used. Follow a query back to its caller.</p>
  </div>
  <div class="card">
    <div class="card-tag">scale · leaks</div>
    <h3>Test larger workloads</h3>
    <p>Compare query counts as your input grows. Track memory across jobs to see what a worker keeps after garbage collection.</p>
  </div>
  <div class="card">
    <div class="card-tag">--lines · --sample-only</div>
    <h3>Find the busiest lines</h3>
    <p>Sample the PHP stack inside a long function. Switch to sample-only mode when you can skip individual calls and I/O events.</p>
  </div>
  <div class="card">
    <div class="card-tag">TUI · Web UI · Agents</div>
    <h3>Check a change</h3>
    <p>Compare two requests, share an offline report or give a coding agent the short summary. Set query and time budgets in CI.</p>
  </div>
</div>

<div data-tabs id="views">
  <div class="tabs">{$viewTabs}</div>
  {$viewPanels}
</div>

<div class="cta-row">
  <a class="cta-primary" href="{$baseUrl}/demo/flamegraph.html">Open interactive Laravel 13 report</a>
  <a class="cta-secondary" href="{$baseUrl}/demo/diff.html">Open before/after diff</a>
</div>

<p id="commands"><a href="{$baseUrl}/workflows/">Workflows</a> · <a href="{$baseUrl}/production/">PHP-FPM &amp; workers</a> · <a href="{$baseUrl}/ci/">CI/CD gates</a> · <a href="{$baseUrl}/agents/">AI agents</a></p>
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
<p><code>zendtop run --summary</code> (and piped non-TTY runs) returns a compact ~8-12 line summary (~120 tokens) with wall, exec (wall minus compile), and CPU time, peak memory, counts, top findings (automatic SQL <code>EXPLAIN</code> subqueries/scans/sorts, SQL N+1, cross-callsite <code>[XDUP]</code> reads, Redis loops/batches/streams, HTTP loops/chains, <code>[TX]</code> database transaction overlap, slow sessions), and top hotspots with <code>file:line</code> callsites so coding agents can measure instead of guessing. Also supports <code>zendtop request</code> for single-shot HTTP routes, non-TTY <code>--tab=overview|sql|flame</code>, <code>--json</code>, <code>--app-log</code>/<code>--quiet-app</code>, <code>zendtop check --exclude-file</code>/<code>--only-under</code>, <code>zendtop scale</code>, <code>zendtop leaks</code>, <code>--redis-streams</code>, and <code>--sample-only</code>.</p>
<ul>
  <li>Index: <a href="{$baseUrl}/llms.txt"><code>{$siteOrigin}/llms.txt</code></a></li>
  <li>Skill file: <a href="{$baseUrl}/SKILL.md"><code>{$siteOrigin}/SKILL.md</code></a></li>
</ul>
HTML
.renderCodeBlock('sh', "mkdir -p .claude/skills/zendtop\ncurl -fsSL {$siteOrigin}/SKILL.md -o .claude/skills/zendtop/SKILL.md");

$agentsHtml = $agentsHeader."\n".markdownToHtml($skillMd, $baseUrl);
writeOut($outDir.'/agents/index.html', renderLayout('AI agents', 'agents', $agentsHtml, $baseUrl, $version));

fwrite(STDOUT, "Built static docs site in {$outDir}\n");
