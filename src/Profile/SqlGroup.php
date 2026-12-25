<?php

declare(strict_types=1);

namespace ZendTop\Profile;

use ZendTop\Format;
use ZendTop\Sql\SqlPlan;

final readonly class SqlGroup
{
    public const SEVERITY_OK = 'ok';
    public const SEVERITY_DUP = 'dup';
    public const SEVERITY_PLAN = 'plan';
    public const SEVERITY_SLOW = 'slow';
    public const SEVERITY_N_PLUS_ONE = 'n+1';

    public function __construct(
        public string $normalizedSql,
        public string $sampleSql,
        public string $caller,
        public string $file,
        public int $line,
        public int $count,
        public int $totalNs,
        public int $maxNs,
        public int $totalAlloc,
        public string $severity,
        public bool $identicalRaw = false,
        public string $driver = '',
        public bool $async = false,
        public int $nodeId = -1,
        public ?SqlPlan $plan = null,
    ) {}

    public function hasActionablePlan(): bool
    {
        return null !== $this->plan && $this->plan->isActionable($this->sampleSql, $this->count, $this->maxNs);
    }

    public function avgNs(): int
    {
        return $this->count > 0 ? intdiv($this->totalNs, $this->count) : 0;
    }

    public function displayCaller(): string
    {
        if (str_starts_with($this->caller, '{main:')) {
            $blade = Format::bladeViewPath($this->file);
            if (null !== $blade) {
                return $blade;
            }
        }
        if (str_starts_with($this->caller, '__TwigTemplate_')) {
            $twig = Format::twigTemplateCallsite($this->file, $this->line);
            if (null !== $twig) {
                return $twig['name'];
            }
        }

        return Format::cleanFuncName($this->caller);
    }

    public function sourceFile(): string
    {
        if (str_starts_with($this->caller, '__TwigTemplate_')) {
            $twig = Format::twigTemplateCallsite($this->file, $this->line);
            if (null !== $twig && null !== $twig['sourceFile'] && $twig['line'] > 0) {
                return $twig['sourceFile'];
            }
        }

        return $this->file;
    }

    public function sourceLine(): int
    {
        if (str_starts_with($this->caller, '__TwigTemplate_')) {
            $twig = Format::twigTemplateCallsite($this->file, $this->line);
            if (null !== $twig && null !== $twig['sourceFile'] && $twig['line'] > 0) {
                return $twig['line'];
            }
        }

        return $this->line;
    }

    public function tableLocation(): string
    {
        if (str_starts_with($this->caller, '{main:')) {
            $blade = Format::bladeViewPath($this->file);
            if (null !== $blade) {
                return $blade;
            }
        }
        if (str_starts_with($this->caller, '__TwigTemplate_')) {
            $twig = Format::twigTemplateCallsite($this->file, $this->line);
            if (null !== $twig) {
                return $twig['line'] > 0 ? "{$twig['name']}:{$twig['line']}" : $twig['name'];
            }
        }

        if ('' !== $this->file) {
            return basename($this->file).($this->line > 0 ? ':'.$this->line : '');
        }

        return Format::cleanFuncName($this->caller);
    }

    public function shortCallsite(): string
    {
        if (str_starts_with($this->caller, '{main:')) {
            $blade = Format::bladeViewPath($this->file);
            if (null !== $blade) {
                return $this->line > 0 ? "{$blade} (compiled:{$this->line})" : $blade;
            }
        }
        if (str_starts_with($this->caller, '__TwigTemplate_')) {
            $twig = Format::twigTemplateCallsite($this->file, $this->line);
            if (null !== $twig) {
                if ($twig['line'] > 0) {
                    return "{$twig['name']}:{$twig['line']}";
                }

                return $this->line > 0 ? "{$twig['name']} (compiled:{$this->line})" : $twig['name'];
            }
        }

        $loc = '' !== $this->file ? basename($this->file).($this->line > 0 ? ':'.$this->line : '') : '';

        return '' !== $loc ? "{$this->caller} ({$loc})" : $this->caller;
    }
}
