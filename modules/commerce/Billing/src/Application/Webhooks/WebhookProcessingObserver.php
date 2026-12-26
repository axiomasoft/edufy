<?php

declare(strict_types=1);

namespace Billing\Application\Webhooks;

use Billing\Contracts\WebhookProcessingObserverPort;
use Closure;
use Throwable;

final class WebhookProcessingObserver implements WebhookProcessingObserverPort
{
    /** @var array<string, list<Closure(): void>> */
    private array $listeners = [];

    public function afterStep(string $step): void
    {
        foreach ($this->listeners[$step] ?? [] as $listener) {
            $listener();
        }
    }

    /** @param Closure(): void $listener */
    public function listen(string $step, Closure $listener): void
    {
        $this->listeners[$step][] = $listener;
    }

    public function failAt(string $step, Throwable $error): void
    {
        $this->listen(step: $step, listener: static function () use ($error): void {
            throw $error;
        });
    }

    public function reset(): void
    {
        $this->listeners = [];
    }
}
