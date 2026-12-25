<?php

declare(strict_types=1);

namespace ZendTop\Cli;

use ZendTop\Format;
use ZendTop\Profile\ProfileLoader;
use ZendTop\Profile\WorkerLeakAnalyzer;

/**
 * Analyzes sequential worker captures across jobs and GC boundaries to prove or rule out memory leaks.
 */
class LeaksCommand
{
    /**
     * Run `zendtop leaks <dir-or-files...> [--json] [--fail-on-leak] [--fail-on-likely]`.
     *
     * @param list<string> $args
     */
    public static function run(array $args): int
    {
        $usage = "Usage: zendtop leaks <dir | file1.ztp file2.ztp ...> [--json] [--fail-on-leak] [--fail-on-likely]\n";
        $jsonOut = false;
        $failOnLeak = false;
        $failOnLikely = false;
        $inputs = [];

        foreach ($args as $a) {
            if ('--help' === $a || '-h' === $a) {
                fwrite(\STDOUT, $usage);

                return 0;
            }
            if ('--json' === $a) {
                $jsonOut = true;
            } elseif ('--fail-on-leak' === $a) {
                $failOnLeak = true;
            } elseif ('--fail-on-likely' === $a) {
                $failOnLikely = true;
            } elseif (str_starts_with($a, '-')) {
                fwrite(\STDERR, "Unknown flag: {$a}\n{$usage}");

                return 2;
            } else {
                $inputs[] = $a;
            }
        }

        if ([] === $inputs) {
            fwrite(\STDERR, $usage);

            return 2;
        }

        $files = self::collectZtpFiles($inputs);
        if ([] === $files) {
            fwrite(\STDERR, "No .ztp profile files found.\n");

            return 2;
        }

        $profiles = [];
        foreach ($files as $file) {
            try {
                $profiles[] = ProfileLoader::loadFile($file);
            } catch (\Throwable $e) {
                fwrite(\STDERR, "Skipping unreadable profile {$file}: {$e->getMessage()}\n");
            }
        }

        $report = WorkerLeakAnalyzer::analyze($profiles);
        $failed = ($failOnLeak && $report['hasProvenLeak'])
            || ($failOnLikely && ($report['hasProvenLeak'] || $report['hasLikelyLeak']));
        $report['passed'] = !$failed;

        if ($jsonOut) {
            fwrite(\STDOUT, json_encode($report, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR)."\n");
        } else {
            self::printReport($report);
        }

        return $failed ? 1 : 0;
    }

    /**
     * Resolve files and directories into an ordered list of .ztp paths.
     *
     * @param list<string> $inputs
     * @return list<string>
     */
    protected static function collectZtpFiles(array $inputs): array
    {
        $files = [];
        foreach ($inputs as $path) {
            if (is_dir($path)) {
                $found = glob(rtrim($path, '/\\').'/*.ztp') ?: [];
                sort($found);
                foreach ($found as $f) {
                    if (is_file($f)) {
                        $files[] = $f;
                    }
                }
            } elseif (is_file($path)) {
                $files[] = $path;
            }
        }

        return array_values(array_unique($files));
    }

    /**
     * Print a concise plain-text worker leak report.
     *
     * @param array<string, mixed> $report
     */
    protected static function printReport(array $report): void
    {
        $workers = $report['workers'];
        if ([] === $workers) {
            fwrite(\STDOUT, "No worker captures with worker_memory data found (run with zendtop.worker=1 and zendtop_start()/zendtop_stop()).\n");

            return;
        }

        fwrite(\STDOUT, sprintf("zendtop leaks - %d %s analyzed\n", \count($workers), 1 === \count($workers) ? 'worker' : 'workers'));
        foreach ($workers as $w) {
            $tag = match ($w['verdict']) {
                WorkerLeakAnalyzer::VERDICT_PROVEN_LEAK => 'PROVEN LEAK',
                WorkerLeakAnalyzer::VERDICT_LIKELY_LEAK => 'LIKELY LEAK',
                WorkerLeakAnalyzer::VERDICT_GC_COLLECTED => 'GC COLLECTED',
                WorkerLeakAnalyzer::VERDICT_WARMUP_ONLY => 'WARMUP ONLY',
                WorkerLeakAnalyzer::VERDICT_STABLE => 'STABLE',
                default => 'NEED DATA',
            };
            $pidStr = $w['pid'] > 0 ? "pid {$w['pid']} · " : '';
            $appStr = '' !== $w['app'] ? "{$w['app']} · " : '';
            fwrite(\STDOUT, sprintf(
                "\n  [%-12s] %s%s%s (captures #%d..#%d, %d jobs, %d GC runs)\n",
                $tag,
                $appStr,
                $pidStr,
                $w['script'],
                $w['captureRange'][0],
                $w['captureRange'][1],
                $w['analyzedJobs'],
                $w['gcRunsObserved'],
            ));
            fwrite(\STDOUT, sprintf(
                "    Heap: %s -> %s (%s net, %s/job)\n",
                Format::bytes($w['startBytes']),
                Format::bytes($w['endBytes']),
                Format::signedBytes($w['netBytes']),
                Format::signedBytes($w['heapPerJob']),
            ));
            fwrite(\STDOUT, "    {$w['reason']}\n");
            foreach ($w['leakingClasses'] as $cls) {
                fwrite(\STDOUT, sprintf(
                    "    Class: %s  +%d (%d live, +%.1f/job)\n",
                    $cls['class'],
                    $cls['growth'],
                    $cls['endLive'],
                    $cls['perJob'],
                ));
            }
        }
    }
}
