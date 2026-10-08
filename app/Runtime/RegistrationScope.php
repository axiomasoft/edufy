<?php

declare(strict_types=1);

namespace App\Runtime;

final class RegistrationScope
{
    private array $providers = [];

    public function current(): ?string { return $this->providers === [] ? null : $this->providers[array_key_last($this->providers)]; }

    public function run(string $provider, callable $callback): mixed
    {
        $this->providers[] = $provider;
        try {
            return $callback();
        } finally {
            array_pop($this->providers);
        }
    }
}
