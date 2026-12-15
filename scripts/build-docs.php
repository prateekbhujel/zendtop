#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Zero-dependency static docs builder for GitHub Pages.
 * Reads docs/*.md, llms.txt, and skills/zendtop/SKILL.md into _site/.
 */

$root = dirname(__DIR__);
$outDir = $argv[1] ?? ($root.'/_site');
$baseUrl = rtrim($argv[2] ?? '/zendtop', '/');

require $root.'/src/Cli/Application.php';
$version = \ZendTop\Cli\Application::VERSION;

/** Remove directory recursively */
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
    // Protect inline code spans first
    $tokens = [];
    $text = preg_replace_callback('/`([^`]+)`/', static function (array $m) use (&$tokens): string {
        $key = "\x00CODE".count($tokens)."\x00";
        $tokens[$key] = '<code>'.escapeHtml($m[1]).'</code>';

        return $key;
    }, $text) ?? $text;

    $text = escapeHtml($text);

    // Images ![alt](url)
    $text = preg_replace_callback('/!\[([^\]]*)\]\(([^)]+)\)/', static function (array $m) use ($baseUrl): string {
        $alt = $m[1];
        $src = $m[2];
        if (!str_starts_with($src, 'http://') && !str_starts_with($src, 'https://') && !str_starts_with($src, '/')) {
            $src = $baseUrl.'/'.ltrim($src, './');
        }

        return '<img src="'.$src.'" alt="'.$alt.'" loading="lazy">';
    }, $text) ?? $text;

    // Links [label](url)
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

    // Bold and italic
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
    // Strip YAML frontmatter if present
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

        // Fenced code block
        if (preg_match('/^```([a-zA-Z0-9_-]*)\s*$/', $trim, $m)) {
            $lang = $m[1];
            $buf = [];
            $i++;
            while ($i < $count && !preg_match('/^```\s*$/', trim($lines[$i]))) {
                $buf[] = $lines[$i];
                $i++;
            }
            $i++; // closing fence
            $html[] = renderCodeBlock($lang, implode("\n", $buf));
            continue;
        }

        // Heading
        if (preg_match('/^(#{1,4})\s+(.+)$/', $trim, $m)) {
            $lvl = strlen($m[1]);
            $id = slugify($m[2]);
            $html[] = sprintf('<h%d id="%s">%s</h%d>', $lvl, $id, renderInline($m[2], $baseUrl), $lvl);
            $i++;
            continue;
        }

        // Blockquote
        if (str_starts_with($trim, '>')) {
            $qLines = [];
            while ($i < $count && str_starts_with(trim($lines[$i]), '>')) {
                $qLines[] = ltrim(substr(trim($lines[$i]), 1));
                $i++;
            }
            $html[] = '<blockquote><p>'.renderInline(implode(' ', $qLines), $baseUrl).'</p></blockquote>';
            continue;
        }

        // Table (header + separator row)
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

        // Definition list (line followed by `: definition`)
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

        // Unordered list
        if (preg_match('/^[-*]\s+(.+)$/', $trim)) {
            $items = [];
            while ($i < $count && preg_match('/^[-*]\s+(.+)$/', trim($lines[$i]), $m)) {
                $itemHtml = renderInline($m[1], $baseUrl);
                $i++;
                // Collect indented continuation or fenced code inside list item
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

        // Ordered list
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

        // Paragraph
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
        ['id' => 'workflows', 'label' => 'Real-world workflows', 'href' => $baseUrl.'/workflows/'],
        ['id' => 'production', 'label' => 'Production VPS', 'href' => $baseUrl.'/production/'],
        ['id' => 'agents', 'label' => 'AI agents & llms.txt', 'href' => $baseUrl.'/agents/'],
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
<meta name="description" content="Terminal profiler for PHP 8.2 through 8.6 built on zend_observer. Live HTTP request streaming, flamegraphs, memory allocations, and PDO/mysqli SQL N+1 detection.">
<style>
:root {
  --bg: #0d1117;
  --surface: #151b23;
  --surface-2: #1c2430;
  --border: #263040;
  --text: #d8e0ec;
  --text-bright: #f0f6fc;
  --muted: #8b949e;
  --accent: #58a6ff;
  --green: #3fb950;
  --amber: #d29922;
  --red: #f85149;
  --mono: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, "Liberation Mono", monospace;
  --sans: ui-sans-serif, -apple-system, BlinkMacSystemFont, "Segoe UI", Helvetica, Arial, sans-serif;
}
* { box-sizing: border-box; }
html, body { margin: 0; padding: 0; background: var(--bg); color: var(--text); font-family: var(--sans); font-size: 15px; line-height: 1.65; }
a { color: var(--accent); text-decoration: none; }
a:hover { text-decoration: underline; }
.shell { display: grid; grid-template-columns: 248px minmax(0, 1fr); min-height: 100vh; }
.sidebar { background: var(--surface); border-right: 1px solid var(--border); padding: 24px 18px; position: sticky; top: 0; height: 100vh; display: flex; flex-direction: column; justify-content: space-between; overflow-y: auto; }
.brand { display: flex; align-items: center; gap: 8px; font-family: var(--mono); font-weight: 700; font-size: 16px; color: var(--text-bright); margin-bottom: 20px; }
.brand:hover { text-decoration: none; }
.brand-mark { color: var(--amber); }
.ver { font-size: 11px; font-weight: 600; color: var(--muted); background: var(--surface-2); border: 1px solid var(--border); border-radius: 4px; padding: 1px 6px; margin-left: auto; }
.nav { display: flex; flex-direction: column; gap: 3px; }
.nav a { display: block; padding: 7px 10px; border-radius: 6px; color: var(--text); font-size: 14px; }
.nav a:hover { background: var(--surface-2); text-decoration: none; color: var(--text-bright); }
.nav a.active { background: rgba(88, 166, 255, 0.14); color: var(--accent); font-weight: 600; }
.side-meta { border-top: 1px solid var(--border); padding-top: 14px; margin-top: 20px; display: flex; flex-direction: column; gap: 6px; font-size: 13px; }
.side-meta a { color: var(--muted); font-family: var(--mono); font-size: 12.5px; }
.side-meta a:hover { color: var(--text-bright); }
main { padding: 38px 44px 72px; max-width: 920px; width: 100%; }
h1 { font-size: 30px; line-height: 1.25; color: var(--text-bright); margin: 0 0 14px; letter-spacing: -0.01em; }
h2 { font-size: 20px; color: var(--text-bright); margin: 34px 0 12px; padding-bottom: 6px; border-bottom: 1px solid var(--border); }
h3 { font-size: 16px; color: var(--text-bright); margin: 24px 0 8px; }
p { margin: 0 0 14px; }
ul, ol { margin: 0 0 16px; padding-left: 22px; }
li { margin-bottom: 6px; }
.li-cont { margin: 6px 0 8px; color: var(--muted); }
code { font-family: var(--mono); font-size: 13px; background: var(--surface-2); border: 1px solid var(--border); border-radius: 4px; padding: 1px 5px; color: var(--text-bright); }
.code-wrap { margin: 12px 0 18px; border: 1px solid var(--border); border-radius: 8px; background: var(--surface); overflow: hidden; }
.code-bar { display: flex; align-items: center; justify-content: space-between; padding: 5px 10px; background: var(--surface-2); border-bottom: 1px solid var(--border); font-family: var(--mono); font-size: 11.5px; color: var(--muted); }
.copy-btn { background: transparent; border: 1px solid var(--border); color: var(--text); font-family: var(--mono); font-size: 11px; padding: 2px 8px; border-radius: 4px; cursor: pointer; }
.copy-btn:hover { border-color: var(--accent); color: var(--text-bright); }
pre { margin: 0; padding: 13px 15px; overflow-x: auto; font-family: var(--mono); font-size: 13px; line-height: 1.55; }
pre code { background: none; border: none; padding: 0; color: var(--text); }
blockquote { margin: 14px 0; padding: 10px 14px; border-left: 3px solid var(--accent); background: var(--surface); border-radius: 0 6px 6px 0; color: var(--text); }
blockquote p:last-child { margin-bottom: 0; }
.table-wrap { overflow-x: auto; margin: 14px 0 20px; }
table { width: 100%; border-collapse: collapse; font-size: 14px; }
th, td { border: 1px solid var(--border); padding: 8px 11px; }
th { background: var(--surface); color: var(--text-bright); font-weight: 600; }
td { background: var(--bg); }
dl { margin: 14px 0 18px; }
dt { font-weight: 600; color: var(--text-bright); margin-top: 14px; }
dd { margin: 4px 0 0 0; padding-left: 14px; border-left: 2px solid var(--border); color: var(--muted); }
img { max-width: 100%; height: auto; border-radius: 8px; border: 1px solid var(--border); display: block; margin: 14px 0; }
.hero-lead { font-size: 16.5px; color: var(--text); margin-bottom: 18px; }
.badges { display: flex; flex-wrap: wrap; gap: 8px; margin-bottom: 20px; font-family: var(--mono); font-size: 12px; }
.badge { background: var(--surface); border: 1px solid var(--border); border-radius: 5px; padding: 3px 9px; color: var(--muted); }
.badge strong { color: var(--green); font-weight: 600; }
.tabs { display: flex; flex-wrap: wrap; gap: 6px; margin: 14px 0 0; }
.tab-btn { background: var(--surface); border: 1px solid var(--border); color: var(--muted); font-family: var(--mono); font-size: 12.5px; padding: 6px 12px; border-radius: 6px; cursor: pointer; }
.tab-btn.active { border-color: var(--accent); color: var(--text-bright); background: rgba(88, 166, 255, 0.12); }
.tab-panel { display: none; }
.tab-panel.active { display: block; }
.grid-2 { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 14px; margin: 16px 0 22px; }
.card { display: block; background: var(--surface); border: 1px solid var(--border); border-radius: 8px; padding: 14px 16px; color: var(--text); }
.card:hover { border-color: var(--accent); text-decoration: none; }
.card-title { font-weight: 600; color: var(--text-bright); margin-bottom: 4px; font-size: 15px; }
.card-desc { color: var(--muted); font-size: 13.5px; margin: 0; }
.shot-label { font-family: var(--mono); font-size: 12px; color: var(--muted); margin-top: 6px; }
.agent-box { background: var(--surface); border: 1px solid var(--border); border-radius: 8px; padding: 16px 18px; margin: 14px 0 22px; }
.agent-box p:last-child { margin-bottom: 0; }
@media (max-width: 820px) {
  .shell { grid-template-columns: 1fr; }
  .sidebar { position: static; height: auto; border-right: none; border-bottom: 1px solid var(--border); padding: 16px; }
  .nav { flex-direction: row; flex-wrap: wrap; gap: 6px; }
  .side-meta { flex-direction: row; flex-wrap: wrap; gap: 14px; margin-top: 12px; padding-top: 10px; }
  main { padding: 24px 18px 48px; }
  .grid-2 { grid-template-columns: 1fr; }
}
</style>
</head>
<body>
<div class="shell">
  <aside class="sidebar">
    <div>
      <a class="brand" href="{$baseUrl}/"><span class="brand-mark">&#9670;</span> zendtop <span class="ver">v{$version}</span></a>
      <nav class="nav">{$navHtml}</nav>
    </div>
    <div class="side-meta">
      <a href="{$baseUrl}/llms.txt">llms.txt</a>
      <a href="{$baseUrl}/SKILL.md">SKILL.md</a>
      <a href="https://github.com/prateekbhujel/zendtop" target="_blank" rel="noopener">GitHub</a>
      <a href="https://packagist.org/packages/prateekbhujel/zendtop" target="_blank" rel="noopener">Packagist</a>
      <a href="https://github.com/prateekbhujel/zendtop/releases" target="_blank" rel="noopener">Releases</a>
    </div>
  </aside>
  <main>
    {$bodyHtml}
  </main>
</div>
<script>
document.querySelectorAll('[data-copy]').forEach(function(btn) {
  btn.addEventListener('click', function() {
    var code = btn.closest('.code-wrap').querySelector('code').textContent;
    navigator.clipboard.writeText(code).then(function() {
      btn.textContent = 'Copied';
      setTimeout(function() { btn.textContent = 'Copy'; }, 1400);
    });
  });
});
document.querySelectorAll('[data-tabs]').forEach(function(group) {
  var btns = group.querySelectorAll('.tab-btn');
  var panels = group.querySelectorAll('.tab-panel');
  btns.forEach(function(btn, idx) {
    btn.addEventListener('click', function() {
      btns.forEach(function(b) { b.classList.remove('active'); });
      panels.forEach(function(p) { p.classList.remove('active'); });
      btn.classList.add('active');
      panels[idx].classList.add('active');
    });
  });
});
</script>
</body>
</html>
HTML;
}

// Clean & prepare output directory
rmTree($outDir);
mkdir($outDir, 0755, true);

// Copy demo assets
mkdir($outDir.'/demo', 0755, true);
foreach (scandir($root.'/demo') ?: [] as $entry) {
    if (str_ends_with($entry, '.png') || str_ends_with($entry, '.gif')) {
        copy($root.'/demo/'.$entry, $outDir.'/demo/'.$entry);
    }
}

// Copy raw agent files to site root
copy($root.'/llms.txt', $outDir.'/llms.txt');
copy($root.'/skills/zendtop/SKILL.md', $outDir.'/SKILL.md');

// Build Overview home page
$installTabs = '<div data-tabs>'
    .'<div class="tabs">'
    .'<button type="button" class="tab-btn active">Linux / Ubuntu / macOS</button>'
    .'<button type="button" class="tab-btn">Windows</button>'
    .'<button type="button" class="tab-btn">Composer (per-project)</button>'
    .'<button type="button" class="tab-btn">From source</button>'
    .'</div>'
    .'<div class="tab-panel active">'.renderCodeBlock('sh', "curl -fsSL https://raw.githubusercontent.com/prateekbhujel/zendtop/main/install.sh | sh\nzendtop doctor\nzendtop serve").'</div>'
    .'<div class="tab-panel">'.renderCodeBlock('powershell', "composer require --dev prateekbhujel/zendtop\n.\\vendor\\bin\\zendtop.bat doctor\n.\\vendor\\bin\\zendtop.bat serve").'</div>'
    .'<div class="tab-panel">'.renderCodeBlock('sh', "composer require --dev prateekbhujel/zendtop\n./vendor/bin/zendtop serve\n./vendor/bin/zendtop run -- php your-script.php").'</div>'
    .'<div class="tab-panel">'.renderCodeBlock('sh', "git clone https://github.com/prateekbhujel/zendtop.git\ncd zendtop\nmake test\n./bin/zendtop run -- php examples/demo_slow.php").'</div>'
    .'</div>';

$homeHtml = <<<HTML
<h1>zendtop</h1>
<p class="hero-lead">Terminal profiler for PHP 8.2 through 8.6 built on PHP's <code>zend_observer</code> C API. Records function timings, Zend heap allocations, and PDO/mysqli SQL queries with PHP callsites, then renders a live request stream, flamegraph, N+1 detector, and source view in your terminal.</p>
<div class="badges">
  <span class="badge"><strong>PHP</strong> 8.2 - 8.6</span>
  <span class="badge"><strong>OS</strong> Linux glibc · Alpine musl · macOS · Windows</span>
  <span class="badge"><strong>Zero</strong> php.ini edits locally</span>
  <span class="badge"><strong>MIT</strong> license</span>
</div>

<img src="{$baseUrl}/demo/zendtop-demo.gif" alt="zendtop interactive terminal profiler demo">

<h2 id="install">Install</h2>
<p>First run downloads the matching prebuilt C extension binary from GitHub Releases (21 targets across Linux, Alpine, macOS, and Windows NTS/TS) or compiles locally via <code>phpize</code>.</p>
{$installTabs}

<h2 id="guides">Documentation</h2>
<div class="grid-2">
  <a class="card" href="{$baseUrl}/getting-started/">
    <div class="card-title">Getting started</div>
    <p class="card-desc">Step-by-step setup for Ubuntu, Linux, macOS, and Windows, including <code>PATH</code> fixes and your first profile.</p>
  </a>
  <a class="card" href="{$baseUrl}/workflows/">
    <div class="card-title">Real-world workflows</div>
    <p class="card-desc">Find N+1 queries with <code>zendtop serve</code>, debug queue memory spikes, profile PHPUnit tests, and diff PRs.</p>
  </a>
  <a class="card" href="{$baseUrl}/production/">
    <div class="card-title">Production VPS &amp; PHP-FPM</div>
    <p class="card-desc">Gate profiling behind <code>zendtop.trigger</code> so normal traffic stays untouched while you capture a single slow request.</p>
  </a>
  <a class="card" href="{$baseUrl}/agents/">
    <div class="card-title">AI agents &amp; llms.txt</div>
    <p class="card-desc">Give Claude Code, Codex, Cursor, or Antigravity a ~300-token profiling loop instead of scanning dozens of files.</p>
  </a>
</div>

<h2 id="screenshots">Views</h2>
<div class="grid-2">
  <div>
    <img src="{$baseUrl}/demo/screen-1-overview.png" alt="Overview tab with diagnostics and source preview" loading="lazy">
    <div class="shot-label">1 · Overview (diagnostics, hotspots, live PHP source)</div>
  </div>
  <div>
    <img src="{$baseUrl}/demo/screen-2-flamegraph.png" alt="Interactive flamegraph tab" loading="lazy">
    <div class="shot-label">2 · Flamegraph (time and memory allocation modes)</div>
  </div>
  <div>
    <img src="{$baseUrl}/demo/screen-3-sql.png" alt="SQL and N+1 detective tab" loading="lazy">
    <div class="shot-label">3 · SQL &amp; N+1 detective (PDO and mysqli callsites)</div>
  </div>
  <div>
    <img src="{$baseUrl}/demo/screen-4-diff.png" alt="Before and after diff tab" loading="lazy">
    <div class="shot-label">4 · Diff (before vs after comparison)</div>
  </div>
</div>
HTML;

writeOut($outDir.'/index.html', renderLayout('Overview', 'home', $homeHtml, $baseUrl, $version));

// Build guide pages from docs/*.md
$guides = [
    ['slug' => 'getting-started', 'title' => 'Getting started', 'file' => $root.'/docs/getting-started.md'],
    ['slug' => 'workflows', 'title' => 'Real-world workflows', 'file' => $root.'/docs/workflows.md'],
    ['slug' => 'production', 'title' => 'Production VPS', 'file' => $root.'/docs/production.md'],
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

// Build AI agents page combining live raw URLs + skills/zendtop/SKILL.md
$skillMd = file_get_contents($root.'/skills/zendtop/SKILL.md') ?: '';
$skillMd = preg_replace('/\A---\r?\n.*?\r?\n---\r?\n/s', '', $skillMd) ?? $skillMd;
$skillMd = preg_replace('/\A\s*#\s+[^\r\n]+\r?\n/', '', $skillMd) ?? $skillMd;
$siteOrigin = 'https://prateekbhujel.github.io/zendtop';
$agentsHeader = <<<HTML
<h1>AI agents &amp; llms.txt</h1>
<p>When a coding agent investigates a slow PHP endpoint without a profiler, it reads dozens of files and guesses. Running <code>zendtop run --summary</code> returns ~25 lines (~300 tokens) with wall time, peak memory, top functions, and exact SQL N+1 <code>file:line</code> callsites.</p>
<div class="agent-box">
  <p><strong>Raw agent endpoints served directly from this site:</strong></p>
  <ul>
    <li>Compact index (~350 tokens): <a href="{$baseUrl}/llms.txt"><code>{$siteOrigin}/llms.txt</code></a></li>
    <li>Drop-in skill file: <a href="{$baseUrl}/SKILL.md"><code>{$siteOrigin}/SKILL.md</code></a></li>
  </ul>
  <p>Install the skill for Claude Code, Codex, Cursor, or Antigravity:</p>
HTML
.renderCodeBlock('sh', "mkdir -p .claude/skills/zendtop\ncurl -fsSL {$siteOrigin}/SKILL.md -o .claude/skills/zendtop/SKILL.md")
.'</div>';

$agentsHtml = $agentsHeader."\n".markdownToHtml($skillMd, $baseUrl);
writeOut($outDir.'/agents/index.html', renderLayout('AI agents & llms.txt', 'agents', $agentsHtml, $baseUrl, $version));

fwrite(STDOUT, "Built static docs site in {$outDir}\n");
