<?php

declare(strict_types=1);

namespace ZendTop\Profile;

final readonly class FunctionStat
{
    public function __construct(
        public int $id,
        public string $name,
        public string $file,
        public int $line,
        public bool $internal,
        public int $calls,
        public int $selfNs,
        public int $inclNs,
        public int $selfAlloc,
        public int $inclAlloc,
        public int $selfNetAlloc = 0,
        public int $inclNetAlloc = 0,
    ) {}

    public function shortLocation(): string
    {
        if ($this->internal || '' === $this->file) {
            return '' !== $this->file ? $this->file : '[internal]';
        }

        return basename($this->file).($this->line > 0 ? ':'.$this->line : '');
    }

    public function isVendorOrCore(): bool
    {
        return str_contains($this->file, '/vendor/')
            || str_contains($this->file, '\\vendor\\')
            || str_contains($this->file, '/wp-includes/')
            || str_contains($this->file, '\\wp-includes\\');
    }

    /**
     * Determine whether this function lives in generated framework cache directories.
     */
    public function isFrameworkCache(): bool
    {
        return str_contains($this->file, '/var/cache/')
            || str_contains($this->file, '\\var\\cache\\')
            || str_contains($this->file, '/bootstrap/cache/')
            || str_contains($this->file, '\\bootstrap\\cache\\')
            || str_contains($this->file, '/storage/framework/views/')
            || str_contains($this->file, '\\storage\\framework\\views\\');
    }

    public function isEngineSynthetic(): bool
    {
        return '{gc}' === $this->name || '{compile}' === $this->name;
    }
}
