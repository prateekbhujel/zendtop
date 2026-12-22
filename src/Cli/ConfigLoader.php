<?php

declare(strict_types=1);

namespace ZendTop\Cli;

use ZendTop\Profile\ProfileChecker;

final class ConfigLoader
{
    public const FILENAME = 'zendtop.json';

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
            if (!\in_array($topKey, ['check', 'compare'], true)) {
                throw new \RuntimeException("Unknown section \"{$topKey}\" in {$path}. Expected \"check\" or \"compare\".");
            }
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
     * @param array<string, mixed> $check
     * @param array<string, mixed> $compare
     */
    public static function writeStarter(string $path, array $check, array $compare): void
    {
        $data = [];
        if (is_file($path)) {
            $raw = @file_get_contents($path);
            $data = \is_string($raw) ? json_decode($raw, true, 16) : null;
            if (!\is_array($data) || array_is_list($data) || array_diff(array_keys($data), ['check', 'compare'])) {
                throw new \RuntimeException("Cannot update invalid {$path}.");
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
        $hasBaselineRule = false;

        foreach ($rawRules as $key => $val) {
            switch ($key) {
                case 'no_n1':
                case 'no_http_loops':
                    if (!\is_bool($val)) {
                        throw new \RuntimeException("Invalid {$section}.{$key} in {$path}: expected boolean.");
                    }
                    if ($val) {
                        $rules[$key] = true;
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
                    break;

                case 'max_mem':
                    $parsed = \is_int($val) && $val >= 0
                        ? $val
                        : (\is_string($val) ? ProfileChecker::parseBytes($val) : null);
                    if (null === $parsed) {
                        throw new \RuntimeException("Invalid {$section}.{$key} in {$path}: expected size like \"64M\".");
                    }
                    $rules['max_mem_bytes'] = $parsed;
                    break;

                case 'max_wall':
                    $parsed = \is_string($val) ? ProfileChecker::parseDurationNs($val) : null;
                    if (null === $parsed) {
                        throw new \RuntimeException("Invalid {$section}.{$key} in {$path}: expected duration like \"200ms\".");
                    }
                    $rules['max_wall_ns'] = $parsed;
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
                    $hasBaselineRule = true;
                    break;

                default:
                    throw new \RuntimeException("Unknown rule \"{$section}.{$key}\" in {$path}.");
            }
        }

        if ($baselineMode && [] !== $rules && !$hasBaselineRule) {
            throw new \RuntimeException("Section \"compare\" in {$path} requires at least one baseline rule (for example no_new_n1 or max_sql_delta).");
        }

        return $rules;
    }
}
