<?php

declare(strict_types=1);

namespace Contingent\Infrastructure\Clients\Moderation;

use Closure;
use Contingent\Application\Ports\Moderation\SanctionProjectionSource;
use Contingent\Infrastructure\Moderation\SanctionProjectionRestartRequired;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\ErrorCode;

final readonly class HttpSanctionProjectionSource implements SanctionProjectionSource
{
    /** @param Closure(string, ?string): CallContext $context */
    public function __construct(private WireClient $client, private Closure $context) {}

    public function snapshot(?string $schoolId, ?string $continuation, int $pageSize): array
    {
        return $this->call($schoolId, 'snapshot', ['page_size' => $pageSize, ...($continuation === null ? [] : ['continuation' => $continuation])]);
    }

    public function changes(?string $schoolId, string $cursor, int $pageSize): array
    {
        return $this->call($schoolId, 'changes', ['page_size' => $pageSize, 'cursor' => $cursor]);
    }

    private function call(?string $schoolId, string $mode, array $payload): array
    {
        $operation = 'moderation.sanctions.'.($schoolId === null ? 'platform_' : '').$mode;
        $result = $this->client->call($operation, $payload, ($this->context)('sanction_projection.'.$mode, $schoolId));
        if ($result->error === ErrorCode::Conflict) {
            throw new SanctionProjectionRestartRequired('Moderation sanction snapshot expired or source reset; restart required.');
        }
        if (! $result->ok()) {
            throw new CapabilityUnavailable('school.'.$operation, 'moderation', 'wire:'.($result->error->value ?? 'contract_violation').':'.$result->outcome->value);
        }

        return $result->data;
    }
}
