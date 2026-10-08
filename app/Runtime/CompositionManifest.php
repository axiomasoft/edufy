<?php

declare(strict_types=1);

namespace App\Runtime;

use RuntimeException;

final readonly class CompositionManifest
{
    public function __construct(public RuntimeSelection $selection) {}

    public function process(): array { return $this->selection->composition(); }

    /** All owner records, including declared records for other process roles. */
    public function records(?string $kind = null, bool $activeOnly = true): array
    {
        return array_filter($this->selection->receipt['composition']['records'], function (array $record, string $id) use ($kind, $activeOnly): bool {
            return ($kind === null || $record['kind'] === $kind)
                && (! $activeOnly || (in_array($id, $this->process()['records'], true)
                    && in_array($this->selection->process(), $record['processes'], true)
                    && in_array($record['disposition'], ['active', 'pending_capability'], true)));
        }, ARRAY_FILTER_USE_BOTH);
    }

    public function recordFor(string $kind, string $target, ?string $provider = null): ?array
    {
        $matches = array_filter($this->records($kind, false), static fn (array $record): bool => ($record['target'] ?? null) === $target
            && ($provider === null || ($record['provider'] ?? null) === $provider));
        if (count($matches) > 1) {
            throw new RuntimeException('Ambiguous composition record: '.$kind.' '.$target);
        }

        return array_values($matches)[0] ?? null;
    }

    public function enabled(array $record): bool
    {
        return in_array($record['id'], $this->process()['records'], true)
            && in_array($this->selection->process(), $record['processes'], true)
            && in_array($record['disposition'], ['active', 'pending_capability'], true);
    }

    public function requireProvider(string $class): void
    {
        if (! in_array($class, $this->process()['providers'], true)) {
            throw new RuntimeException('Unlisted runtime provider: '.$class);
        }
    }

    public function configuredProviders(): array
    {
        $configured = [];
        foreach ($this->process()['providers'] as $class) {
            $record = $this->recordFor('provider', $class);
            if ($record === null || ! in_array($record['registration_mode'] ?? null, ['base', 'configured', 'boot', 'nested'], true)) {
                throw new RuntimeException('Provider registration mode is required: '.$class);
            }
            if ($record['registration_mode'] === 'configured' && $this->enabled($record)) {
                $configured[] = $class;
            }
        }

        return $configured;
    }

    public function requireCapability(string $id): void
    {
        $capabilities = $this->selection->receipt['composition']['capabilities'] ?? [];
        $entry = $capabilities[$id] ?? null;
        if (! is_array($entry) || ($entry['available'] ?? false) !== true) {
            throw new CapabilityUnavailable($id, $entry['owner'] ?? $this->selection->runtime(), $entry['reason'] ?? 'implementation_pending');
        }
    }

    public function servicesManifest(): array
    {
        $providers = $this->configuredProviders();
        $manifest = ['providers' => $providers, 'eager' => [], 'deferred' => [], 'when' => []];
        foreach ($providers as $class) {
            $record = $this->recordFor('provider', $class);
            $deferred = $record['deferred'] ?? [];
            if ($deferred === []) {
                $manifest['eager'][] = $class;
                continue;
            }
            foreach ($deferred as $abstract) {
                $manifest['deferred'][$abstract] = $class;
            }
            $manifest['when'][$class] = $record['when'] ?? [];
        }

        return $manifest;
    }

    public function requireOperation(array $record): void
    {
        if (($record['capability'] ?? null) !== null) {
            $this->requireCapability($record['capability']);
        } elseif ($record['disposition'] === 'pending_capability') {
            throw new RuntimeException('Pending operation has no capability ID.');
        }
    }
}
