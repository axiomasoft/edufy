<?php

declare(strict_types=1);

namespace Billing\Presentation\Internal;

use Billing\Application\Reservations\ReservationRejected;
use Billing\Application\Reservations\ReserveCredits;
use Billing\Application\Reservations\SettleReservation;
use Billing\Domain\Models\Reservation;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;

/** C4.1: commerce.reservations.* — platform scope; the caller service and its operation id key the reservation. */
final readonly class ReservationHandlers
{
    public function __construct(private TenantContext $tenant, private ReserveCredits $reserve, private SettleReservation $settle) {}

    /** Retained reservation settlement is bound to its authenticated service, separately from F03 admission. */
    public function authorizeCommand(OperationRequest $request): string
    {
        if ($request->scope['type'] !== 'platform') {
            throw new WireException(ErrorCode::Forbidden);
        }
        if ($request->operation->id !== 'commerce.reservations.reserve') {
            $exists = $this->tenant->runFor(TenantKey::platform(), fn (): bool => Reservation::query()
                ->whereKey((string) $request->payload['reservation_id'])->where('caller', $request->caller->service)->exists());
            if (! $exists) {
                throw new WireException(ErrorCode::NotFound);
            }
        }

        return 'service:'.$request->caller->service;
    }

    public function reserve(OperationRequest $request): HandlerResult
    {
        if ($request->scope['type'] !== 'platform') {
            throw new WireException(ErrorCode::Forbidden, [['pointer' => '/scope', 'reason' => 'commerce.platform_scope_required']]);
        }
        $p = $request->payload;
        $hash = hash('sha256', json_encode([$p['account_ref'], $p['amount'], $p['purpose'], $p['lease_seconds']], JSON_THROW_ON_ERROR));
        try {
            $out = $this->tenant->runFor(TenantKey::platform(), fn (): array => $this->reserve->reserve(
                $request->caller->service, $request->operationId, $hash, (string) $p['account_ref'], (int) $p['amount']['minor_units'], (string) $p['purpose'], (int) $p['lease_seconds'],
            ));
        } catch (ReservationRejected $e) {
            $code = $e->notFound ? ErrorCode::NotFound : ($e->idempotency ? ErrorCode::IdempotencyConflict : ErrorCode::Conflict);
            throw new WireException($code, [['reason' => $e->reason]]);
        }

        return new HandlerResult(['result' => [
            'reservation_id' => $out['reservation']->id,
            'lease_expires_at' => $out['reservation']->lease_until->toIso8601ZuluString(),
        ]]);
    }

    public function capture(OperationRequest $request): HandlerResult
    {
        return $this->settled($request, fn (): mixed => $this->settle->capture($request->caller->service, (string) $request->payload['reservation_id'], (int) $request->payload['amount']['minor_units']));
    }

    public function release(OperationRequest $request): HandlerResult
    {
        return $this->settled($request, fn (): mixed => $this->settle->release($request->caller->service, (string) $request->payload['reservation_id']));
    }

    public function renew(OperationRequest $request): HandlerResult
    {
        return $this->settled($request, fn (): mixed => $this->settle->renew($request->caller->service, (string) $request->payload['reservation_id'], (int) $request->payload['lease_seconds']), state: false, lease: true);
    }

    public function status(OperationRequest $request): HandlerResult
    {
        return $this->settled($request, fn (): mixed => $this->settle->status($request->caller->service, (string) $request->payload['reservation_id']), state: true, lease: true);
    }

    /** @param callable(): Reservation $transition */
    private function settled(OperationRequest $request, callable $transition, bool $state = true, bool $lease = false): HandlerResult
    {
        if ($request->scope['type'] !== 'platform') {
            throw new WireException(ErrorCode::Forbidden, [['pointer' => '/scope', 'reason' => 'commerce.platform_scope_required']]);
        }
        try {
            $row = $this->tenant->runFor(TenantKey::platform(), $transition);
        } catch (ReservationRejected $e) {
            $code = $e->notFound ? ErrorCode::NotFound : ($e->idempotency ? ErrorCode::IdempotencyConflict : ErrorCode::Conflict);
            throw new WireException($code, [['reason' => $e->reason]]);
        }

        $result = ['reservation_id' => $row->id];
        if ($state) {
            $result['state'] = $row->state;
        }
        if ($lease) {
            $result['lease_expires_at'] = $row->lease_until->toIso8601ZuluString();
        }

        return new HandlerResult(['result' => $result]);
    }
}
