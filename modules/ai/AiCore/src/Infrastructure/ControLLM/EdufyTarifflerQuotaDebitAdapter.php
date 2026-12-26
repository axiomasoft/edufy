<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\ControLLM;

use AiCore\Application\Ports\Commerce\CommerceReservations;
use AiCore\Application\Ports\Commerce\ReservationAnswer;
use AiCore\Application\Ports\ControLLM\MeteredQuotaDebitPort;
use AiCore\Application\Ports\ControLLM\QuotaDebitPort;
use AiCore\Application\Ports\ControLLM\QuotaDebitWireBody;
use AiCore\Application\Ports\ControLLM\QuotaEffectResult;
use AiCore\Application\Ports\ControLLM\ReserveDeniedException;
use AiCore\Application\Run\ReserveRunIntent;
use AiCore\Domain\Models\AiRunExecution;
use AiCore\Domain\Models\AiRunIntent;
use ControLlm\Application\Schema\CanonicalJson;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Client\WireResult;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\WireException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;

interface EdufyTarifflerQuotaDebitAdapter extends MeteredQuotaDebitPort, QuotaDebitPort
{
    public function budgetPreview(string $key, array $payload): WireResult;

    public function reserveV2(string $key, array $payload): WireResult;

    public function authorizeDispatch(string $key, array $payload): WireResult;

    public function captureV2(string $key, array $payload): WireResult;

    public function recordOverdraftV2(string $key, array $payload): WireResult;

    public function refundV2(string $key, array $payload): WireResult;

    public function releaseV2(string $key, array $payload): WireResult;

    public function renewV2(string $key, array $payload): WireResult;

    public function statusV2(string $key, array $payload): WireResult;
}

final readonly class CommerceWireQuotaDebitAdapter implements EdufyTarifflerQuotaDebitAdapter
{
    public function __construct(private ?WireClient $client) {}

    public function budgetPreview(string $key, array $payload): WireResult
    {
        return $this->call('budget_preview', $key, $payload);
    }

    public function reserveV2(string $key, array $payload): WireResult
    {
        return $this->call('reserve_v2', $key, $payload);
    }

    public function authorizeDispatch(string $key, array $payload): WireResult
    {
        return $this->call('authorize_dispatch', $key, $payload);
    }

    public function captureV2(string $key, array $payload): WireResult
    {
        return $this->call('capture_v2', $key, $payload);
    }

    public function recordOverdraftV2(string $key, array $payload): WireResult
    {
        return $this->call('record_overdraft_v2', $key, $payload);
    }

    public function refundV2(string $key, array $payload): WireResult
    {
        return $this->call('refund_v2', $key, $payload);
    }

    public function releaseV2(string $key, array $payload): WireResult
    {
        return $this->call('release_v2', $key, $payload);
    }

    public function renewV2(string $key, array $payload): WireResult
    {
        return $this->call('renew_v2', $key, $payload);
    }

    public function statusV2(string $key, array $payload): WireResult
    {
        return $this->call('status_v2', $key, $payload);
    }

    private function call(string $operation, string $key, array $payload): WireResult
    {
        if (DB::transactionLevel() !== 0 || $this->client === null) {
            throw new WireException(ErrorCode::Unavailable);
        }
        CanonicalJson::assertNoFloats($payload);
        $id = Uuid::uuid5(Uuid::NAMESPACE_URL, 'edufy/ai/reservations/'.$operation.'/'.$key)->toString();

        return $this->client->call('commerce.reservations.'.$operation, $payload, new CallContext($id, CallContext::uuid(),
            ['type' => 'platform', 'owner' => 'commerce', 'id' => null, 'purpose' => 'reservations.'.$operation]));
    }

    public static function body(WireResult $result): array
    {
        return QuotaDebitWireBody::body($result);
    }

    public function reserve(string $key, array $request): QuotaEffectResult
    {
        $scope = json_decode($request['attribution'], true, flags: JSON_THROW_ON_ERROR);
        $bounds = (array) $request['bounds'];
        unset($bounds['provenModalities']);
        $upper = [];
        foreach ($bounds as $name => $bound) {
            $upper[Str::snake($name)] = $bound;
        }
        $wire = DB::table('cllm_rate_cards')->where('digest', $request['rate_card_digest'])->soleValue('wire_envelope');
        $signed = json_decode($wire, true, flags: JSON_THROW_ON_ERROR);
        $card = json_decode($signed['canonical_snapshot_json'], true, flags: JSON_THROW_ON_ERROR);
        $result = $this->reserveV2($key, [
            'external_reserve_key' => $key, 'account_ref' => $scope['account_ref'], 'actor_ref' => $scope['actor_ref'],
            'beneficiary_ref' => $scope['beneficiary_ref'], 'service_context' => $scope['service_context'], 'feature_key' => 'ai.credits',
            'purpose' => 'ai.run.execution', 'lease_seconds' => 900, 'amount' => ['minor_units' => $request['reserved_credits_minor'], 'unit' => 'credit'],
            'credit_policy_digest' => CanonicalJson::hash($card['credit_policy']), 'rate_card_snapshot_signed' => $signed,
            'upper_bounds' => $upper,
        ]);
        if ($result->error === ErrorCode::Forbidden && ! $result->mustReconcile()) {
            throw new ReserveDeniedException('reserve_denied');
        }

        return $this->effect(self::body($result));
    }

    public function capture(string $key, array $request): QuotaEffectResult
    {
        $p = $this->coordinates($request['reservation_id']);
        $p['external_capture_key'] = $key;
        $p['settlement_mode'] = $request['settlement_mode'];
        if ($p['settlement_mode'] === 'conservative') {
            $p['actual_credits_minor'] = (string) DB::table('cllm_metering_records')->where('external_reservation_ref', $p['reservation_id'])->soleValue('reserved_credits_minor');
            $p['conservative_reason'] = $request['conservative_reason'];
            $p['overdraft_allowed'] = false;
        } else {
            $p += $this->confirmed($request);
            $p['actual_credits_minor'] = $request['actual_credits_minor'];
            $p['overdraft_follows'] = $request['overdraft_follows'];
            $p['overdraft_allowed'] = $request['overdraft_follows'];
        }

        return $this->effect(self::body($this->captureV2($key, $p)));
    }

    public function reconcileOverdraft(string $key, array $request): QuotaEffectResult
    {
        $p = $this->coordinates($request['reservation_id']) + $this->confirmed($request);

        return $this->effect(self::body($this->recordOverdraftV2($key, $p + [
            'overdraft_key' => $key, 'overdraft_credits_minor' => $request['overdraft_credits_minor'],
            'actual_total_credits_minor' => $request['actual_total_credits_minor'], 'reason' => 'verified_provider_usage',
        ])));
    }

    public function refund(string $key, array $request): QuotaEffectResult
    {
        $p = array_intersect_key($request, array_flip(['reservation_id', 'fact_id', 'predecessor_revision',
            'predecessor_digest', 'final_actual_credits_minor', 'refund_credits_minor']));
        $reply = self::body($this->refundV2($key, $p + $this->confirmed($request)
            + ['refund_key' => $key, 'reason' => 'verified_provider_usage']));

        return $this->effect($reply + ['fact_id' => $p['fact_id']]);
    }

    private function confirmed(array $request): array
    {
        $tenant = app(TenantContext::class)->key();
        $stored = AiRunExecution::query()
            ->where('ai_run_executions.school_id', $tenant->id)
            ->where('provider_reservation_id', $request['reservation_id'])
            ->value('provider_receipt')
            ?? DB::table('cllm_metering_records')->where(['external_reservation_ref' => $request['reservation_id'], 'provider' => 'loqum'])->soleValue('voice_receipt');
        $evidence = json_decode($stored, true, flags: JSON_THROW_ON_ERROR);

        return ['provider_receipt_proof' => $evidence['proof'], 'confirmed_breakdown' => $evidence['breakdown']];
    }

    private function coordinates(string $reservation): array
    {
        $status = self::body($this->statusV2($reservation, ['reservation_id' => $reservation]));

        return array_intersect_key($status, array_flip(['reservation_id', 'attempt', 'state_version', 'fence']));
    }

    public function release(string $key, array $request): QuotaEffectResult
    {
        $p = $this->coordinates($request['reservation_id']);

        return $this->effect(self::body($this->releaseV2($key, $p + ['no_effect_ref' => 'edufy:pre_dispatch_cancel:'.$request['reservation_id']])));
    }

    public function lookupStatus(array $selector): ?QuotaEffectResult
    {
        $result = $this->statusV2(CallContext::uuid(), $selector);
        if ($result->error === ErrorCode::NotFound) {
            return null;
        }
        $body = self::body($result);
        $field = array_key_first($selector);
        if ($field !== 'reservation_id') {
            $kind = substr($field, strlen('external_'), -strlen('_key'));
            $effect = $body['effects'][$kind.'_effect'];
            if ($effect['status'] !== 'applied' || $effect['effect_key'] !== $selector[$field]) {
                return null;
            }
            if ($kind === 'reserve') {
                $body['state'] = 'held';
            }
        }

        return $this->effect($body);
    }

    private function effect(array $body): QuotaEffectResult
    {
        return new QuotaEffectResult($body['state'] === 'held' ? 'reserved' : $body['state'], $body['reservation_id'],
            $body['state_version'] ?? null, $body['fact_id'] ?? null, $body['usage_revision'] ?? null, $body['usage_revision_digest'] ?? null);
    }
}

/** Lease workers share a queue with N-1 holds. Their local intent pins the protocol. */
final readonly class RunLeaseReservations implements CommerceReservations
{
    public function __construct(private CommerceReservations $legacy, private EdufyTarifflerQuotaDebitAdapter $wire) {}

    public function reserve(string $operationId, string $accountRef, int $amountMinor, string $purpose, int $leaseSeconds): ReservationAnswer
    {
        return $this->legacy->reserve($operationId, $accountRef, $amountMinor, $purpose, $leaseSeconds);
    }

    public function release(string $operationId, string $reservationId): ReservationAnswer
    {
        return $this->legacy->release($operationId, $reservationId);
    }

    public function capture(string $operationId, string $reservationId, int $amountMinor): ReservationAnswer
    {
        return $this->legacy->capture($operationId, $reservationId, $amountMinor);
    }

    public function renew(string $operationId, string $reservationId, int $leaseSeconds): ReservationAnswer
    {
        if (! $this->metered($reservationId)) {
            return $this->legacy->renew($operationId, $reservationId, $leaseSeconds);
        }
        $status = CommerceWireQuotaDebitAdapter::body($this->wire->statusV2($reservationId, ['reservation_id' => $reservationId]));
        $reply = CommerceWireQuotaDebitAdapter::body($this->wire->renewV2($operationId, [
            'reservation_id' => $reservationId, 'lease_seconds' => $leaseSeconds, 'state_version' => $status['state_version'], 'fence' => $status['fence'],
        ]));

        return ReservationAnswer::reserved($reply['reservation_id'], $reply['lease_expires_at']);
    }

    public function status(string $reservationId): ReservationAnswer
    {
        if (! $this->metered($reservationId)) {
            return $this->legacy->status($reservationId);
        }
        $reply = CommerceWireQuotaDebitAdapter::body($this->wire->statusV2($reservationId, ['reservation_id' => $reservationId]));

        return match ($reply['state']) {
            'held', 'dispatching' => ReservationAnswer::reserved($reservationId, $reply['lease_expires_at']),
            'settled', 'reconciled_overdraft' => ReservationAnswer::settled('captured', $reservationId),
            'released' => ReservationAnswer::settled('released', $reservationId),
            default => ReservationAnswer::unknown('owner_reconciliation_required'),
        };
    }

    private function metered(string $reservationId): bool
    {
        $intent = AiRunIntent::query()->where('ai_run_intents.school_id', app(TenantContext::class)->key()->id)
            ->where('reservation_id', $reservationId)->sole();
        ReserveRunIntent::assertProtocol($intent, $intent->protocol_version);

        return $intent->protocol_version === 'v2';
    }
}
