<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Voice\Drivers;

use AgenTools\Ports\VoicePluginPort;
use AiCore\Application\Ports\ControLLM\ReceiptStorePort;
use AiCore\Application\Ports\ControLLM\ReservationCoordinatorPort;
use AiCore\Application\Ports\ControLLM\SettleCallCommand;
use AiCore\Application\Ports\Voice\VoiceSessionReconciler;
use AiCore\Contracts\VoiceSessionHandle;
use AiCore\Contracts\VoiceSessionPort;
use AiCore\Contracts\VoiceSessionRequest;
use AiCore\Infrastructure\ControLLM\CommerceWireQuotaDebitAdapter;
use AiCore\Infrastructure\ControLLM\EdufyTarifflerQuotaDebitAdapter;
use AiCore\Infrastructure\Voice\EdufyLoqumVoicePluginAdapter;
use ControLlm\Domain\Dto\Metering\AttemptBinding;
use ControLlm\Domain\Dto\Metering\ModelSpec;
use ControLlm\Domain\Enums\BillingMode;
use ControLlm\Domain\Enums\OperationPurpose;
use Illuminate\Support\Facades\DB;
use LogicException;
use RuntimeException;
use Throwable;

final class LoqumVoiceSessionDriver implements VoiceSessionPort, VoiceSessionReconciler
{
    private array $listeners = [];

    public function __construct(
        private readonly ?VoicePluginPort $plugin,
        private readonly EdufyLoqumVoicePluginAdapter $host,
    ) {}

    private function port(): VoicePluginPort
    {
        return $this->plugin ?? throw new LogicException('VOICE_LOQUM_DISABLED');
    }

    public function open(VoiceSessionRequest $request): VoiceSessionHandle
    {
        $plugin = $this->port();
        $admission = $this->host->authorize($request);
        if ($admission['pricing_decision'] !== 'free' || ! in_array($admission['profile'], ['synthetic', 'lab'], true)) {
            throw new LogicException('PAID_VOICE_DISABLED_V1');
        }
        $state = $admission['state'];
        if (isset($state['provider_session'], $state['capabilities_digest'])) {
            return new VoiceSessionHandle($state['provider_session'], $request->hostContext());
        }

        $capabilities = $plugin->capabilities();
        $pin = $capabilities['capabilities_digest'] ?? null;
        if (($capabilities['contract'] ?? null) !== 'voice-capabilities/1'
            || ! is_string($pin) || ! preg_match('/^sha-256:[0-9a-f]{64}$/D', $pin)
            || ! in_array($capabilities['features']['live_audio'] ?? null, ['ready', 'degraded'], true)) {
            throw new LogicException('voice_capabilities_unavailable');
        }
        $payload = ['host' => ['session_ref' => $request->sessionId], 'host_capabilities_digest' => $pin];
        try {
            $view = $plugin->openSession($payload);
        } catch (RuntimeException $error) {
            if ($error->getCode() >= 400 && $error->getCode() < 500) {
                throw $error;
            }
            $view = $plugin->findSessionByRef($request->sessionId) ?? throw $error;
        }
        if (($view['capabilities_digest'] ?? null) !== $pin || ! is_string($view['session_id'] ?? null)
            || $view['session_id'] === '' || ! is_string($view['request_digest'] ?? null) || $view['request_digest'] === ''
            || ! is_int($view['media_epoch'] ?? null) || $view['media_epoch'] < 1
            || ($view['host']['session_ref'] ?? $request->sessionId) !== $request->sessionId) {
            throw new LogicException('session_conflict');
        }
        $handle = new VoiceSessionHandle($view['session_id'], $request->hostContext());
        try {
            $this->host->pin($handle, $request->serviceContext, $view);
        } catch (Throwable $error) {
            // A concurrent withdrawal must not leave the newly allocated room running.
            $plugin->closeSession($handle->externalSessionId, 'session_closed');
            $this->readUsageReceipt($handle, $view['attempt_ref'] ?? $request->sessionId);
            throw $error;
        }
        if ($this->closed($view)) {
            $attempt = $this->host->closeMedia($handle, $view['close_reason'] ?? 'session_closed');
            $this->readUsageReceipt($handle, $attempt);
            throw new LogicException('session_closed');
        }

        return $handle;
    }

    /** Repeating the same PUT reads the worker's finalized live stream without finalizing it on the host. */
    public function openLiveStream(string $sessionId, string $inputKey, array $request): array
    {
        return $this->port()->openUtterance($sessionId, $inputKey, ['mode' => 'live_stream'] + $request);
    }

    public function speak(string $sessionId, string $sessionRef, int $generationEpoch, array $request): array
    {
        try {
            $reply = $this->dispatchSpeak($sessionId, $request);
        } catch (RuntimeException $error) {
            if ($error->getCode() !== 409 || ! str_contains($error->getMessage(), 'stale_media_epoch')) {
                throw $error;
            }
            $current = $this->port()->findSessionByRef($sessionRef);
            if (($current['session_id'] ?? null) !== $sessionId || ($current['generation_epoch'] ?? null) !== $generationEpoch
                || ! is_int($current['media_epoch'] ?? null) || $current['media_epoch'] <= $request['media_epoch']
                || $this->closed($current)) {
                throw $error;
            }
            $request['media_epoch'] = $current['media_epoch'];
            $reply = $this->dispatchSpeak($sessionId, $request);
        }
        if (($reply['host_generation_ref'] ?? null) !== $request['host_generation_ref']
            || ($reply['speak_key'] ?? null) !== $request['speak_key']
            || ($reply['generation_epoch'] ?? null) !== $generationEpoch + 1) {
            throw new LogicException('voice_generation_conflict');
        }

        return ['media_epoch' => $request['media_epoch']] + $reply;
    }

    private function dispatchSpeak(string $sessionId, array $request): array
    {
        try {
            return $this->port()->speak($sessionId, $request);
        } catch (RuntimeException $error) {
            if ($error->getCode() >= 400 && $error->getCode() < 500) {
                throw $error;
            }

            return $this->port()->findSpeak($sessionId, $request['speak_key']) ?? throw $error;
        }
    }

    private function closed(array $view): bool
    {
        return isset($view['close_reason']) || isset($view['closed_at']) || ($view['status'] ?? $view['state'] ?? null) === 'closed';
    }

    public function interrupt(string $sessionId, int $generationEpoch, int $mediaEpoch, string $reason, ?int $offset = null): void
    {
        $request = ['generation_epoch' => $generationEpoch, 'media_epoch' => $mediaEpoch, 'reason' => $reason];
        if ($offset !== null) {
            $request['interrupted_at_ms'] = $offset;
        }
        $this->port()->interrupt($sessionId, $request);
    }

    public function close(VoiceSessionHandle $handle): void
    {
        $this->closeSession($handle, 'session_closed', 0, 1);
    }

    public function closeSession(VoiceSessionHandle $handle, string $reason, int $generationEpoch, int $mediaEpoch): void
    {
        try {
            if ($reason === 'consent_withdrawn' && $generationEpoch > 0) {
                $this->interrupt($handle->externalSessionId, $generationEpoch, $mediaEpoch, $reason);
            }
        } finally {
            try {
                $attempt = $this->host->closeMedia($handle, reason: $reason);
            } finally {
                $this->port()->closeSession($handle->externalSessionId, $reason);
            }
            $this->readUsageReceipt($handle, $attempt);
        }
    }

    public function readUsageReceipt(VoiceSessionHandle $handle, string $attemptRef): ?array
    {
        $receipt = $this->port()->readUsageReceipt($handle->externalSessionId, $attemptRef);
        if ($receipt !== null) {
            if (($receipt['attempt_ref'] ?? null) !== $attemptRef || ! in_array($receipt['status'] ?? null, ['provisional', 'final'], true)) {
                throw new LogicException('voice_usage_conflict');
            }
            event('aicore.loqum.usage', [$handle, $receipt]);
        }

        return $receipt;
    }

    /** Reconcile stale voice attempts without opening or replaying a provider session. */
    public function reconcile(string $school): void
    {
        $rows = DB::table('cllm_metering_records')->where(['tenant_ref' => $school, 'provider' => 'loqum'])
            ->whereNotNull('voice_dispatch_request')->whereIn('state', ['reserved', 'dispatching', 'unknown', 'settle_pending'])
            ->where('updated_at', '<', now()->subSeconds(900))->orderBy('updated_at')->limit(100)->get();
        $coordinator = app(ReservationCoordinatorPort::class);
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
            $proof = app(ReceiptStorePort::class)->inspect($binding, null, 'dispatch:'.$call->physical_call_id, OperationPurpose::Generate, $spec);
            if ($proof === null) {
                $coordinator->settleConservatively($call->call_id, 'timeout_conservative_capture');
            } elseif ($proof->receipt->usage === null || ! $proof->receipt->usageVerified || $proof->receipt->usage->hasUnknownCounters()) {
                throw new LogicException('Missing confirmed Loqum usage.');
            } elseif ($call->state === 'settle_pending') {
                $coordinator->settle(new SettleCallCommand($call->call_id, receipt: $proof));
            } else {
                $coordinator->reconcileLateReceipt($call->call_id, $proof);
            }
        }
    }

    public function onTranscript(callable $listener): void
    {
        $this->listeners[] = $listener;
    }

    public function transcript(VoiceSessionHandle $handle, string $text): void
    {
        foreach ($this->listeners as $listener) {
            $listener($text, $handle);
        }
    }
}
