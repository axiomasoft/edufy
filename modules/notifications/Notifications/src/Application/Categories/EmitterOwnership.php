<?php

declare(strict_types=1);

namespace Notifications\Application\Categories;

use Edufy\Kernel\Events\EventEnvelopeData;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;
use LogicException;
use Notifications\Contracts\CategoryKey;
use Notifications\Contracts\CategoryRegistry;
use Notifications\Infrastructure\Categories\CategoryCatalog;

/**
 * Owner-local admission for HTTP intents and domain-event routing.
 * Caller credentials and the validated event registry attest identity; payload fields never do.
 */
final readonly class EmitterOwnership
{
    public function __construct(private CategoryCatalog $catalog, private CategoryRegistry $registry) {}

    public function assertIntent(OperationRequest $request): void
    {
        $entry = $this->catalog->entries()[$request->payload['category']] ?? null;
        if ($entry === null || ! $entry['definition']->isActive
            || ($entry['producer'] !== $request->caller->service
                && ! in_array($request->caller->service, $entry['additional_intent_producers'], true))) {
            throw new WireException(ErrorCode::Forbidden);
        }
        $key = $entry['definition']->key;
        try {
            $this->registry->assertEmitter(category: $key, moduleShort: $entry['module_short']);
        } catch (LogicException) {
            throw new WireException(ErrorCode::Forbidden);
        }
    }

    public function assertEvent(EventEnvelopeData $event, string $category): string
    {
        $definition = app(EventRegistry::class)->definition(name: $event->name, version: $event->schemaVersion);
        $entry = $this->catalog->entries()[$category] ?? null;
        $module = $definition['owner_module'];
        // Consumer-owned envelope classes retain the single real emitter in their local registry.
        // The carrier has already authenticated the producer; payload fields grant no event authority.
        if ($module === 'Notifications') {
            $emitters = $definition['emitters'] ?? [];
            if (count($emitters) !== 1 || ! is_string($emitters[0])) {
                throw new LogicException('Notification event requires one explicit producer module.');
            }
            $module = $emitters[0];
        }
        // Canonical module names use their lower-case short, with Government's established "gov" exception.
        $moduleShort = $module === 'Government' ? 'gov' : strtolower($module);
        if ($entry === null || $entry['module_short'] !== $moduleShort || ! $entry['definition']->isActive) {
            throw new LogicException('Event producer does not own the notification category.');
        }
        $this->registry->assertEmitter(category: new CategoryKey($category), moduleShort: $entry['module_short']);

        return $moduleShort;
    }
}
