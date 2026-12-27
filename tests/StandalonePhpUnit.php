<?php

declare(strict_types=1);

namespace PHPUnit\Framework;

if (\class_exists(TestCase::class, false)) {
    return;
}

class AssertionFailedError extends \RuntimeException {}

class SkippedTestError extends \RuntimeException {}

abstract class TestCase
{
    public static int $assertionCount = 0;

    protected function setUp(): void {}

    protected function tearDown(): void {}

    public function runSetUp(): void
    {
        $this->setUp();
    }

    public function runTearDown(): void
    {
        $this->tearDown();
    }

    public static function assertTrue(bool $condition, string $message = ''): void
    {
        self::$assertionCount++;
        if (!$condition) {
            self::fail('' !== $message ? $message : 'Failed asserting that false is true.');
        }
    }

    public static function assertFalse(bool $condition, string $message = ''): void
    {
        self::$assertionCount++;
        if ($condition) {
            self::fail('' !== $message ? $message : 'Failed asserting that true is false.');
        }
    }

    public static function assertSame(mixed $expected, mixed $actual, string $message = ''): void
    {
        self::$assertionCount++;
        if ($expected !== $actual) {
            $detail = sprintf('Failed asserting that %s is identical to %s.', self::exportVal($actual), self::exportVal($expected));
            self::fail('' !== $message ? "{$message} ({$detail})" : $detail);
        }
    }

    public static function assertNotSame(mixed $expected, mixed $actual, string $message = ''): void
    {
        self::$assertionCount++;
        if ($expected === $actual) {
            $detail = sprintf('Failed asserting that %s is not identical to %s.', self::exportVal($actual), self::exportVal($expected));
            self::fail('' !== $message ? "{$message} ({$detail})" : $detail);
        }
    }

    public static function assertNull(mixed $actual, string $message = ''): void
    {
        self::$assertionCount++;
        if (null !== $actual) {
            $detail = sprintf('Failed asserting that %s is null.', self::exportVal($actual));
            self::fail('' !== $message ? "{$message} ({$detail})" : $detail);
        }
    }

    public static function assertNotNull(mixed $actual, string $message = ''): void
    {
        self::$assertionCount++;
        if (null === $actual) {
            self::fail('' !== $message ? $message : 'Failed asserting that null is not null.');
        }
    }

    public static function assertGreaterThan(int|float $expected, int|float $actual, string $message = ''): void
    {
        self::$assertionCount++;
        if (!($actual > $expected)) {
            $detail = sprintf('Failed asserting that %s is greater than %s.', (string) $actual, (string) $expected);
            self::fail('' !== $message ? "{$message} ({$detail})" : $detail);
        }
    }

    public static function assertGreaterThanOrEqual(int|float $expected, int|float $actual, string $message = ''): void
    {
        self::$assertionCount++;
        if (!($actual >= $expected)) {
            $detail = sprintf('Failed asserting that %s is >= %s.', (string) $actual, (string) $expected);
            self::fail('' !== $message ? "{$message} ({$detail})" : $detail);
        }
    }

    public static function assertLessThan(int|float $expected, int|float $actual, string $message = ''): void
    {
        self::$assertionCount++;
        if (!($actual < $expected)) {
            $detail = sprintf('Failed asserting that %s is less than %s.', (string) $actual, (string) $expected);
            self::fail('' !== $message ? "{$message} ({$detail})" : $detail);
        }
    }

    public static function assertLessThanOrEqual(int|float $expected, int|float $actual, string $message = ''): void
    {
        self::$assertionCount++;
        if (!($actual <= $expected)) {
            $detail = sprintf('Failed asserting that %s is <= %s.', (string) $actual, (string) $expected);
            self::fail('' !== $message ? "{$message} ({$detail})" : $detail);
        }
    }

    /** @param array<mixed>|\Countable $haystack */
    public static function assertCount(int $expectedCount, array|\Countable $haystack, string $message = ''): void
    {
        self::$assertionCount++;
        $actual = \count($haystack);
        if ($expectedCount !== $actual) {
            $detail = sprintf('Failed asserting that count %d matches expected %d.', $actual, $expectedCount);
            self::fail('' !== $message ? "{$message} ({$detail})" : $detail);
        }
    }

    public static function assertStringContainsString(string $needle, string $haystack, string $message = ''): void
    {
        self::$assertionCount++;
        if (!str_contains($haystack, $needle)) {
            $detail = sprintf('Failed asserting that string contains %s.', self::exportVal($needle));
            self::fail('' !== $message ? "{$message} ({$detail})" : $detail);
        }
    }

    public static function assertStringNotContainsString(string $needle, string $haystack, string $message = ''): void
    {
        self::$assertionCount++;
        if (str_contains($haystack, $needle)) {
            $detail = sprintf('Failed asserting that string does not contain %s.', self::exportVal($needle));
            self::fail('' !== $message ? "{$message} ({$detail})" : $detail);
        }
    }

    public static function assertStringStartsWith(string $prefix, string $string, string $message = ''): void
    {
        self::$assertionCount++;
        if (!str_starts_with($string, $prefix)) {
            $detail = sprintf('Failed asserting that %s starts with %s.', self::exportVal($string), self::exportVal($prefix));
            self::fail('' !== $message ? "{$message} ({$detail})" : $detail);
        }
    }

    public static function assertMatchesRegularExpression(string $pattern, string $string, string $message = ''): void
    {
        self::$assertionCount++;
        if (1 !== preg_match($pattern, $string)) {
            $detail = sprintf('Failed asserting that string matches PCRE pattern %s.', $pattern);
            self::fail('' !== $message ? "{$message} ({$detail})" : $detail);
        }
    }

    public static function assertFileExists(string $filename, string $message = ''): void
    {
        self::$assertionCount++;
        if (!file_exists($filename)) {
            self::fail('' !== $message ? $message : "Failed asserting that file \"{$filename}\" exists.");
        }
    }

    public static function assertFileDoesNotExist(string $filename, string $message = ''): void
    {
        self::$assertionCount++;
        if (file_exists($filename)) {
            self::fail('' !== $message ? $message : "Failed asserting that file \"{$filename}\" does not exist.");
        }
    }

    public static function assertDirectoryDoesNotExist(string $directory, string $message = ''): void
    {
        self::$assertionCount++;
        if (is_dir($directory)) {
            self::fail('' !== $message ? $message : "Failed asserting that directory \"{$directory}\" does not exist.");
        }
    }

    /** @param iterable<mixed> $haystack */
    public static function assertContains(mixed $needle, iterable $haystack, string $message = ''): void
    {
        self::$assertionCount++;
        foreach ($haystack as $item) {
            if ($item === $needle) {
                return;
            }
        }
        $detail = sprintf('Failed asserting that iterable contains %s.', self::exportVal($needle));
        self::fail('' !== $message ? "{$message} ({$detail})" : $detail);
    }

    /** @param iterable<mixed> $haystack */
    public static function assertNotContains(mixed $needle, iterable $haystack, string $message = ''): void
    {
        self::$assertionCount++;
        foreach ($haystack as $item) {
            if ($item === $needle) {
                $detail = sprintf('Failed asserting that iterable does not contain %s.', self::exportVal($needle));
                self::fail('' !== $message ? "{$message} ({$detail})" : $detail);
            }
        }
    }

    public static function markTestSkipped(string $message = ''): never
    {
        throw new SkippedTestError($message);
    }

    public static function fail(string $message = ''): never
    {
        throw new AssertionFailedError($message);
    }

    private static function exportVal(mixed $val): string
    {
        if (\is_string($val)) {
            $short = \strlen($val) > 80 ? substr($val, 0, 80).'...' : $val;

            return var_export($short, true);
        }
        if (\is_array($val)) {
            return 'array('.count($val).')';
        }
        if (\is_object($val)) {
            return $val::class;
        }

        return var_export($val, true);
    }
}
