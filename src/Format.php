<?php

declare(strict_types=1);

namespace ZendTop;

final class Format
{
    public static function ns(int|float $ns): string
    {
        $abs = abs((float) $ns);
        $sign = $ns < 0 ? '-' : '';

        if ($abs >= 1_000_000_000) {
            return sprintf('%s%.2fs', $sign, $abs / 1_000_000_000);
        }
        if ($abs >= 1_000_000) {
            return sprintf('%s%.2fms', $sign, $abs / 1_000_000);
        }
        if ($abs >= 1_000) {
            return sprintf('%s%.1fus', $sign, $abs / 1_000);
        }

        return sprintf('%s%dns', $sign, (int) round($abs));
    }

    public static function bytes(int|float $bytes): string
    {
        $abs = abs((float) $bytes);
        $sign = $bytes < 0 ? '-' : '';

        if ($abs >= 1024 * 1024 * 1024) {
            return sprintf('%s%.2f GB', $sign, $abs / (1024 * 1024 * 1024));
        }
        if ($abs >= 1024 * 1024) {
            return sprintf('%s%.2f MB', $sign, $abs / (1024 * 1024));
        }
        if ($abs >= 1024) {
            return sprintf('%s%.1f KB', $sign, $abs / 1024);
        }

        return sprintf('%s%d B', $sign, (int) round($abs));
    }

    public static function pct(int|float $part, int|float $total): string
    {
        if ($total <= 0) {
            return '0.0%';
        }

        return sprintf('%.1f%%', ($part / $total) * 100.0);
    }

    public static function deltaPct(int|float $before, int|float $after): string
    {
        if ($before == 0) {
            return $after == 0 ? '0.0%' : 'new';
        }
        $pct = (($after - $before) / abs((float) $before)) * 100.0;

        return abs($pct) < 0.05 ? '0.0%' : sprintf('%+.1f%%', $pct);
    }

    public static function count(int $n): string
    {
        return number_format($n);
    }

    public static function strLen(string $s): int
    {
        if (\function_exists('mb_strlen')) {
            return mb_strlen($s, 'UTF-8');
        }
        $n = @preg_match_all('/./us', $s);

        return false !== $n ? $n : \strlen($s);
    }

    public static function strSub(string $s, int $start, ?int $length = null): string
    {
        if (\function_exists('mb_substr')) {
            return mb_substr($s, $start, $length, 'UTF-8');
        }
        $chars = @preg_split('//u', $s, -1, \PREG_SPLIT_NO_EMPTY);
        if (!\is_array($chars)) {
            return null === $length ? substr($s, $start) : substr($s, $start, $length);
        }

        return implode('', \array_slice($chars, $start, $length));
    }

    /** @var array<string, string|null> */
    private static array $bladePathCache = [];

    /** @var array<string, array{name: string, debugInfo: array<int, int>, sourceFile: ?string}|null> */
    private static array $twigCache = [];

    public static function truncate(string $s, int $max): string
    {
        if ($max <= 0) {
            return '';
        }
        if (self::strLen($s) <= $max) {
            return $s;
        }
        if ($max <= 1) {
            return self::strSub($s, 0, $max);
        }

        return self::strSub($s, 0, $max - 1).'…';
    }

    /**
     * Shortens a `file.php:123` location to fit $max characters while preserving the `:line` suffix.
     */
    public static function truncateLocation(string $loc, int $max): string
    {
        if ($max <= 0) {
            return '';
        }
        if (self::strLen($loc) <= $max) {
            return $loc;
        }
        if (1 === preg_match('/^(.+)(:\d+)$/', $loc, $m)) {
            $file = $m[1];
            $lineSuffix = $m[2];
            $suffixLen = self::strLen($lineSuffix);
            $fileBudget = $max - $suffixLen;
            if ($fileBudget >= 6) {
                $inner = $fileBudget - 1; // reserve 1 char for ellipsis
                $head = (int) ceil($inner * 0.6);
                $tail = $inner - $head;
                $fileLen = self::strLen($file);
                if ($tail > 0 && $head + $tail < $fileLen) {
                    return self::strSub($file, 0, $head).'…'.self::strSub($file, $fileLen - $tail).$lineSuffix;
                }

                return self::strSub($file, 0, $inner).'…'.$lineSuffix;
            }
            if ($fileBudget >= 2) {
                return self::strSub($file, 0, $fileBudget - 1).'…'.$lineSuffix;
            }
        }

        return self::truncate($loc, $max);
    }

    public static function reportLabel(string $label): string
    {
        $label = self::sanitizeText($label);
        $path = str_replace('\\', '/', $label);

        if (preg_match('~^(?:https?:)?//~i', $path)) {
            return basename(parse_url($path, \PHP_URL_PATH) ?: '') ?: '[request]';
        }

        return str_starts_with($path, '/') || preg_match('~^[a-z]:/~i', $path)
            ? basename(substr($path, 0, strcspn($path, '?#')))
            : $label;
    }

    /**
     * Normalizes noisy PHP 8.4+ closure names and strips absolute paths from anonymous classes / closures:
     * `App\OrderService::{closure:App\OrderService::build():156}` -> `App\OrderService::build(){:156}`
     * `class@anonymous\0/abs/path/Order.php:14$0::run` -> `class@anonymous (Order.php:14)::run`
     * `{closure:/abs/path/file.php:12}` -> `{closure:file.php:12}`
     */
    public static function cleanFuncName(string $name): string
    {
        if (str_starts_with($name, '{main:')) {
            return '{main}';
        }
        if (str_contains($name, '@anonymous')) {
            $name = preg_replace_callback(
                '/([A-Za-z0-9_\\\\]*@anonymous)(?:\x00|\s*)((?:[A-Za-z]:)?[\/\\\\][^:\x00]+):(\d+)(?:\$[0-9a-f]+)?/',
                static fn (array $m): string => $m[1].' ('.basename(str_replace('\\', '/', $m[2])).':'.$m[3].')',
                $name,
            ) ?? $name;
        }
        if (str_contains($name, '::{closure:')) {
            $pos = strpos($name, '::{closure:');
            if (false !== $pos) {
                $scope = substr($name, 0, $pos);
                $inner = substr($name, $pos + 11);
                if (str_ends_with($inner, '}')) {
                    $inner = substr($inner, 0, -1);
                }
                if (str_starts_with($inner, $scope.'::')) {
                    $rest = substr($inner, \strlen($scope) + 2);
                    if (preg_match('/^(.+?\(\)):(\d+)$/', $rest, $m)) {
                        return $scope.'::'.$m[1].'{:'.$m[2].'}';
                    }

                    return $scope.'::{'.$rest.'}';
                }
            }
        }
        if (str_contains($name, '{closure:')) {
            $name = preg_replace_callback(
                '/\{closure:((?:[A-Za-z]:)?[^:}]+(?:[\/\\\\][^:}]+)+):(\d+)\}/',
                static fn (array $m): string => '{closure:'.basename(str_replace('\\', '/', $m[1])).':'.$m[2].'}',
                $name,
            ) ?? $name;
        }

        return $name;
    }

    /**
     * Shortens long PHP class/method names for fixed-width tables while preserving the method name:
     * 1. Strips namespace prefix (`Illuminate\Database\Eloquent\Builder::getModels` -> `Builder::getModels`).
     * 2. If still too long and contains `::`, trims the class side before trimming the method name.
     */
    public static function shortName(string $name, int $max): string
    {
        if ($max <= 0) {
            return '';
        }
        $clean = self::cleanFuncName($name);
        if (self::strLen($clean) <= $max) {
            return $clean;
        }

        // Strip namespace before `::` (or leading namespace on a function)
        $sep = strpos($clean, '::');
        if (false !== $sep) {
            $cls = substr($clean, 0, $sep);
            $meth = substr($clean, $sep + 2);
            $lastNs = strrpos($cls, '\\');
            if (false !== $lastNs) {
                $cls = substr($cls, $lastNs + 1);
            }
            $short = $cls.'::'.$meth;
            if (self::strLen($short) <= $max) {
                return $short;
            }

            // Keep full method name when there is enough room for >= 4 chars of class prefix
            $methLen = self::strLen($meth);
            $clsBudget = $max - $methLen - 3; // `…::`
            if ($clsBudget >= 4) {
                return self::strSub($cls, 0, $clsBudget).'…::'.$meth;
            }

            return self::truncate($meth, $max);
        }

        $lastNs = strrpos($clean, '\\');
        if (false !== $lastNs) {
            $tail = substr($clean, $lastNs + 1);
            if ('' !== $tail) {
                return self::truncate($tail, $max);
            }
        }

        return self::truncate($clean, $max);
    }

    public static function signedBytes(int $bytes): string
    {
        if (0 === $bytes) {
            return '0 B';
        }

        return ($bytes > 0 ? '+' : '').self::bytes($bytes);
    }

    /**
     * Strips ANSI/OSC escape sequences and C0/C1 control characters from untrusted text
     * before displaying it in a terminal, window title, or Markdown report.
     */
    public static function sanitizeText(string $s): string
    {
        if ('' === $s || 1 !== preg_match('/[\x00-\x1F\x7F]|\xC2[\x80-\x9F]/', $s)) {
            return $s;
        }

        // Remove OSC (ESC ] ... BEL/ST), CSI (ESC [ ... or C1 0x9B ...), and 2-byte ESC sequences
        $s = preg_replace('/\e\][^\x07\e]*(?:\x07|\e\\\\)?|\e\[[0-?]*[ -\/]*[@-~]|\xC2\x9B[0-?]*[ -\/]*[@-~]|\e[@-Z\\\\-_]/', '', $s) ?? $s;
        $s = str_replace(["\r\n", "\r", "\n", "\t"], ' ', $s);

        return preg_replace('/[\x00-\x1F\x7F]|\xC2[\x80-\x9F]/', '', $s) ?? $s;
    }

    /**
     * Resolves a Laravel compiled Blade view file (storage/framework/views/<hash>.php)
     * back to its original template name using Laravel's trailing PATH comment.
     */
    public static function bladeViewPath(string $file): ?string
    {
        if ('' === $file || !str_ends_with($file, '.php')) {
            return null;
        }
        if (!str_contains($file, '/views/') && !str_contains($file, '\\views\\')) {
            return null;
        }
        if (\array_key_exists($file, self::$bladePathCache)) {
            return self::$bladePathCache[$file];
        }
        if (\count(self::$bladePathCache) >= 64) {
            array_shift(self::$bladePathCache);
        }

        if (!is_file($file) || !is_readable($file)) {
            return self::$bladePathCache[$file] = null;
        }

        $fp = @fopen($file, 'rb');
        if (false === $fp) {
            return self::$bladePathCache[$file] = null;
        }
        $size = (int) (fstat($fp)['size'] ?? 0);
        if ($size > 512) {
            fseek($fp, -512, \SEEK_END);
        }
        $tail = (string) fread($fp, 512);
        fclose($fp);

        if (!preg_match('/\/\*\*PATH\s+(.+?)\s+ENDPATH\*\*\//', $tail, $m)) {
            return self::$bladePathCache[$file] = null;
        }

        $orig = str_replace('\\', '/', trim($m[1]));
        $pos = strpos($orig, '/resources/views/');
        $label = false !== $pos ? substr($orig, $pos + \strlen('/resources/views/')) : basename($orig);

        return self::$bladePathCache[$file] = '' !== $label ? $label : null;
    }

    /**
     * Resolves a compiled Twig template (__TwigTemplate_*) back to its template name,
     * mapped original Twig line number, and optional source file path on disk.
     *
     * @return array{name: string, line: int, sourceFile: ?string}|null
     */
    public static function twigTemplateCallsite(string $file, int $compiledLine): ?array
    {
        if ('' === $file || !str_ends_with($file, '.php')) {
            return null;
        }

        if (!\array_key_exists($file, self::$twigCache)) {
            if (\count(self::$twigCache) >= 64) {
                array_shift(self::$twigCache);
            }
            self::$twigCache[$file] = self::parseCompiledTwig($file);
        }

        $info = self::$twigCache[$file];
        if (null === $info) {
            return null;
        }

        $twigLine = 0;
        if ($compiledLine > 0 && [] !== $info['debugInfo']) {
            foreach ($info['debugInfo'] as $phpLn => $srcLn) {
                if ($compiledLine >= $phpLn) {
                    $twigLine = $srcLn;
                    break;
                }
            }
        }

        return [
            'name' => $info['name'],
            'line' => $twigLine,
            'sourceFile' => $info['sourceFile'],
        ];
    }

    /** @return array{name: string, debugInfo: array<int, int>, sourceFile: ?string}|null */
    private static function parseCompiledTwig(string $file): ?array
    {
        if (!is_file($file) || !is_readable($file) || (int) filesize($file) > 1_000_000) {
            return null;
        }

        $src = @file_get_contents($file);
        if (!\is_string($src) || !str_contains($src, 'class __TwigTemplate_')) {
            return null;
        }

        $name = null;
        if (preg_match('/\/\*\s*(.+?)\s*\*\/\s*\r?\nclass\s+__TwigTemplate_/', $src, $m)) {
            $name = trim($m[1]);
        } elseif (preg_match('/function\s+getTemplateName\s*\(\)[^\{]*\{\s*return\s+["\']([^"\']+)["\']/', $src, $m)) {
            $name = trim($m[1]);
        }
        if (null === $name || '' === $name) {
            return null;
        }

        /** @var array<int, int> $debugInfo */
        $debugInfo = [];
        if (preg_match('/function\s+getDebugInfo\s*\(\)[^\{]*\{\s*return\s+(?:array\s*\(|\[)([^;\)]+)/s', $src, $dm)) {
            if (preg_match_all('/(\d+)\s*=>\s*(\d+)/', $dm[1], $pairs, \PREG_SET_ORDER)) {
                foreach ($pairs as $pair) {
                    $debugInfo[(int) $pair[1]] = (int) $pair[2];
                }
                krsort($debugInfo, \SORT_NUMERIC);
            }
        }

        $sourceFile = null;
        if (preg_match('/new\s+Source\s*\(.*,\s*"'.preg_quote($name, '/').'"\s*,\s*"((?:[^"\\\\]|\\\\.)+)"\s*\)/s', $src, $sm)) {
            $cand = stripcslashes($sm[1]);
            if (is_file($cand) && is_readable($cand)) {
                $sourceFile = $cand;
            }
        }

        return [
            'name' => $name,
            'debugInfo' => $debugInfo,
            'sourceFile' => $sourceFile,
        ];
    }
}
