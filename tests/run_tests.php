#!/usr/bin/env php
<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$forceStandalone = \in_array('--standalone', $argv, true);
$phpunitBin = $root.'/vendor/bin/phpunit';

if (!$forceStandalone && is_file($phpunitBin)) {
    $cmd = [PHP_BINARY, $phpunitBin, '-c', $root.'/phpunit.xml.dist'];
    foreach (\array_slice($argv, 1) as $arg) {
        if ('--standalone' !== $arg) {
            $cmd[] = $arg;
        }
    }
    $proc = proc_open($cmd, [0 => \STDIN, 1 => \STDOUT, 2 => \STDERR], $pipes, $root);
    exit(\is_resource($proc) ? proc_close($proc) : 1);
}

require_once __DIR__.'/StandalonePhpUnit.php';
require_once __DIR__.'/bootstrap.php';

$filter = null;
foreach (\array_slice($argv, 1) as $idx => $arg) {
    if (str_starts_with($arg, '--filter=')) {
        $filter = substr($arg, 9);
    } elseif ('--filter' === $arg && isset($argv[$idx + 2])) {
        $filter = $argv[$idx + 2];
    }
}

$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__));
$files = [];
foreach ($it as $file) {
    if ($file->isFile() && str_ends_with($file->getFilename(), 'Test.php')) {
        $files[] = $file->getPathname();
    }
}
sort($files);

$passed = 0;
$skipped = 0;
$failed = 0;
$failures = [];

echo "Running zendtop test suite (PHP ".PHP_VERSION.", ".(\PHP_ZTS ? 'ZTS' : 'NTS').")...\n\n";

foreach ($files as $file) {
    $before = get_declared_classes();
    require_once $file;
    $newClasses = array_diff(get_declared_classes(), $before);

    foreach ($newClasses as $class) {
        $rc = new ReflectionClass($class);
        if ($rc->isAbstract() || !$rc->isSubclassOf(\PHPUnit\Framework\TestCase::class)) {
            continue;
        }

        $methods = [];
        foreach ($rc->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if (str_starts_with($method->getName(), 'test')) {
                $methods[] = $method->getName();
            }
        }

        foreach ($methods as $methodName) {
            $fullName = $rc->getShortName().'::'.$methodName;
            if (null !== $filter && !str_contains(strtolower($fullName), strtolower($filter))) {
                continue;
            }

            /** @var \PHPUnit\Framework\TestCase $instance */
            $instance = $rc->newInstance();
            try {
                $instance->runSetUp();
                $instance->{$methodName}();
                $passed++;
                echo "  PASS  {$fullName}\n";
            } catch (\PHPUnit\Framework\SkippedTestError $e) {
                $skipped++;
                $reason = '' !== $e->getMessage() ? ' ('.$e->getMessage().')' : '';
                echo "  SKIP  {$fullName}{$reason}\n";
            } catch (\Throwable $e) {
                $failed++;
                $failures[] = [$fullName, $e->getMessage(), $e->getFile().':'.$e->getLine()];
                echo "  FAIL  {$fullName}: {$e->getMessage()}\n";
            } finally {
                try {
                    $instance->runTearDown();
                } catch (\Throwable) {
                }
            }
        }
    }
}

if ([] !== $failures) {
    echo "\nFailures:\n";
    foreach ($failures as [$name, $msg, $loc]) {
        echo "  - {$name} ({$loc}): {$msg}\n";
    }
}

echo sprintf(
    "\nSummary: %d passed, %d skipped, %d failed (%d assertions).\n",
    $passed,
    $skipped,
    $failed,
    \PHPUnit\Framework\TestCase::$assertionCount,
);

exit($failed > 0 ? 1 : 0);
