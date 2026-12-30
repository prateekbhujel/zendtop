<?php

declare(strict_types=1);

namespace ZendTop\Tests\Cli;

use ZendTop\Profile\ProfileLoader;
use ZendTop\Tests\TestCase;

final class ExecTimeTest extends TestCase
{
    public function testSummaryAndDiffSeparateCompileTimeFromExecution(): void
    {
        $cold = $this->capture('cold', ['wall_ns' => 120_000_000, 'compile_ns' => 80_000_000, 'compile_count' => 250]);
        $warm = $this->capture('warm', ['wall_ns' => 50_000_000, 'compile_ns' => 10_000_000, 'compile_count' => 20]);

        $summary = $this->cli('view', '--summary', $cold);
        $this->assertStringContainsString('Wall: 120.00ms | Exec: 40.00ms | Compile: 250 (80.00ms)', $summary);
        $this->assertSame(40_000_000, json_decode($this->cli('view', '--json', $cold), true)['exec_ns']);

        $diff = $this->cli('diff', $cold, $warm, '--markdown');
        $this->assertStringContainsString('| Wall Time | 120.00ms | 50.00ms | **-58.3%** |', $diff);
        $this->assertStringContainsString('| Exec Time | 40.00ms | 40.00ms | **0.0%** |', $diff);
        $this->assertStringContainsString('| Compiled Files | 250 (80.00ms) | 20 (10.00ms) | **-87.5%** |', $diff);

        $json = json_decode($this->cli('diff', $cold, $warm, '--json'), true);
        $this->assertSame(40_000_000, $json['before']['exec_ns']);
        $this->assertSame(40_000_000, $json['after']['exec_ns']);
        $this->assertSame(0, $json['deltas']['exec_ns']);
        $this->assertSame(-70_000_000, $json['deltas']['compile_ns']);
    }

    public function testMeasuredZeroCompileTimeIsDifferentFromMissingTiming(): void
    {
        $legacy = $this->capture('legacy', ['wall_ns' => 60_000_000]);
        $warm = $this->capture('warm', ['wall_ns' => 40_000_000, 'compile_ns' => 0, 'compile_count' => 0]);
        $cold = $this->capture('cold', ['wall_ns' => 60_000_000, 'compile_ns' => 10_000_000, 'compile_count' => 1]);

        $this->assertStringNotContainsString('Exec:', $this->cli('view', '--summary', $legacy));
        $this->assertStringContainsString('Exec: 40.00ms', $this->cli('view', '--summary', $warm));
        $this->assertSame(-10_000_000, json_decode($this->cli('diff', $cold, $warm, '--json'), true)['deltas']['exec_ns']);
        $diff = $this->cli('diff', $legacy, $cold);
        $this->assertStringNotContainsString('| Exec Time |', $diff);
        $this->assertStringContainsString('| Compiled Files | n/a | 1 (10.00ms) | n/a |', $diff);
        $json = json_decode($this->cli('diff', $cold, $legacy, '--json'), true);
        $this->assertNull($json['after']['exec_ns']);
        $this->assertNull($json['after']['compile_ns']);
        $this->assertNull($json['deltas']['exec_ns']);
        $this->assertNull($json['deltas']['compile_ns']);
    }

    public function testExecutionRequiresComparableTimers(): void
    {
        foreach ([
            ['processes' => 2],
            ['nodes_dropped' => 1],
            ['compile_ns' => -1],
            ['compile_ns' => 11],
            ['compile_ns' => 0, 'wall_ns' => null],
        ] as $meta) {
            $capture = $this->capture('partial', $meta + ['wall_ns' => 10, 'compile_ns' => 3]);
            $this->assertNull(ProfileLoader::loadFile($capture)->execNs(), json_encode($meta));
        }
    }

    private function capture(string $name, array $meta): string
    {
        $file = $this->tmpDir().'/'.$name.'.ztp';
        file_put_contents($file, json_encode(['version' => 1, 'meta' => $meta], \JSON_THROW_ON_ERROR));

        return $file;
    }

    private function cli(string ...$args): string
    {
        [$code, $out, $err] = self::runShell([PHP_BINARY, self::binPath(), ...$args]);
        $this->assertSame(0, $code, $err);

        return $out;
    }
}
