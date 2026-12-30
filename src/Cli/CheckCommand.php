<?php

declare(strict_types=1);

namespace ZendTop\Cli;

use ZendTop\Profile\ProfileChecker;
use ZendTop\Profile\ProfileLoader;

/**
 * Evaluates performance budgets and before/after regression gates for CI pipelines.
 */
class CheckCommand
{
    /** @param list<string> $args */
    public static function run(Application $app, array $args): int
    {
        $files = [];
        $markdown = false;
        $json = false;
        $verbose = false;
        $rules = [];
        $excludeFiles = [];
        $onlyUnder = [];
        $usesBaselineRule = false;

        $usage = <<<'TEXT'
Usage:
  zendtop check pr.ztp --no-n1 --max-sql=30 --max-mem=64M
  zendtop check main.ztp pr.ztp --no-new-n1 --max-sql-delta=0
  zendtop check main.ztp pr.ztp --no-new-http-loops --markdown

Single-profile budgets:
  --no-n1, --no-http-loops, --no-full-scans
  --max-sql=N, --max-http=N, --max-mem=64M, --max-wall=200ms

Baseline comparison (requires two profile files):
  --no-new-n1, --no-new-http-loops
  --max-sql-delta=0|10%, --max-http-delta=0|10%
  --max-mem-delta=5M|10%, --max-wall-delta=50ms|20%

Filters (applies to SQL and HTTP checks):
  --exclude-file=PATTERN   Exclude events from matching files/globs (repeatable)
  --only-under=DIR         Keep only events under DIR (repeatable)

Output:
  --markdown, --md, --json, --verbose

TEXT;

        $nextValue = static function (array $args, int &$i, string $flag): ?string {
            if (str_contains($args[$i], '=')) {
                return substr($args[$i], strpos($args[$i], '=') + 1);
            }
            if (isset($args[$i + 1])) {
                return $args[++$i];
            }
            fwrite(\STDERR, "Missing value for {$flag}.\n");

            return null;
        };

        $afterSeparator = false;
        for ($i = 0, $n = \count($args); $i < $n; $i++) {
            $a = $args[$i];
            if ($afterSeparator) {
                $files[] = $a;
                continue;
            }
            if ('--' === $a) {
                $afterSeparator = true;
                continue;
            }
            if ('-h' === $a || '--help' === $a) {
                fwrite(\STDOUT, $usage);

                return 0;
            }
            if ('--markdown' === $a || '--md' === $a) {
                $markdown = true;
                continue;
            }
            if ('--json' === $a) {
                $json = true;
                continue;
            }
            if ('--verbose' === $a) {
                $verbose = true;
                continue;
            }
            if ('--no-n1' === $a) {
                $rules['no_n1'] = true;
                continue;
            }
            if ('--no-http-loops' === $a) {
                $rules['no_http_loops'] = true;
                continue;
            }
            if ('--no-full-scans' === $a) {
                $rules['no_full_scans'] = true;
                continue;
            }
            if ('--no-new-n1' === $a) {
                $rules['no_new_n1'] = true;
                $usesBaselineRule = true;
                continue;
            }
            if ('--no-new-http-loops' === $a) {
                $rules['no_new_http_loops'] = true;
                $usesBaselineRule = true;
                continue;
            }

            $flag = str_contains($a, '=') ? substr($a, 0, strpos($a, '=')) : $a;
            if ('--max-sql' === $flag || '--max-http' === $flag) {
                $raw = $nextValue($args, $i, $flag);
                if (null === $raw) {
                    return 2;
                }
                $val = ProfileChecker::parseNonNegativeInt($raw);
                if (null === $val) {
                    fwrite(\STDERR, "Invalid integer for {$flag}: {$raw}\n");

                    return 2;
                }
                $rules['--max-sql' === $flag ? 'max_sql' : 'max_http'] = $val;
                continue;
            }
            if ('--max-mem' === $flag) {
                $raw = $nextValue($args, $i, $flag);
                if (null === $raw) {
                    return 2;
                }
                $val = ProfileChecker::parseBytes($raw);
                if (null === $val) {
                    fwrite(\STDERR, "Invalid memory size for {$flag}: {$raw} (example: 64M, 512K)\n");

                    return 2;
                }
                $rules['max_mem_bytes'] = $val;
                continue;
            }
            if ('--max-wall' === $flag) {
                $raw = $nextValue($args, $i, $flag);
                if (null === $raw) {
                    return 2;
                }
                $val = ProfileChecker::parseDurationNs($raw);
                if (null === $val) {
                    fwrite(\STDERR, "Invalid duration for {$flag}: {$raw} (example: 200ms, 1.5s)\n");

                    return 2;
                }
                $rules['max_wall_ns'] = $val;
                continue;
            }
            if ('--max-sql-delta' === $flag || '--max-http-delta' === $flag) {
                $raw = $nextValue($args, $i, $flag);
                if (null === $raw) {
                    return 2;
                }
                $val = ProfileChecker::parseDelta($raw, ProfileChecker::parseNonNegativeInt(...));
                if (null === $val) {
                    fwrite(\STDERR, "Invalid delta for {$flag}: {$raw} (example: 0, 2, 10%)\n");

                    return 2;
                }
                $rules['--max-sql-delta' === $flag ? 'max_sql_delta' : 'max_http_delta'] = $val;
                $usesBaselineRule = true;
                continue;
            }
            if ('--max-mem-delta' === $flag) {
                $raw = $nextValue($args, $i, $flag);
                if (null === $raw) {
                    return 2;
                }
                $val = ProfileChecker::parseDelta($raw, ProfileChecker::parseBytes(...));
                if (null === $val) {
                    fwrite(\STDERR, "Invalid delta for {$flag}: {$raw} (example: 5M, 10%)\n");

                    return 2;
                }
                $rules['max_mem_delta'] = $val;
                $usesBaselineRule = true;
                continue;
            }
            if ('--max-wall-delta' === $flag) {
                $raw = $nextValue($args, $i, $flag);
                if (null === $raw) {
                    return 2;
                }
                $val = ProfileChecker::parseDelta($raw, ProfileChecker::parseDurationNs(...));
                if (null === $val) {
                    fwrite(\STDERR, "Invalid delta for {$flag}: {$raw} (example: 50ms, 20%)\n");

                    return 2;
                }
                $rules['max_wall_delta'] = $val;
                $usesBaselineRule = true;
                continue;
            }
            if ('--exclude-file' === $flag) {
                $raw = $nextValue($args, $i, $flag);
                if (null === $raw || '' === trim($raw)) {
                    if (null !== $raw) {
                        fwrite(\STDERR, "Invalid empty pattern for {$flag}.\n");
                    }

                    return 2;
                }
                $excludeFiles[] = trim($raw);
                continue;
            }
            if ('--only-under' === $flag) {
                $raw = $nextValue($args, $i, $flag);
                if (null === $raw || '' === trim($raw)) {
                    if (null !== $raw) {
                        fwrite(\STDERR, "Invalid empty directory for {$flag}.\n");
                    }

                    return 2;
                }
                $onlyUnder[] = trim($raw);
                continue;
            }
            if (str_starts_with($a, '-')) {
                fwrite(\STDERR, "Unknown option: {$a}\n{$usage}");

                return 2;
            }
            $files[] = $a;
        }

        if (0 === \count($files) && [] === $rules && $app->isInteractiveTty()) {
            $modeMenu = new ChoiceMenu(
                'Check profile',
                'Choose check mode',
                [
                    new ChoiceOption('A', 'Check one profile', 'Catch SQL N+1, HTTP loops, or budget limits', 'single'),
                    new ChoiceOption('B', 'Compare two profiles', 'Catch regressions between before.ztp and after.ztp', 'compare'),
                ],
            );
            $modeChoice = $modeMenu->pick($app->createDriver());
            if (null === $modeChoice) {
                return 0;
            }
            if ('compare' === $modeChoice->value) {
                $first = $app->pickInteractiveZtpFile('Check regression (1/2: pick baseline)');
                if (null === $first) {
                    return 0;
                }
                $second = $app->pickInteractiveZtpFile('Check regression (2/2: pick target)', $first);
                if (null === $second) {
                    return 0;
                }
                $files = [$first, $second];
            } else {
                $targetFile = $app->pickInteractiveZtpFile('Check profile');
                if (null === $targetFile) {
                    return 0;
                }
                $files = [$targetFile];
            }
        }

        if (0 === \count($files) || \count($files) > 2) {
            fwrite(\STDERR, $usage);

            return 2;
        }

        $cliHint = null;
        if ([] === $rules) {
            if ([] !== $excludeFiles) {
            $rules['exclude_files'] = array_values(array_merge($rules['exclude_files'] ?? [], $excludeFiles));
        }
        if ([] !== $onlyUnder) {
            $rules['only_under'] = $onlyUnder;
        }

        try {
                $fromConfig = ConfigLoader::loadRulesFromCwd(2 === \count($files));
            } catch (\RuntimeException $e) {
                fwrite(\STDERR, 'zendtop: '.$e->getMessage()."\n");

                return 2;
            }

            if (null !== $fromConfig && [] !== $fromConfig) {
                $rules = $fromConfig;
                $usesBaselineRule = 2 === \count($files);
            } elseif ($app->isInteractiveTty()) {
                if ([] !== $excludeFiles) {
            $rules['exclude_files'] = array_values(array_merge($rules['exclude_files'] ?? [], $excludeFiles));
        }
        if ([] !== $onlyUnder) {
            $rules['only_under'] = $onlyUnder;
        }

        try {
                    $picked = $app->pickInteractiveCheckPreset($files);
                } catch (\RuntimeException $e) {
                    fwrite(\STDERR, 'zendtop: '.$e->getMessage()."\n");

                    return 2;
                }
                if (null === $picked) {
                    return 0;
                }
                $rules = $picked['rules'];
                $usesBaselineRule = 2 === \count($files);
                if ($picked['markdown']) {
                    $markdown = true;
                }
                $cliHint = $picked['hint'];
            } else {
                fwrite(\STDERR, "Specify at least one check flag (for example --no-n1 or --max-sql=30) or add zendtop.json.\n{$usage}");

                return 2;
            }
        }
        if ($usesBaselineRule && 2 !== \count($files)) {
            fwrite(\STDERR, "Baseline delta checks require two profile files: zendtop check <before.ztp> <after.ztp> ...\n");

            return 2;
        }
        if (2 === \count($files) && !$usesBaselineRule) {
            fwrite(\STDERR, "Two profile files require a baseline rule (for example --no-new-n1 or --max-sql-delta=0). Run zendtop check separately for each file.\n");

            return 2;
        }

        if ([] !== $excludeFiles) {
            $rules['exclude_files'] = array_values(array_merge($rules['exclude_files'] ?? [], $excludeFiles));
        }
        if ([] !== $onlyUnder) {
            $rules['only_under'] = $onlyUnder;
        }

        try {
            $baseline = 2 === \count($files) ? ProfileLoader::loadFile($files[0]) : null;
            $target = ProfileLoader::loadFile(2 === \count($files) ? $files[1] : $files[0]);
            if ($verbose) {
                $rules['verbose'] = true;
            }
            $result = ProfileChecker::evaluate($target, $rules, $baseline);
        } catch (\RuntimeException $e) {
            fwrite(\STDERR, 'zendtop: '.$e->getMessage()."\n");

            return 2;
        }

        if ($json) {
            $payload = [
                'passed' => $result['passed'],
                'target' => $target->displayScript(),
                'baseline' => $baseline?->displayScript(),
                'php_version' => $target->phpVersion,
                'checks' => $result['checks'],
                'notes' => $result['notes'],
                'offenders' => $result['offenders'],
            ];
            fwrite(\STDOUT, json_encode($payload, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR)."\n");

            return $result['passed'] ? 0 : 1;
        }

        $output = $markdown
            ? ProfileChecker::formatMarkdown($target, $result, $baseline)
            : ProfileChecker::formatText($target, $result, $baseline);
        fwrite(\STDOUT, $output);
        if (null !== $cliHint && !$markdown) {
            fwrite(\STDOUT, "\nCLI equivalent: {$cliHint}\n");
        }

        return $result['passed'] ? 0 : 1;
    }

}
