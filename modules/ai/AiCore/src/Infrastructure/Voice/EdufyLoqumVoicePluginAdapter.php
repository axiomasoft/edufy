<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Voice;

use AiCore\Application\Interactive\Consent\InteractiveConsentGate;
use AiCore\Contracts\VoiceSessionHandle;
use AiCore\Contracts\VoiceSessionRequest;
use AiCore\Domain\Models\AiRunIntent;
use AiCore\Domain\Models\AiTask;
use AiCore\Domain\Sessions\Enums\AiSessionStatus;
use AiCore\Domain\Sessions\Models\AiSession;
use Closure;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\WireException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/** School-side authorization and durable media state. No school fields cross the plugin port. */
class EdufyLoqumVoicePluginAdapter
{
    public function __construct(private readonly InteractiveConsentGate $consent) {}

    public function authorize(VoiceSessionRequest $request): array
    {
        $session = AiSession::query()->whereKey($request->sessionId)->where('student_id', $request->studentId)->firstOrFail();
        $state = $session->voice_continuity ?? [];
        if ($session->school_id === null || $session->initiated_by === null || $session->status !== AiSessionStatus::Active
            || $session->closure_operation_id !== null || isset($state['session'])
            || ($state['service_context'] ?? $request->serviceContext) !== $request->serviceContext) {
            throw new WireException(ErrorCode::Forbidden);
        }
        $this->consent->assertVoiceProcessing($request->studentId);
        $profile = config('aicore.voice.profile');
        $free = in_array($profile, ['synthetic', 'lab'], true)
            && config('aicore.paid_profile_enabled', false) === false
            && config('aicore.voice.pricing_decision') === 'free'
            && (! array_key_exists('pricing_decision', $session->learning_context ?? [])
                || $session->learning_context['pricing_decision'] === 'free')
            && ! $this->hasPaidRun($session);

        return ['pricing_decision' => $free ? 'free' : 'paid', 'profile' => $profile, 'state' => $state];
    }

    private function hasPaidRun(AiSession $session): bool
    {
        $paidIntent = AiRunIntent::query()->whereColumn('ai_run_intents.school_id', 'ai_tasks.school_id')
            ->where(static fn (Builder $link) => $link->whereColumn('ai_run_intents.task_id', 'ai_tasks.id')
                ->orWhereColumn('ai_run_intents.operation_id', 'ai_tasks.operation_id'))
            ->where(static fn (Builder $intent) => $intent->whereNull('pricing_decision')
                ->orWhere('pricing_decision', '!=', 'free')->orWhereNotNull('reservation_id'));

        // Live turns use external_session_id. The session's own task is normally assigned only at closure.
        return AiTask::query()->where('ai_tasks.school_id', $session->school_id)
            ->where(static function (Builder $link) use ($session): void {
                $link->where('external_session_id', $session->id);
                if ($session->ai_task_id !== null) {
                    $link->orWhere('id', $session->ai_task_id);
                }
            })
            ->where(static fn (Builder $task) => $task->whereNull('pricing_decision')
                ->orWhere('pricing_decision', '!=', 'free')->orWhereNotNull('reservation_id')
                ->orWhereNotNull('credit_account_id')->orWhereExists($paidIntent))
            ->exists();
    }

    public function pin(VoiceSessionHandle $handle, string $serviceContext, array $view): void
    {
        $this->update($handle, static function (array &$state, AiSession $session) use ($handle, $serviceContext, $view): void {
            if ($session->status !== AiSessionStatus::Active || $session->closure_operation_id !== null || isset($state['session'])
                || ($state['service_context'] ?? $serviceContext) !== $serviceContext
                || ($state['capabilities_digest'] ?? $view['capabilities_digest']) !== $view['capabilities_digest']
                || ($state['request_digest'] ?? $view['request_digest']) !== $view['request_digest']) {
                throw new WireException(ErrorCode::Conflict);
            }
            $state += [
                'provider_session' => $handle->externalSessionId, 'service_context' => $serviceContext,
                'capabilities_digest' => $view['capabilities_digest'], 'request_digest' => $view['request_digest'],
                'media_epoch' => $view['media_epoch'], 'attempt_ref' => $view['attempt_ref'] ?? $handle->hostContext['session_id'],
                'epoch' => 0, 'bindings' => [], 'utterances' => [], 'receipts' => [], 'audio_items' => [],
            ];
        });
    }

    public function closeMedia(VoiceSessionHandle $handle, string $reason): string
    {
        return $this->update($handle, static function (array &$state) use ($handle, $reason): string {
            if (($state['provider_session'] ?? null) !== $handle->externalSessionId) {
                throw new WireException(ErrorCode::Conflict);
            }
            $state['session'] ??= ['closed_reason' => $reason, 'closure_revision' => 1];
            foreach (['bindings', 'utterances'] as $collection) {
                foreach ($state[$collection] as $key => $record) {
                    if (! isset($record['closed_reason'])) {
                        $state[$collection][$key]['closed_reason'] = $reason;
                        $state[$collection][$key]['closure_revision']++;
                    }
                }
            }

            return $state['attempt_ref'] ?? $handle->hostContext['session_id'];
        });
    }

    private function update(VoiceSessionHandle $handle, Closure $change): mixed
    {
        return DB::transaction(static function () use ($handle, $change): mixed {
            $query = AiSession::query()->whereKey($handle->hostContext['session_id'])
                ->where('student_id', $handle->hostContext['student_id']);
            $query->lockForUpdate();
            $session = $query->firstOrFail();
            $state = $session->voice_continuity ?? [];
            if (($state['provider_session'] ?? $handle->externalSessionId) !== $handle->externalSessionId) {
                throw new WireException(ErrorCode::Conflict);
            }
            $result = $change($state, $session);
            $session->forceFill(['voice_continuity' => $state])->save();

            return $result;
        });
    }
}
