<?php

declare(strict_types=1);

namespace Edufy\Wire\Testing;

use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\CredentialStore;
use Edufy\Wire\Server\HandlerRegistry;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\IdempotencyRegistry;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\Server\WireKernel;
use Edufy\Wire\WireException;
use InvalidArgumentException;

/**
 * Owner double for consumer tests: the REAL WireKernel of the owner contract (auth, owner request/response schema validation,
 * idempotency) with handlers that answer one of the seven scenarios (including not_found). A consumer request that drifts from the owner schema gets 422;
 * a configured answer that drifts from the owner response schema becomes 503 — the double cannot "pass" an invalid exchange.
 */
final class ContractDouble
{
    /** @var list<string> */
    public const array SCENARIOS = ['success', 'reject', 'unavailable', 'timeout', 'stale', 'duplicate'];

    /** @param array<string, array{scenario: string, data?: array<string, mixed>, delay_ms?: int}> $plan operation id => answer */
    public static function kernel(ContractCatalog $catalog, string $owner, CredentialStore $credentials, IdempotencyRegistry $registry, array $plan): WireKernel
    {
        $handlers = new HandlerRegistry($catalog, $owner);
        foreach ($catalog->operations($owner) as $op) {
            $handlers->bind($op->id, static function (OperationRequest $r) use ($plan): HandlerResult {
                $p = $plan[$r->operation->id] ?? ['scenario' => 'success'];
                $example = $r->operation->examples['response'] ?? new \stdClass;
                $data = $p['data'] ?? (array) ($example->data ?? []);
                $status = $example->status ?? 'done';

                return match ($p['scenario']) {
                    'success', 'duplicate' => new HandlerResult($data, $status, $example->revision ?? null),
                    'timeout' => (static function () use ($p, $data, $status): HandlerResult {
                        usleep(1000 * ($p['delay_ms'] ?? 3000));

                        return new HandlerResult($data, $status);
                    })(),
                    'reject' => throw new WireException(ErrorCode::Invalid, [['reason' => 'double.rejected']]),
                    'unavailable' => throw new WireException(ErrorCode::Unavailable),
                    'not_found' => throw new WireException(ErrorCode::NotFound, [['reason' => 'double.not_found']]),
                    'stale' => throw new WireException(ErrorCode::StaleRevision, [['pointer' => '/expected_revision', 'reason' => 'double.stale']]),
                    default => throw new InvalidArgumentException('unknown double scenario'),
                };
            }, static fn (OperationRequest $r): string => 'double:'.$r->caller->service);
        }

        return new WireKernel($catalog, $owner, $credentials, $handlers, $registry);
    }
}
