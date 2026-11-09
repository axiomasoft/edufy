<?php

declare(strict_types=1);

namespace Tests\Arch\Rules;

/** One resolved write target: a proved table name, or a fail-closed unknown. */
final class TableTarget
{
    private function __construct(
        public readonly string $kind,
        public readonly ?string $name,
        public readonly string $label,
    ) {}

    public static function known(string $name): self
    {
        return new self('known', $name, $name);
    }

    public static function dynamic(): self
    {
        return new self('dynamic', null, 'dynamic');
    }

    public static function ambiguous(string $label): self
    {
        return new self('ambiguous', null, $label);
    }

    public function isKnown(): bool
    {
        return $this->kind === 'known' && is_string($this->name) && $this->name !== '';
    }
}
