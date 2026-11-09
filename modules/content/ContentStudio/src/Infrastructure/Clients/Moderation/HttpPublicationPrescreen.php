<?php

declare(strict_types=1);

namespace ContentStudio\Infrastructure\Clients\Moderation;

use Closure;
use ContentStudio\Application\Ports\Moderation\PublicationPrescreen;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Illuminate\Support\Facades\DB;
use LogicException;

final readonly class HttpPublicationPrescreen implements PublicationPrescreen
{
    /** @param Closure(string, ?string): CallContext $context */
    public function __construct(private WireClient $client, private Closure $context) {}

    public function request(array $request, string $operationId): array
    {
        $context = ($this->context)('prescreen.request', $request['school_id']);

        return $this->call('moderation.prescreen.request', $request, new CallContext(
            $operationId, $context->correlationId, $context->scope,
        ));
    }

    public function status(string $prescreenId, ?string $schoolId): array
    {
        return $this->call('moderation.prescreen.status', ['prescreen_id' => $prescreenId], ($this->context)('prescreen.status', $schoolId));
    }

    /** @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function call(string $operation, array $payload, CallContext $context): array
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('KB prescreen IO requires no caller transaction.');
        }
        $response = $this->client->call($operation, $payload, $context);
        $result = $response->ok() ? ($response->data['result'] ?? null) : null;
        if (! is_array($result)) {
            throw new CapabilityUnavailable($operation, 'moderation', 'wire:'.($response->error?->value ?? 'contract_violation').':'.$response->outcome->value);
        }

        return $result;
    }
}
