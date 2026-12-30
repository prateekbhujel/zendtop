<?php

declare(strict_types=1);

namespace ZendTop\Cli;

use ZendTop\Format;
use ZendTop\Profile\ProfileChecker;

final class ConfigLoader
{
    public const FILENAME = 'zendtop.json';
    private const ALLOWED_SECTIONS = ['check', 'compare', 'apps'];

    /**
     * Load check or compare rules from zendtop.json in the given directory (defaults to cwd).
     * Returns null when zendtop.json does not exist or has no rules for the requested mode.
     *
     * @return array<string, mixed>|null
     */
    public static function loadRulesFromCwd(bool $baselineMode, ?string $dir = null): ?array
    {
        $base = $dir ?? (getcwd() ?: '.');
        $path = rtrim($base, "\\/").\DIRECTORY_SEPARATOR.self::FILENAME;
        $decoded = self::readConfig($path);
        if (null === $decoded) {
            return null;
        }

        $section = $baselineMode ? 'compare' : 'check';
        $rawRules = $decoded[$section] ?? null;
        if (null === $rawRules) {
            return null;
        }
        if (!\is_array($rawRules) || ([] !== $rawRules && array_is_list($rawRules))) {
            throw new \RuntimeException("Invalid \"{$section}\" section in {$path}: expected an object.");
        }
        if ([] === $rawRules) {
            return null;
        }

        return self::parseRuleMap($rawRules, $baselineMode, $path);
    }

    /**
     * Load named project/app watch directories from the "apps" section of zendtop.json.
     * Relative paths resolve against the directory containing zendtop.json.
     *
     * @return array<string, string>
     */
    public static function loadAppsFromCwd(?string $dir = null): array
    {
        $base = $dir ?? (getcwd() ?: '.');
        $path = rtrim($base, "\\/").\DIRECTORY_SEPARATOR.self::FILENAME;
        $decoded = self::readConfig($path);
        if (null === $decoded || !isset($decoded['apps'])) {
            return [];
        }
        $rawApps = $decoded['apps'];
        if (!\is_array($rawApps) || ([] !== $rawApps && array_is_list($rawApps))) {
            throw new \RuntimeException("Invalid \"apps\" section in {$path}: expected an object mapping app names to directories.");
        }

        return self::parseAppMap($rawApps, $base, $path);
    }

    /**
     * @param array<mixed, mixed> $rawApps
     * @return array<string, string>
     */
    public static function parseAppMap(array $rawApps, string $baseDir, string $path = self::FILENAME): array
    {
        $apps = [];
        foreach ($rawApps as $name => $dirPath) {
            if (!\is_string($name)) {
                throw new \RuntimeException("Invalid app name in {$path}: expected non-empty string.");
            }
            $cleanName = trim(Format::sanitizeText($name));
            if ('' === $cleanName || Format::strLen($cleanName) > 48) {
                throw new \RuntimeException("Invalid app name \"{$cleanName}\" in {$path}: must be 1 to 48 characters.");
            }
            if (!\is_string($dirPath) || '' === trim($dirPath)) {
                throw new \RuntimeException("Invalid directory for apps.{$cleanName} in {$path}: expected non-empty path string.");
            }
            $apps[$cleanName] = self::resolvePath(trim($dirPath), $baseDir);
        }

        return $apps;
    }

    /**
     * @param array<string, string> $apps
     */
    public static function writeApps(string $path, array $apps): void
    {
        if ([] === $apps) {
            throw new \RuntimeException('At least one app directory is required.');
        }
        $baseDir = \dirname($path);
        self::parseAppMap($apps, $baseDir, $path);

        $data = [];
        if (is_file($path)) {
            $data = self::readConfig($path) ?? [];
        }
        $cleanApps = [];
        foreach ($apps as $name => $dirPath) {
            $cleanApps[trim(Format::sanitizeText($name))] = trim($dirPath);
        }
        $data['apps'] = $cleanApps;

        $payload = json_encode(
            $data,
            \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR,
        )."\n";

        if (\strlen($payload) !== @file_put_contents($path, $payload)) {
            throw new \RuntimeException("Could not write {$path}.");
        }
    }

    /** @return array<string, mixed>|null */
    private static function readConfig(string $path): ?array
    {
        if (!is_file($path)) {
            return null;
        }

        $raw = @file_get_contents($path);
        if (!\is_string($raw)) {
            throw new \RuntimeException("Unable to read {$path}.");
        }

        try {
            $decoded = json_decode($raw, true, 16, \JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \RuntimeException("Invalid JSON in {$path}: {$e->getMessage()}");
        }

        if (!\is_array($decoded) || array_is_list($decoded)) {
            throw new \RuntimeException("Invalid {$path}: expected a JSON object.");
        }

        foreach (array_keys($decoded) as $topKey) {
            if (!\in_array($topKey, self::ALLOWED_SECTIONS, true)) {
                throw new \RuntimeException("Unknown section \"{$topKey}\" in {$path}. Expected \"check\", \"compare\", or \"apps\".");
            }
        }

        return $decoded;
    }

    private static function resolvePath(string $raw, string $baseDir): string
    {
        $isAbs = str_starts_with($raw, '/')
            || str_starts_with($raw, '\\')
            || 1 === preg_match('/^[A-Za-z]:[\\\\\/]/', $raw);
        if ($isAbs) {
            return rtrim($raw, "\\/") ?: $raw;
        }

        return rtrim($baseDir, "\\/").\DIRECTORY_SEPARATOR.ltrim($raw, "\\/");
    }

    /**
     * @param array<string, mixed> $check
     * @param array<string, mixed> $compare
     */
    public static function writeStarter(string $path, array $check, array $compare): void
    {
        $data = [];
        if (is_file($path)) {
            $raw = @file_get_contents($path);
            $data = \is_string($raw) ? json_decode($raw, true, 16) : null;
            if (!\is_array($data) || array_is_list($data) || array_diff(array_keys($data), self::ALLOWED_SECTIONS)) {
                throw new \RuntimeException("Cannot update invalid {$path}.");
            }
            if (\array_key_exists('apps', $data)) {
                if (!\is_array($data['apps']) || ([] !== $data['apps'] && array_is_list($data['apps']))) {
                    throw new \RuntimeException("Invalid apps section in {$path}.");
                }
                self::parseAppMap($data['apps'], \dirname($path), $path);
            }
        }
        foreach (['check' => $check, 'compare' => $compare] as $section => $rules) {
            if (\array_key_exists($section, $data)) {
                if (!\is_array($data[$section])) {
                    throw new \RuntimeException("Invalid {$section} section in {$path}.");
                }
                if ([] !== self::parseRuleMap($data[$section], 'compare' === $section, $path)) {
                    continue;
                }
            }
            if ([] !== $rules) {
                $data[$section] = $rules;
            }
        }

        $payload = json_encode(
            $data,
            \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR,
        )."\n";

        if (\strlen($payload) !== @file_put_contents($path, $payload)) {
            throw new \RuntimeException("Could not write {$path}.");
        }
    }

    /**
     * @param array<string, mixed> $rawRules
     * @return array<string, mixed>
     */
    public static function parseRuleMap(array $rawRules, bool $baselineMode, string $path = self::FILENAME): array
    {
        $section = $baselineMode ? 'compare' : 'check';
        $rules = [];
        $hasBudgetRule = false;
        $hasBaselineRule = false;

        foreach ($rawRules as $key => $val) {
            switch ($key) {
                case 'no_n1':
                case 'no_http_loops':
                case 'no_full_scans':
                    if (!\is_bool($val)) {
                        throw new \RuntimeException("Invalid {$section}.{$key} in {$path}: expected boolean.");
                    }
                    if ($val) {
                        $rules[$key] = true;
                        $hasBudgetRule = true;
                    }
                    break;

                case 'no_new_n1':
                case 'no_new_http_loops':
                    if (!$baselineMode) {
                        throw new \RuntimeException("Rule {$section}.{$key} in {$path} is only valid under \"compare\".");
                    }
                    if (!\is_bool($val)) {
                        throw new \RuntimeException("Invalid {$section}.{$key} in {$path}: expected boolean.");
                    }
                    if ($val) {
                        $rules[$key] = true;
                        $hasBudgetRule = true;
                        $hasBaselineRule = true;
                    }
                    break;

                case 'max_sql':
                case 'max_http':
                    $parsed = \is_int($val) && $val >= 0
                        ? $val
                        : (\is_string($val) ? ProfileChecker::parseNonNegativeInt($val) : null);
                    if (null === $parsed) {
                        throw new \RuntimeException("Invalid {$section}.{$key} in {$path}: expected non-negative integer.");
                    }
                    $rules[$key] = $parsed;
                    $hasBudgetRule = true;
                    break;

                case 'max_mem':
                    $parsed = \is_int($val) && $val >= 0
                        ? $val
                        : (\is_string($val) ? ProfileChecker::parseBytes($val) : null);
                    if (null === $parsed) {
                        throw new \RuntimeException("Invalid {$section}.{$key} in {$path}: expected size like \"64M\".");
                    }
                    $rules['max_mem_bytes'] = $parsed;
                    $hasBudgetRule = true;
                    break;

                case 'max_wall':
                    $parsed = \is_string($val) ? ProfileChecker::parseDurationNs($val) : null;
                    if (null === $parsed) {
                        throw new \RuntimeException("Invalid {$section}.{$key} in {$path}: expected duration like \"200ms\".");
                    }
                    $rules['max_wall_ns'] = $parsed;
                    $hasBudgetRule = true;
                    break;

                case 'max_sql_delta':
                case 'max_http_delta':
                    if (!$baselineMode) {
                        throw new \RuntimeException("Rule {$section}.{$key} in {$path} is only valid under \"compare\".");
                    }
                    $rawStr = \is_int($val) ? (string) $val : (\is_string($val) ? $val : '');
                    $parsed = '' !== $rawStr ? ProfileChecker::parseDelta($rawStr, ProfileChecker::parseNonNegativeInt(...)) : null;
                    if (null === $parsed) {
                        throw new \RuntimeException("Invalid {$section}.{$key} in {$path}: expected delta like \"0\" or \"10%\".");
                    }
                    $rules[$key] = $parsed;
                    $hasBudgetRule = true;
                    $hasBaselineRule = true;
                    break;

                case 'max_mem_delta':
                    if (!$baselineMode) {
                        throw new \RuntimeException("Rule {$section}.{$key} in {$path} is only valid under \"compare\".");
                    }
                    $rawStr = \is_int($val) ? (string) $val : (\is_string($val) ? $val : '');
                    $parsed = '' !== $rawStr ? ProfileChecker::parseDelta($rawStr, ProfileChecker::parseBytes(...)) : null;
                    if (null === $parsed) {
                        throw new \RuntimeException("Invalid {$section}.{$key} in {$path}: expected delta like \"5M\" or \"10%\".");
                    }
                    $rules['max_mem_delta'] = $parsed;
                    $hasBudgetRule = true;
                    $hasBaselineRule = true;
                    break;

                case 'max_wall_delta':
                    if (!$baselineMode) {
                        throw new \RuntimeException("Rule {$section}.{$key} in {$path} is only valid under \"compare\".");
                    }
                    $rawStr = \is_string($val) ? $val : '';
                    $parsed = '' !== $rawStr ? ProfileChecker::parseDelta($rawStr, ProfileChecker::parseDurationNs(...)) : null;
                    if (null === $parsed) {
                        throw new \RuntimeException("Invalid {$section}.{$key} in {$path}: expected delta like \"50ms\" or \"20%\".");
                    }
                    $rules['max_wall_delta'] = $parsed;
                    $hasBudgetRule = true;
                    $hasBaselineRule = true;
                    break;

                case 'exclude_files':
                case 'only_under':
                    $items = \is_string($val) ? [$val] : (\is_array($val) && array_is_list($val) ? $val : null);
                    if (null === $items) {
                        throw new \RuntimeException("Invalid {$section}.{$key} in {$path}: expected string or list of non-empty strings.");
                    }
                    $clean = [];
                    foreach ($items as $item) {
                        if (!\is_string($item) || '' === trim($item)) {
                            throw new \RuntimeException("Invalid {$section}.{$key} in {$path}: expected non-empty strings.");
                        }
                        $clean[] = trim($item);
                    }
                    if ([] !== $clean) {
                        $rules[$key] = $clean;
                    }
                    break;

                default:
                    throw new \RuntimeException("Unknown rule \"{$section}.{$key}\" in {$path}.");
            }
        }

        if ([] !== $rules && !$hasBudgetRule) {
            throw new \RuntimeException("Section \"{$section}\" in {$path} requires at least one budget rule alongside filters.");
        }

        if ($baselineMode && [] !== $rules && !$hasBaselineRule) {
            throw new \RuntimeException("Section \"compare\" in {$path} requires at least one baseline rule (for example no_new_n1 or max_sql_delta).");
        }

        return $rules;
    }
}
