<?php

declare(strict_types=1);

namespace ZendTop\Cli;

use ZendTop\Format;
use ZendTop\Profile\ProfileLoader;
use ZendTop\Profile\ScalingAnalyzer;

/**
 * Runs empirical scaling checks across multiple input sizes and renders scaling reports.
 */
class ScaleCommand
{
    /** @param list<string> $args */
    public static function run(Application $app, array $args): int
    {
        $usage = "Usage:\n"
            ."  zendtop scale 10=n10.ztp 50=n50.ztp 200=n200.ztp [--json] [--no-quadratic] [--max-sql-order=constant]\n"
            ."  zendtop scale --sizes=10,50,200 [--json] [--no-quadratic] [--max-sql-order=constant] -- php script.php {n}\n";

        $sizes = [];
        $filePairs = [];
        $cmdTokens = [];
        $inCmd = false;
        $jsonOut = false;
        $noQuadratic = false;
        $maxSqlOrder = null;
        $allInternals = false;
        $extraInternals = [];
        $noExplain = false;

        foreach ($args as $a) {
            if ($inCmd) {
                $cmdTokens[] = $a;
                continue;
            }
            if ('--' === $a) {
                $inCmd = true;
                continue;
            }
            if ('-h' === $a || '--help' === $a) {
                fwrite(\STDOUT, $usage);

                return 0;
            }
            if ('--json' === $a) {
                $jsonOut = true;
                continue;
            }
            if ('--no-quadratic' === $a) {
                $noQuadratic = true;
                continue;
            }
            if (str_starts_with($a, '--max-sql-order=')) {
                $val = strtolower(trim(substr($a, 16)));
                if (!\in_array($val, ['constant', 'o(1)', 'linear', 'o(n)'], true)) {
                    fwrite(\STDERR, "Invalid --max-sql-order value: {$val}. Use constant or linear.\n");

                    return 2;
                }
                $maxSqlOrder = ('o(1)' === $val || 'constant' === $val) ? 'constant' : 'linear';
                continue;
            }
            if (str_starts_with($a, '--sizes=')) {
                foreach (explode(',', substr($a, 8)) as $part) {
                    $part = trim($part);
                    if (1 !== preg_match('/^\d+$/D', $part) || (int) $part <= 0) {
                        fwrite(\STDERR, "Invalid size in --sizes: {$part}\n");

                        return 2;
                    }
                    $sizes[] = (int) $part;
                }
                continue;
            }
            if ('--all-internals' === $a) {
                $allInternals = true;
                continue;
            }
            if ('--no-explain' === $a) {
                $noExplain = true;
                continue;
            }
            if (str_starts_with($a, '--internals=')) {
                $extraInternals[] = substr($a, 12);
                continue;
            }
            if (str_starts_with($a, '-')) {
                fwrite(\STDERR, "Unknown option for scale: {$a}\n{$usage}");

                return 2;
            }
            if (1 === preg_match('/^(\d+)=(.+)$/', $a, $m)) {
                $n = (int) $m[1];
                if ($n <= 0) {
                    fwrite(\STDERR, "Input size must be positive: {$a}\n");

                    return 2;
                }
                $filePairs[] = ['n' => $n, 'path' => $m[2]];
                continue;
            }
            $cmdTokens[] = $a;
            $inCmd = true;
        }

        if ([] !== $filePairs && [] !== $cmdTokens) {
            fwrite(\STDERR, "Pass either N=file.ztp pairs or a command after --, not both.\n{$usage}");

            return 2;
        }

        $runs = [];
        $tmpDir = null;

        try {
            if ([] !== $filePairs) {
                if (\count($filePairs) < 2) {
                    fwrite(\STDERR, "Scaling analysis requires at least 2 N=file.ztp inputs.\n{$usage}");

                    return 2;
                }
                foreach ($filePairs as $pair) {
                    if (!is_file($pair['path'])) {
                        fwrite(\STDERR, "Profile file not found: {$pair['path']}\n");

                        return 2;
                    }
                    $runs[] = [
                        'n' => $pair['n'],
                        'profile' => ProfileLoader::loadFile($pair['path']),
                    ];
                }
            } elseif ([] !== $cmdTokens) {
                if ([] === $sizes) {
                    $sizes = [10, 50, 200];
                }
                $sizes = array_values(array_unique($sizes));
                sort($sizes);
                if (\count($sizes) < 2) {
                    fwrite(\STDERR, "Provide at least 2 distinct sizes via --sizes=10,50,200.\n{$usage}");

                    return 2;
                }

                $preloaded = $app->isPreloadedGlobally();
                $needsExtension = !$preloaded || Application::hasNoIniFlag($cmdTokens);
                $extPath = $needsExtension ? $app->ensureExtensionPath() : null;
                if ($needsExtension && null === $extPath) {
                    fwrite(\STDERR, "zendtop.so not found. Run `zendtop build` first.\n");

                    return 1;
                }

                $tmpDir = sys_get_temp_dir().\DIRECTORY_SEPARATOR.'zendtop-scale-'.getmypid().'-'.bin2hex(random_bytes(4));
                if (!@mkdir($tmpDir, 0700, true)) {
                    fwrite(\STDERR, "Cannot create temporary directory for scale runs.\n");

                    return 1;
                }

                $enableExplain = !$noExplain && '0' !== trim((string) getenv('ZENDTOP_EXPLAIN'));
                $internalsSpec = implode(',', $extraInternals);
                $nullDev = 'Windows' === \PHP_OS_FAMILY ? 'NUL' : '/dev/null';

                foreach ($sizes as $n) {
                    $sizeDir = $tmpDir.\DIRECTORY_SEPARATOR."n-{$n}";
                    $tokens = array_map(
                        static fn (string $tok): string => str_replace('{n}', (string) $n, $tok),
                        $cmdTokens,
                    );
                    $prepared = $app->prepareProcessCapture(
                        $tokens,
                        $sizeDir,
                        $preloaded,
                        $extPath,
                        $enableExplain,
                        $allInternals,
                        $internalsSpec,
                        0,
                        false,
                        ['ZENDTOP_N' => (string) $n],
                    );
                    if (null === $prepared) {
                        return 1;
                    }

                    // Discard stdout directly so a full stderr pipe cannot block the child.
                    $t0 = hrtime(true);
                    $proc = proc_open(
                        $prepared['cmd'],
                        [0 => \STDIN, 1 => ['file', $nullDev, 'w'], 2 => ['pipe', 'w']],
                        $pipes,
                        getcwd() ?: null,
                        $prepared['env'],
                    );
                    if (!\is_resource($proc)) {
                        fwrite(\STDERR, "Failed to launch command for N={$n}.\n");

                        return 1;
                    }
                    $stderr = (string) stream_get_contents($pipes[2]);
                    fclose($pipes[2]);
                    $rc = proc_close($proc);
                    $cmdWallNs = max(0, hrtime(true) - $t0);
                    if (0 !== $rc) {
                        fwrite(\STDERR, "Command failed for N={$n} (exit {$rc}).\n");
                        if ('' !== trim($stderr)) {
                            fwrite(\STDERR, trim($stderr)."\n");
                        }

                        return 1;
                    }

                    $captured = glob($sizeDir.\DIRECTORY_SEPARATOR.'*.ztp') ?: [];
                    sort($captured);
                    if ([] === $captured) {
                        fwrite(\STDERR, "No profile written for N={$n}.\n");

                        return 1;
                    }

                    if (1 === \count($captured)) {
                        $loadPath = $captured[0];
                    } else {
                        $loadPath = $sizeDir.\DIRECTORY_SEPARATOR.'merged.ztp';
                        if (0 === ProfileLoader::mergeFilesToFile($captured, $loadPath, $cmdWallNs)) {
                            fwrite(\STDERR, "Could not merge captured profiles for N={$n}.\n");

                            return 1;
                        }
                    }
                    $runs[] = ['n' => $n, 'profile' => ProfileLoader::loadFile($loadPath)];
                }
            } else {
                fwrite(\STDERR, $usage);

                return 2;
            }

            $report = ScalingAnalyzer::analyze($runs);
        } catch (\Throwable $e) {
            fwrite(\STDERR, 'zendtop scale error: '.$e->getMessage()."\n");

            return 2;
        } finally {
            if (null !== $tmpDir) {
                Application::removeDirRecursive($tmpDir);
            }
        }

        $failures = [];
        if ($noQuadratic) {
            foreach (['sql' => 'SQL queries', 'http' => 'HTTP calls', 'redis' => 'Redis calls', 'calls' => 'PHP calls', 'peakMem' => 'Peak RAM'] as $k => $lbl) {
                $ord = $report['totals'][$k]['order'];
                if (ScalingAnalyzer::isQuadraticOrWorse($ord)) {
                    $failures[] = "{$lbl} scales {$ord}";
                } elseif (ScalingAnalyzer::ORDER_INCOMPLETE === $ord) {
                    $failures[] = "{$lbl} capture is incomplete";
                }
            }
            foreach ($report['functionHotspots'] as $fn) {
                if (ScalingAnalyzer::isQuadraticOrWorse($fn['series']['order'])) {
                    $failures[] = "{$fn['name']} ({$fn['metric']}) scales {$fn['series']['order']}";
                }
            }
            foreach ($report['sqlHotspots'] as $sq) {
                if (ScalingAnalyzer::isQuadraticOrWorse($sq['series']['order'])) {
                    $failures[] = "SQL at {$sq['loc']} scales {$sq['series']['order']}";
                }
            }
            foreach ($report['httpHotspots'] as $ht) {
                if (ScalingAnalyzer::isQuadraticOrWorse($ht['series']['order'])) {
                    $failures[] = "HTTP {$ht['url']} at {$ht['loc']} scales {$ht['series']['order']}";
                }
            }
            foreach ($report['redisHotspots'] as $rd) {
                if (ScalingAnalyzer::isQuadraticOrWorse($rd['series']['order'])) {
                    $failures[] = "Redis {$rd['label']} at {$rd['loc']} scales {$rd['series']['order']}";
                }
            }
        }
        if (null !== $maxSqlOrder) {
            $sqlOrd = $report['totals']['sql']['order'];
            if (ScalingAnalyzer::ORDER_INCOMPLETE === $sqlOrd) {
                $failures[] = 'SQL capture is incomplete';
            } elseif ('constant' === $maxSqlOrder && ScalingAnalyzer::ORDER_CONSTANT !== $sqlOrd && ScalingAnalyzer::ORDER_SUBLINEAR !== $sqlOrd) {
                $failures[] = "SQL queries scale {$sqlOrd} (limit: O(1))";
            } elseif ('linear' === $maxSqlOrder && (ScalingAnalyzer::isQuadraticOrWorse($sqlOrd) || ScalingAnalyzer::ORDER_GROWING === $sqlOrd)) {
                $failures[] = "SQL queries scale {$sqlOrd} (limit: O(N))";
            }
            foreach ($report['sqlHotspots'] as $sq) {
                $sqOrd = $sq['series']['order'];
                if ('constant' === $maxSqlOrder && ScalingAnalyzer::ORDER_CONSTANT !== $sqOrd && ScalingAnalyzer::ORDER_SUBLINEAR !== $sqOrd) {
                    $failures[] = "SQL at {$sq['loc']} scales {$sqOrd} (limit: O(1))";
                } elseif ('linear' === $maxSqlOrder && (ScalingAnalyzer::isQuadraticOrWorse($sqOrd) || ScalingAnalyzer::ORDER_GROWING === $sqOrd)) {
                    $failures[] = "SQL at {$sq['loc']} scales {$sqOrd} (limit: O(N))";
                }
            }
        }

        $report['passed'] = [] === $failures;
        $report['failures'] = $failures;

        if ($jsonOut) {
            fwrite(\STDOUT, json_encode($report, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR)."\n");
        } else {
            self::printScaleReport($report);
        }

        return [] === $failures ? 0 : 1;
    }

    /** @param array<string, mixed> $report */
    protected static function printScaleReport(array $report): void
    {
        $sizes = $report['sizes'];
        $sizeHeader = implode(', ', $sizes);
        fwrite(\STDOUT, sprintf("zendtop scale - %s (N = %s)\n", $report['script'], $sizeHeader));

        foreach ($report['warnings'] as $w) {
            fwrite(\STDOUT, "  [WARN] {$w}\n");
        }

        $fmtVal = static fn (int $v, string $unit): string => match ($unit) {
            'bytes' => Format::bytes($v),
            'ns' => Format::ns($v),
            default => Format::count($v),
        };
        $fmtNote = static function (array $s): string {
            $parts = [];
            if (null !== $s['perItem'] && $s['perItem'] > 0) {
                $parts[] = 'bytes' === $s['unit']
                    ? '+'.Format::bytes($s['perItem']).'/item'
                    : sprintf('+%.2f/item', $s['perItem']);
            }
            if (null !== $s['projectedAt'] && null !== $s['projectedValue']) {
                $pv = 'bytes' === $s['unit']
                    ? Format::bytes($s['projectedValue'])
                    : Format::count($s['projectedValue']);
                $parts[] = sprintf('~%s at N=%s', $pv, Format::count($s['projectedAt']));
            }

            return implode('  ', $parts);
        };

        $hdr = sprintf('  %-12s', 'Metric');
        foreach ($sizes as $n) {
            $hdr .= sprintf(' %11s', 'N='.Format::count($n));
        }
        $hdr .= sprintf("  %-10s %s\n", 'Order', 'Rate / Projection');
        fwrite(\STDOUT, $hdr);

        $rows = [
            ['SQL queries', $report['totals']['sql']],
            ['HTTP calls', $report['totals']['http']],
            ['Redis calls', $report['totals']['redis']],
            ['Peak RAM', $report['totals']['peakMem']],
            ['PHP calls', $report['totals']['calls']],
            ['Wall time', $report['totals']['wallNs']],
        ];
        foreach ($rows as [$label, $series]) {
            if (('HTTP calls' === $label || 'Redis calls' === $label) && 0 === max($series['values'])) {
                continue;
            }
            $line = sprintf('  %-12s', $label);
            foreach ($series['values'] as $v) {
                $line .= sprintf(' %11s', $fmtVal($v, $series['unit']));
            }
            $ord = 'timing' === $series['order'] ? '(timing)' : $series['order'];
            $line .= sprintf("  %-10s %s\n", $ord, $fmtNote($series));
            fwrite(\STDOUT, $line);
        }

        if ([] !== $report['sqlHotspots']) {
            fwrite(\STDOUT, "\nGrowing SQL call sites:\n");
            foreach ($report['sqlHotspots'] as $sq) {
                $s = $sq['series'];
                $seq = implode(' -> ', array_map(static fn (int $v): string => Format::count($v), $s['values']));
                $drv = '' !== $sq['driver'] ? "[{$sq['driver']}] " : '';
                fwrite(\STDOUT, sprintf(
                    "  [%-7s] %s  %s  (%s)\n            %s%s\n",
                    $s['order'],
                    $seq,
                    $sq['caller'],
                    $sq['loc'],
                    $drv,
                    Format::truncate($sq['sql'], 92),
                ));
            }
        }

        if ([] !== $report['redisHotspots']) {
            fwrite(\STDOUT, "\nGrowing Redis call sites:\n");
            foreach ($report['redisHotspots'] as $rq) {
                $s = $rq['series'];
                $seq = implode(' -> ', array_map(static fn (int $v): string => Format::count($v), $s['values']));
                fwrite(\STDOUT, sprintf(
                    "  [%-7s] %s  %s  (%s)  %s\n",
                    $s['order'],
                    $seq,
                    $rq['caller'],
                    $rq['loc'],
                    $rq['label'],
                ));
            }
        }

        if ([] !== $report['httpHotspots']) {
            fwrite(\STDOUT, "\nGrowing HTTP call sites:\n");
            foreach ($report['httpHotspots'] as $hq) {
                $s = $hq['series'];
                $seq = implode(' -> ', array_map(static fn (int $v): string => Format::count($v), $s['values']));
                fwrite(\STDOUT, sprintf(
                    "  [%-7s] %s  %s  (%s)  %s\n",
                    $s['order'],
                    $seq,
                    $hq['caller'],
                    $hq['loc'],
                    $hq['url'],
                ));
            }
        }

        if ([] !== $report['functionHotspots']) {
            fwrite(\STDOUT, "\nGrowing PHP functions:\n");
            foreach ($report['functionHotspots'] as $fn) {
                $s = $fn['series'];
                $seq = implode(' -> ', array_map(static fn (int $v): string => $fmtVal($v, $s['unit']), $s['values']));
                fwrite(\STDOUT, sprintf(
                    "  [%-7s] %-5s %s  %s (%s)\n",
                    $s['order'],
                    $fn['metric'],
                    $seq,
                    $fn['name'],
                    $fn['loc'],
                ));
            }
        }

        if ([] !== $report['failures']) {
            fwrite(\STDOUT, "\nScale gate failed:\n");
            foreach ($report['failures'] as $fail) {
                fwrite(\STDOUT, "  [FAIL] {$fail}\n");
            }
        }
    }

}
