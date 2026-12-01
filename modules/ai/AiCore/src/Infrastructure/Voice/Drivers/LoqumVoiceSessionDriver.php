<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Voice\Drivers;

use AiCore\Contracts\VoiceSessionHandle;
use AiCore\Contracts\VoiceSessionPort;
use AiCore\Contracts\VoiceSessionRequest;
use AiCore\Domain\Sessions\Models\AiSession;
use AiCore\Infrastructure\ControLLM\CommerceWireQuotaDebitAdapter;
use AiCore\Infrastructure\ControLLM\EdufyTarifflerQuotaDebitAdapter;
use AiCore\Infrastructure\ControLLM\ProviderReceiptAttestor;
use AiCore\Infrastructure\ControLLM\RateCardAdminService;
use ControLLM\Contracts\Compat\Agelto\AgeltoOperationPurpose;
use ControLLM\Contracts\Data\AttemptBinding;
use ControLLM\Contracts\Data\AttributionContext;
use ControLLM\Contracts\Data\BillingMode;
use ControLLM\Contracts\Data\Modality;
use ControLLM\Contracts\Data\ModelSpec;
use ControLLM\Contracts\Data\UsageUpperBounds;
use ControLLM\Contracts\Math\DualValuationCalculator;
use ControLLM\Ledger\ReservationCoordinator;
use ControLLM\Ledger\ReserveCallCommand;
use ControLLM\Ledger\SettleCallCommand;
use ControLLM\Receipts\ReceiptEnvelope;
use ControLLM\Receipts\ReceiptStore;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\WireException;
use Ramsey\Uuid\Uuid;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use LogicException;

final class LoqumVoiceSessionDriver implements VoiceSessionPort
{
    private array $listeners = [];

    public function open(VoiceSessionRequest $request): VoiceSessionHandle
    {
        $session = AiSession::query()->whereKey($request->sessionId)->where('student_id', $request->studentId)->firstOrFail();
        if ($session->school_id === null || $session->initiated_by === null) {
            throw new LogicException('Missing voice session payer or actor.');
        }
        $call = $this->calls($session)->first();
        if ($call !== null) {
            $scope = json_decode($call->attribution, true, flags: JSON_THROW_ON_ERROR);
            if (($scope['service_context'] ?? 'school_lesson') !== $request->serviceContext) {
                throw new WireException(ErrorCode::Conflict);
            }
        }
        if ($call?->voice_session_ref !== null) {
            return new VoiceSessionHandle($call->voice_session_ref, $request->hostContext());
        }
        $wire = app(EdufyTarifflerQuotaDebitAdapter::class);
        $coordinator = app(ReservationCoordinator::class);
        $scope = ['account_ref' => 'school:'.$session->school_id, 'actor_ref' => 'user:'.$session->initiated_by,
            'beneficiary_ref' => 'student:'.$session->student_id, 'service_context' => $request->serviceContext, 'feature_key' => 'ai.credits'];
        $model = config('aicore.providers.loqum.model');
        $caps = config('aicore.model_bounds.loqum');
        if (! is_array($caps) || ($caps['model'] ?? null) !== $model) {
            throw new LogicException('Missing qualified voice model limits.');
        }
        $budget = CommerceWireQuotaDebitAdapter::body($wire->budgetPreview($session->id, $scope));
        if (! in_array($model, $budget['allowed_models'], true)) {
            throw new LogicException('Voice model is outside the payer plan.');
        }
        $signed = json_decode(DB::table('cllm_rate_cards')->where('slug', $budget['rate_card_slug'])
            ->where('entries_json->entry->model', $model)->where('entries_json->entry->provider', 'loqum')
            ->where('valid_from', '<=', now())->where('valid_until', '>', now())->soleValue('wire_envelope'), true, flags: JSON_THROW_ON_ERROR);
        $card = RateCardAdminService::snapshot($signed);
        $bounds = new UsageUpperBounds(uncachedInputTokens: $caps['input_tokens'], outputTokens: $caps['output_tokens'],
            audioInputMs: $caps['audio_input_ms'], audioOutputMs: $caps['audio_output_ms'],
            provenModalities: [Modality::Text, Modality::AudioIn, Modality::AudioOut]);
        $value = (new DualValuationCalculator)->evaluateUpperBound($card, $bounds);
        if ($value->billableCreditsMinor === null || bccomp($value->billableCreditsMinor, $budget['max_allowed_credits_minor'], 0) > 0) {
            throw new LogicException('Voice duration exceeds the payer budget.');
        }
        $physical = Uuid::uuid5(Uuid::NAMESPACE_URL, 'edufy/loqum/'.$session->id)->toString();
        $spec = new ModelSpec('loqum', $model, billingMode: $card->entry->billingMode);
        $record = $coordinator->reserve(new ReserveCallCommand($session->id, $physical, $session->id, 1, $session->id, $session->school_id,
            app(RateCardAdminService::class)->nativeSignature($card, $signed['issued_at']), $spec, $card->entry->providerCurrency,
            $card->creditPolicy->creditScale, $bounds, attribution: new AttributionContext(dimensions: $scope)));
        $id = $record->externalReservationRef ?? throw new LogicException('Missing voice reservation.');
        $key = 'dispatch:'.$physical;
        $rows = $this->calls($session);
        if ((clone $rows)->whereNull('voice_dispatch_request')->exists()) {
            $status = CommerceWireQuotaDebitAdapter::body($wire->statusV2($id, ['reservation_id' => $id]));
            $payload = ['reservation_id' => $id, 'attempt' => 'exec:'.$physical.':1', 'state_version' => $status['state_version'], 'fence' => $status['fence']];
            (clone $rows)->whereNull('voice_dispatch_request')->update(['voice_dispatch_request' => json_encode($payload, JSON_THROW_ON_ERROR)]);
        }
        $payload = json_decode($rows->soleValue('voice_dispatch_request'), true, flags: JSON_THROW_ON_ERROR);
        $result = $wire->authorizeDispatch($key, $payload);
        $reply = CommerceWireQuotaDebitAdapter::body($result);
        if ($reply['reservation_id'] !== $id || $reply['attempt'] !== $payload['attempt'] || $reply['state'] !== 'dispatching') {
            throw new LogicException('Invalid voice dispatch authorization.');
        }
        $coordinator->markDispatching($session->id, $key, $reply['fence'], 1);
        if (! ($result->replayed === false && $reply['dispatch_authorized'] === true)
            || (clone $rows)->where('voice_dispatched', false)->update(['voice_dispatched' => true]) !== 1) {
            throw new LogicException('Voice dispatch requires reconciliation.');
        }
        $limits = ['audio_input_ms' => $bounds->audioInputMs, 'audio_output_ms' => $bounds->audioOutputMs,
            'transcript_input_tokens' => $bounds->uncachedInputTokens, 'transcript_output_tokens' => $bounds->outputTokens];
        $reply = json_decode($this->call('open', $request->hostContext() + ['model' => $model, 'limits' => $limits]), true, flags: JSON_THROW_ON_ERROR);
        if (! is_string($reply['session_id'] ?? null) || $reply['session_id'] === '') {
            throw new LogicException('Missing Loqum session receipt.');
        }
        $rows->update(['voice_session_ref' => $reply['session_id']]);
        return new VoiceSessionHandle($reply['session_id'], $request->hostContext());
    }

    /** Reconcile stale voice attempts without opening or replaying a provider session. */
    public function reconcile(string $school): void
    {
        $rows = DB::table('cllm_metering_records')->where(['tenant_ref' => $school, 'provider' => 'loqum'])
            ->whereNotNull('voice_dispatch_request')->whereIn('state', ['reserved', 'dispatching', 'unknown', 'settle_pending'])
            ->where('updated_at', '<', now()->subSeconds(900))->orderBy('updated_at')->limit(100)->get();
        $coordinator = app(ReservationCoordinator::class);
        foreach ($rows as $call) {
            $reservation = $call->external_reservation_ref;
            $status = CommerceWireQuotaDebitAdapter::body(app(EdufyTarifflerQuotaDebitAdapter::class)->statusV2($reservation, ['reservation_id' => $reservation]));
            if ($status['state'] === 'held' || $status['attempt'] !== 'exec:'.$call->physical_call_id.':1') {
                continue;
            }
            if ($call->state === 'reserved') {
                $coordinator->markDispatching($call->call_id, 'dispatch:'.$call->physical_call_id, $status['fence'], 1);
            }
            if (in_array($call->state, ['reserved', 'dispatching'], true)) {
                $coordinator->markUnknown($call->call_id);
            }
            $binding = new AttemptBinding(physicalCallId: $call->physical_call_id, logicalRequestId: $call->logical_request_id,
                reservationId: $reservation, dispatchFence: $status['fence']);
            $spec = new ModelSpec('loqum', $call->model, billingMode: BillingMode::from($call->billing_mode));
            $proof = app(ReceiptStore::class)->inspect($binding, null, 'dispatch:'.$call->physical_call_id, AgeltoOperationPurpose::Generate, $spec);
            if ($proof !== null && $call->voice_session_ref !== null) {
                $session = AiSession::query()->where('school_id', $school)->findOrFail($call->logical_request_id);
                $this->close(new VoiceSessionHandle($call->voice_session_ref, (new VoiceSessionRequest($session->id, $session->student_id))->hostContext()));
            } else {
                $coordinator->settleConservatively($call->call_id, 'timeout_conservative_capture');
            }
        }
    }

    private function calls(AiSession $session): \Illuminate\Database\Query\Builder
    {
        return DB::table('cllm_metering_records')->where(['tenant_ref' => $session->school_id, 'call_id' => $session->id, 'provider' => 'loqum']);
    }

    public function close(VoiceSessionHandle $handle): void
    {
        $session = AiSession::query()->whereKey($handle->hostContext['session_id'])->where('student_id', $handle->hostContext['student_id'])->firstOrFail();
        $rows = $this->calls($session)->where('voice_session_ref', $handle->externalSessionId);
        $call = $rows->firstOrFail();
        if ($call->state === 'settled') {
            return;
        }
        $spec = new ModelSpec('loqum', $call->model, billingMode: BillingMode::from($call->billing_mode));
        $binding = new AttemptBinding(physicalCallId: $call->physical_call_id, logicalRequestId: $call->logical_request_id,
            reservationId: $call->external_reservation_ref, dispatchFence: $call->dispatch_fence);
        $store = app(ReceiptStore::class);
        $proof = $store->inspect($binding, null, $call->external_dispatch_key, AgeltoOperationPurpose::Generate, $spec);
        if ($proof === null) {
            $raw = $this->call('close', ['session_id' => $handle->externalSessionId]);
            $proof = $store->put(new ReceiptEnvelope($binding, $call->external_dispatch_key, AgeltoOperationPurpose::Generate, 200, $raw), $spec);
        } else {
            $bytes = $store->inspect(config('controllm.receipts_path').'/'.$binding->physicalCallId.'.json', $proof->pinnedReceiptSha256);
            $raw = json_decode($bytes, true, flags: JSON_THROW_ON_ERROR)['body'];
        }
        $usage = $proof->receipt->usage;
        if ($usage === null || ! $proof->receipt->usageVerified || $usage->hasUnknownCounters()) {
            throw new LogicException('Missing confirmed Loqum usage.');
        }
        $breakdown = array_diff_key($usage->toArray(), array_flip(['schema_version', 'unknown', 'usage_confirmed', 'usage_digest', 'attribution']));
        $attestation = app(ProviderReceiptAttestor::class)->attest('provider:loqum:'.$call->physical_call_id, $raw,
            'exec:'.$call->physical_call_id.':1', $call->external_reservation_ref, $call->dispatch_fence, $breakdown);
        $rows->whereNull('voice_receipt')->update(['voice_receipt' => json_encode(['proof' => $attestation, 'breakdown' => $breakdown], JSON_THROW_ON_ERROR)]);
        $coordinator = app(ReservationCoordinator::class);
        if (in_array($call->state, ['unknown', 'settled_conservative', 'refund_pending', 'overdraft_pending'], true)) {
            $coordinator->reconcileLateReceipt($session->id, $proof);
        } else {
            $coordinator->settle(new SettleCallCommand($session->id, receipt: $proof));
        }
        $reply = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        event('aicore.loqum.usage', [$handle, $usage]);
        foreach ($reply['transcripts'] ?? [] as $transcript) {
            foreach ($this->listeners as $listener) {
                $listener($transcript, $handle);
            }
        }
    }

    public function onTranscript(callable $listener): void
    {
        $this->listeners[] = $listener;
    }

    private function call(string $action, array $payload): string
    {
        $config = config('aicore.providers.loqum');
        if (DB::transactionLevel() !== 0 || empty($config['url']) || empty($config['credential'])) {
            throw new LogicException('Missing Loqum transport.');
        }
        return Http::withToken($config['credential'])->withoutRedirecting()->timeout(20)
            ->post(rtrim($config['url'], '/').'/'.$action, $payload)->throw()->body();
    }
}
