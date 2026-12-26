<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\ControLLM;

use AiCore\Application\Ports\ControLLM\MeteringRecord;
use AiCore\Application\Ports\ControLLM\QuotaDebitPort;
use AiCore\Application\Ports\ControLLM\ReleaseCallCommand;
use AiCore\Application\Ports\ControLLM\ReservationCoordinatorPort;
use AiCore\Application\Ports\ControLLM\ReserveCallCommand;
use AiCore\Application\Ports\ControLLM\ReserveDeniedException;
use AiCore\Application\Ports\ControLLM\SettleCallCommand;
use AiCore\Application\Ports\ControLLM\VerifiedReceipt;
use ControLlm\Application\Metering\DualValuationCalculator;
use ControLlm\Application\Metering\Signing\Ed25519SnapshotVerifier;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Domain\Dto\Metering\NormalizedUsage;
use ControLlm\Domain\Dto\Metering\UsageUpperBounds;
use DateTimeImmutable;
use Illuminate\Database\ConnectionInterface;
use LogicException;
use Ramsey\Uuid\Uuid;

final readonly class ReservationCoordinator implements ReservationCoordinatorPort
{
    public function __construct(
        private ConnectionInterface $db,
        private QuotaDebitPort $quota,
        private RateCardManager $catalog,
        private DualValuationCalculator $valuator = new DualValuationCalculator,
    ) {}

    public function reserve(ReserveCallCommand $cmd): MeteringRecord
    {
        $existing = $this->db->table('cllm_metering_records')->where('call_id', $cmd->callId)->first();
        if ($existing !== null && $existing->state === 'reserved' && $existing->external_reservation_ref !== null) {
            return $this->toRecord($existing);
        }

        $snapshot = (new Ed25519SnapshotVerifier(RateCardManager::trustedIssuers()))->verify(
            $cmd->rateCard,
            $cmd->model,
            $cmd->providerCurrency,
            $cmd->creditScale,
            new DateTimeImmutable,
        );
        $valuation = $this->valuator->evaluateUpperBound($snapshot, $cmd->bounds);
        $reservedMinor = $valuation->billableCreditsMinor ?? '0';

        if ($existing === null) {
            $this->db->table('cllm_metering_records')->insert([
                'call_id' => $cmd->callId,
                'physical_call_id' => $cmd->physicalCallId,
                'logical_request_id' => $cmd->logicalRequestId,
                'attempt_no' => $cmd->attemptNo,
                'external_reserve_key' => $cmd->externalReserveKey,
                'tenant_ref' => $cmd->tenantRef,
                'provider' => $cmd->model->provider,
                'model' => $cmd->model->model,
                'billing_mode' => $cmd->model->billingMode->value,
                'provider_currency' => $cmd->providerCurrency,
                'credit_scale' => $cmd->creditScale,
                'rate_card_digest' => $snapshot->rateCardDigest,
                'credit_policy_digest' => $snapshot->creditPolicyDigest,
                'state' => 'reserve_pending',
                'reserved_credits_minor' => $reservedMinor,
                'attribution_json' => CanonicalJson::encode($cmd->attribution?->dimensions ?? []),
                'bounds_json' => CanonicalJson::encode(self::boundsToArray($cmd->bounds)),
            ]);
        }

        try {
            $effect = $this->quota->reserve($cmd->externalReserveKey, [
                'call_id' => $cmd->callId,
                'reserved_credits_minor' => $reservedMinor,
                'rate_card_digest' => $snapshot->rateCardDigest,
                'credit_policy_digest' => $snapshot->creditPolicyDigest,
                'attribution' => CanonicalJson::encode($cmd->attribution?->dimensions ?? []),
                'bounds' => self::boundsToArray($cmd->bounds),
            ]);
        } catch (ReserveDeniedException $e) {
            $this->db->table('cllm_metering_records')->where('call_id', $cmd->callId)->update([
                'state' => 'reserve_denied',
                'updated_at' => gmdate('Y-m-d H:i:sP'),
            ]);
            throw $e;
        }

        $this->db->table('cllm_metering_records')->where('call_id', $cmd->callId)->update([
            'state' => 'reserved',
            'external_reservation_ref' => $effect->reservationId,
            'state_version' => $effect->stateVersion,
            'updated_at' => gmdate('Y-m-d H:i:sP'),
        ]);

        return $this->toRecord($this->db->table('cllm_metering_records')->where('call_id', $cmd->callId)->first());
    }

    public function markDispatching(string $callId, string $dispatchKey, int $fence, int $attemptNo = 1): MeteringRecord
    {
        $row = $this->db->table('cllm_metering_records')->where('call_id', $callId)->first()
            ?? throw new LogicException('Unknown ControLlm call: '.$callId);
        if ($row->state === 'reserved' || $row->state === 'dispatching') {
            $this->db->table('cllm_metering_records')->where('call_id', $callId)->update([
                'state' => 'dispatching',
                'dispatch_key' => $dispatchKey,
                'dispatch_fence' => $fence,
                'attempt_no' => $attemptNo,
                'updated_at' => gmdate('Y-m-d H:i:sP'),
            ]);
        }

        return $this->toRecord($this->db->table('cllm_metering_records')->where('call_id', $callId)->first());
    }

    public function markUnknown(string $callId): MeteringRecord
    {
        $this->db->table('cllm_metering_records')->where('call_id', $callId)->update([
            'state' => 'unknown',
            'updated_at' => gmdate('Y-m-d H:i:sP'),
        ]);

        return $this->toRecord($this->db->table('cllm_metering_records')->where('call_id', $callId)->first());
    }

    public function release(ReleaseCallCommand $cmd): MeteringRecord
    {
        $row = $this->db->table('cllm_metering_records')->where('call_id', $cmd->callId)->first()
            ?? throw new LogicException('Unknown ControLlm call: '.$cmd->callId);
        if ($row->state === 'released') {
            return $this->toRecord($row);
        }
        $effect = $this->quota->release('release:'.$cmd->callId, [
            'reservation_id' => $row->external_reservation_ref,
        ]);
        $this->db->table('cllm_metering_records')->where('call_id', $cmd->callId)->update([
            'state' => $effect->state === 'released' ? 'released' : $row->state,
            'state_version' => $effect->stateVersion ?? $row->state_version,
            'updated_at' => gmdate('Y-m-d H:i:sP'),
        ]);

        return $this->toRecord($this->db->table('cllm_metering_records')->where('call_id', $cmd->callId)->first());
    }

    public function settle(SettleCallCommand $cmd): MeteringRecord
    {
        $row = $this->db->table('cllm_metering_records')->where('call_id', $cmd->callId)->first()
            ?? throw new LogicException('Unknown ControLlm call: '.$cmd->callId);
        if ($row->state === 'settled') {
            return $this->toRecord($row);
        }
        $receipt = $cmd->receipt ?? throw new LogicException('Settle requires a verified receipt.');
        $usage = $receipt->receipt->usage ?? throw new LogicException('Verified receipt has no usage.');
        $snapshot = $this->catalog->loadByDigest((string) $row->rate_card_digest)
            ?? throw new LogicException('Missing rate card for digest '.$row->rate_card_digest);
        $valuation = $this->valuator->evaluate($snapshot, $usage);
        $actualMinor = $valuation->billableCreditsMinor ?? '0';
        $reservedMinor = (string) $row->reserved_credits_minor;
        $overdraftFollows = bccomp($actualMinor, $reservedMinor, 0) > 0;
        $captureMinor = $overdraftFollows ? $reservedMinor : $actualMinor;

        $effect = $this->quota->capture('capture:'.$cmd->callId, [
            'reservation_id' => $row->external_reservation_ref,
            'settlement_mode' => 'confirmed',
            'actual_credits_minor' => $captureMinor,
            'overdraft_follows' => $overdraftFollows,
        ]);

        $finalState = $effect->state === 'settled' ? 'settled' : ($overdraftFollows ? 'overdraft_pending' : 'settle_pending');
        $this->db->table('cllm_metering_records')->where('call_id', $cmd->callId)->update([
            'state' => $finalState,
            'settled_credits_minor' => $captureMinor,
            'confirmed_provider_cost_amount' => $valuation->providerCostAmount30_8,
            'pinned_receipt_sha256' => $receipt->pinnedReceiptSha256,
            'state_version' => $effect->stateVersion ?? $row->state_version,
            'fact_id' => $effect->factId ?? $row->fact_id,
            'usage_revision' => $effect->usageRevision ?? $row->usage_revision,
            'usage_revision_digest' => $effect->usageRevisionDigest ?? $row->usage_revision_digest,
            'updated_at' => gmdate('Y-m-d H:i:sP'),
        ]);

        return $this->toRecord($this->db->table('cllm_metering_records')->where('call_id', $cmd->callId)->first());
    }

    public function settleConservatively(string $callId, string $reason): MeteringRecord
    {
        $row = $this->db->table('cllm_metering_records')->where('call_id', $callId)->first()
            ?? throw new LogicException('Unknown ControLlm call: '.$callId);
        if ($row->state === 'settled_conservative') {
            return $this->toRecord($row);
        }
        $effect = $this->quota->capture('capture-conservative:'.$callId, [
            'reservation_id' => $row->external_reservation_ref,
            'settlement_mode' => 'conservative',
            'conservative_reason' => $reason,
        ]);

        $this->db->table('cllm_metering_records')->where('call_id', $callId)->update([
            'state' => $effect->state === 'settled_conservative' ? 'settled_conservative' : 'settle_pending',
            'settled_credits_minor' => $row->reserved_credits_minor,
            'state_version' => $effect->stateVersion ?? $row->state_version,
            'fact_id' => $effect->factId ?? $row->fact_id,
            'usage_revision' => $effect->usageRevision ?? $row->usage_revision,
            'usage_revision_digest' => $effect->usageRevisionDigest ?? $row->usage_revision_digest,
            'updated_at' => gmdate('Y-m-d H:i:sP'),
        ]);

        return $this->toRecord($this->db->table('cllm_metering_records')->where('call_id', $callId)->first());
    }

    public function reconcileLateReceipt(string $callId, VerifiedReceipt $receipt): MeteringRecord
    {
        $row = $this->db->table('cllm_metering_records')->where('call_id', $callId)->first()
            ?? throw new LogicException('Unknown ControLlm call: '.$callId);
        if ($row->state === 'settled') {
            return $this->toRecord($row);
        }
        if ($row->state !== 'settled_conservative' && $row->state !== 'refund_pending' && $row->state !== 'overdraft_pending') {
            return $this->settle(new SettleCallCommand($callId, receipt: $receipt));
        }

        $usage = $receipt->receipt->usage ?? throw new LogicException('Verified receipt has no usage.');
        $snapshot = $this->catalog->loadByDigest((string) $row->rate_card_digest)
            ?? throw new LogicException('Missing rate card for digest '.$row->rate_card_digest);
        $valuation = $this->valuator->evaluate($snapshot, $usage);
        $actualMinor = $valuation->billableCreditsMinor ?? '0';
        $reservedMinor = (string) $row->reserved_credits_minor;

        if (bccomp($actualMinor, $reservedMinor, 0) < 0) {
            $refundMinor = bcsub($reservedMinor, $actualMinor, 0);
            $effect = $this->quota->refund('refund:'.$callId, [
                'reservation_id' => $row->external_reservation_ref,
                'fact_id' => $row->fact_id,
                'predecessor_revision' => $row->usage_revision,
                'predecessor_digest' => $row->usage_revision_digest,
                'final_actual_credits_minor' => $actualMinor,
                'refund_credits_minor' => $refundMinor,
            ]);
            $this->db->table('cllm_metering_records')->where('call_id', $callId)->update([
                'state' => $effect->state === 'settled' ? 'settled' : 'refund_pending',
                'settled_credits_minor' => $actualMinor,
                'refunded_credits_minor' => $refundMinor,
                'confirmed_provider_cost_amount' => $valuation->providerCostAmount30_8,
                'pinned_receipt_sha256' => $receipt->pinnedReceiptSha256,
                'state_version' => $effect->stateVersion ?? $row->state_version,
                'updated_at' => gmdate('Y-m-d H:i:sP'),
            ]);
        } elseif (bccomp($actualMinor, $reservedMinor, 0) > 0) {
            $overdraftMinor = bcsub($actualMinor, $reservedMinor, 0);
            $effect = $this->quota->reconcileOverdraft('overdraft:'.$callId, [
                'reservation_id' => $row->external_reservation_ref,
                'overdraft_credits_minor' => $overdraftMinor,
                'actual_total_credits_minor' => $actualMinor,
            ]);
            $this->db->table('cllm_metering_records')->where('call_id', $callId)->update([
                'state' => in_array($effect->state, ['settled', 'reconciled_overdraft'], true) ? 'settled' : 'overdraft_pending',
                'settled_credits_minor' => $actualMinor,
                'overdraft_credits_minor' => $overdraftMinor,
                'confirmed_provider_cost_amount' => $valuation->providerCostAmount30_8,
                'pinned_receipt_sha256' => $receipt->pinnedReceiptSha256,
                'state_version' => $effect->stateVersion ?? $row->state_version,
                'updated_at' => gmdate('Y-m-d H:i:sP'),
            ]);
        } else {
            $this->db->table('cllm_metering_records')->where('call_id', $callId)->update([
                'state' => 'settled',
                'settled_credits_minor' => $actualMinor,
                'confirmed_provider_cost_amount' => $valuation->providerCostAmount30_8,
                'pinned_receipt_sha256' => $receipt->pinnedReceiptSha256,
                'updated_at' => gmdate('Y-m-d H:i:sP'),
            ]);
        }

        return $this->toRecord($this->db->table('cllm_metering_records')->where('call_id', $callId)->first());
    }

    public function markPlatformAbsorbed(string $callId, string $actor, string $note, string $receiptSha256): MeteringRecord
    {
        $row = $this->db->table('cllm_metering_records')->where('call_id', $callId)->first()
            ?? throw new LogicException('Unknown ControLlm call: '.$callId);
        $this->db->table('cllm_reconciliation_events')->insert([
            'id' => Uuid::uuid7()->toString(),
            'call_id' => $callId,
            'event_type' => 'platform_absorbed',
            'actor_ref' => $actor,
            'note' => $note,
            'receipt_sha256' => $receiptSha256,
        ]);
        $this->db->table('cllm_metering_records')->where('call_id', $callId)->update([
            'state' => 'platform_absorbed',
            'absorbed_credits_minor' => $row->reserved_credits_minor,
            'pinned_receipt_sha256' => $receiptSha256,
            'updated_at' => gmdate('Y-m-d H:i:sP'),
        ]);

        return $this->toRecord($this->db->table('cllm_metering_records')->where('call_id', $callId)->first());
    }

    /** @return array<string, int> */
    public static function boundsToArray(UsageUpperBounds $bounds): array
    {
        return [
            'uncached_input_tokens' => $bounds->uncachedInputTokens,
            'cached_input_tokens' => $bounds->cachedInputTokens,
            'cache_write_tokens' => $bounds->cacheWriteTokens,
            'output_tokens' => $bounds->outputTokens,
            'reasoning_tokens' => $bounds->reasoningTokens,
            'audio_input_ms' => $bounds->audioInputMs,
            'audio_output_ms' => $bounds->audioOutputMs,
            'image_units' => $bounds->imageUnits,
            'embedding_tokens' => $bounds->embeddingTokens,
            'ocr_pages' => $bounds->ocrPages,
            'cache_storage_token_hours' => $bounds->cacheStorageTokenHours,
        ];
    }

    private function toRecord(object $row): MeteringRecord
    {
        return new MeteringRecord(
            callId: (string) $row->call_id,
            state: (string) $row->state,
            externalReservationRef: $row->external_reservation_ref !== null ? (string) $row->external_reservation_ref : null,
            reservedCreditsMinor: (string) ($row->reserved_credits_minor ?? '0'),
            settledCreditsMinor: $row->settled_credits_minor !== null ? (string) $row->settled_credits_minor : null,
            stateVersion: $row->state_version !== null ? (int) $row->state_version : null,
        );
    }

    public static function usageBreakdown(NormalizedUsage $usage): array
    {
        return array_diff_key($usage->toArray(), array_flip(['schema_version', 'unknown', 'usage_confirmed', 'usage_digest', 'attribution']));
    }
}
