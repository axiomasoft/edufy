<?php

declare(strict_types=1);

namespace ContentStudio\Infrastructure\Clients\Moderation;

use Closure;
use ContentStudio\Application\Ports\Moderation\HeldPrescreenQueue;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;

/**
 * C5.1: hands a held-without-case prescreen request to the moderation human queue. The owner request id makes the
 * command idempotent on the moderation side; the scope is the school of the request (platform when it has none).
 */
final readonly class HttpHeldPrescreenQueue implements HeldPrescreenQueue
{
    public const string OPERATION = 'moderation.held_prescreen_queue.enqueue';

    /** @param Closure(string, ?string): CallContext $context */
    public function __construct(private WireClient $client, private Closure $context) {}

    public function enqueue(array $request): array
    {
        $school = is_string($request['school_id'] ?? null) ? $request['school_id'] : null;
        $result = $this->client->call(self::OPERATION, ['request' => $request], ($this->context)('held_prescreen_queue.enqueue', $school));
        $held = $result->ok() ? ($result->data['result'] ?? null) : null;
        if (! is_array($held) || ! is_string($held['held_id'] ?? null)) {
            throw new CapabilityUnavailable('content.'.self::OPERATION, 'moderation', 'wire:'.($result->error->value ?? 'contract_violation').':'.$result->outcome->value);
        }

        return $held;
    }
}
