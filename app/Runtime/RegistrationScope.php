<?php

declare(strict_types=1);

namespace App\Runtime;

final class RegistrationScope
{
    private array $frames = [];

    public function __construct(private readonly object $writerKey) {}

    public function current(): ?string { return $this->frames[array_key_last($this->frames)]['identity'] ?? null; }
    public function phase(): ?string { return $this->frames[array_key_last($this->frames)]['phase'] ?? null; }

    public function run(object $key, string $identity, string $phase, callable $callback): mixed
    {
        if ($key !== $this->writerKey || ! in_array($phase, ['base_bindings', 'runtime_init', 'register', 'boot', 'callback'], true)) {
            throw new \LogicException('Registration scope writer or phase mismatch.');
        }
        $this->frames[] = ['identity' => $identity, 'phase' => $phase];
        try {
            return $callback();
        } finally {
            array_pop($this->frames);
        }
    }
}
