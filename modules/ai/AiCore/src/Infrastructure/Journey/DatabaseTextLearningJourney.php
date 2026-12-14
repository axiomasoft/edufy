<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Journey;

use AgenTools\Schema\HashProfileVerifier;
use AiCore\Application\ChatTranscript\TranscriptAuthority;
use AiCore\Contracts\ChatTranscript\AsyncSourceCustodyPort;
use AiCore\Contracts\Journey\TextJourneyTurnReceipt;
use AiCore\Contracts\Journey\TextLearningJourneyPort;
use AiCore\Contracts\Journey\TextPilotAdmissionPort;
use AiCore\Contracts\Run\PaymentGuardPort;
use AiCore\Contracts\Runtime\ManagedRuntimePort;
use AiCore\Domain\Models\AiRunIntent;
use AiCore\Domain\Models\AiTask;
use AiCore\Domain\Models\WireCommand;
use AiCore\Domain\Sessions\Guards\SocraticOutputGuard;
use AiCore\Infrastructure\AgenTools\AgenToolsManagedRuntimeAdapter;
use AiCore\Infrastructure\ChatTranscript\ContentSourceCustodyClient;
use DomainException;
use Illuminate\Support\Facades\DB;

final readonly class DatabaseTextLearningJourney implements TextLearningJourneyPort
{
    public function __construct(private DatabaseTextJourneyRecovery $journal, private TextPilotAdmissionPort $pilot,
        private ManagedRuntimePort $runtime, private AsyncSourceCustodyPort $custody, private SocraticOutputGuard $guard,
        private PaymentGuardPort $payment, private HashProfileVerifier $hashes) {}

    /** @return array<string,mixed> */
    private function profile(string $school, string $session, string $learner, string $purpose): array
    {
        if (! $this->pilot instanceof DatabaseTextPilotAdmission || DB::transactionLevel() !== 0) {
            throw new DomainException('TEXT_ADAPTERS_REQUIRED');
        }
        $p = $this->pilot->current($school, $session, $learner);
        foreach (['channel_ref', 'profile_digest', 'material_digest', 'consent_ref', 'deployment_id', 'selection_revision',
            'model_version', 'provider', 'rules_version', 'instructions', 'topic_id', 'entry_id', 'class_id'] as $field) {
            if (! is_string($p[$field] ?? null) || trim($p[$field]) === '') {
                throw new DomainException('TEXT_PROFILE_INCOMPLETE');
            }
        }
        if (! is_int($p['section_index'] ?? null) || $p['section_index'] < 0
            || ! is_int($p['material_revision'] ?? null) || $p['material_revision'] < 1) {
            throw new DomainException('TEXT_PROFILE_INCOMPLETE');
        }
        $facts = app(TranscriptAuthority::class)->current($p['channel_ref'], $learner, $purpose, null);
        if ($facts['consent_ref'] !== $p['consent_ref'] || $facts['session_ref'] !== $session) {
            throw new DomainException('TEXT_CONSENT_MISMATCH');
        }

        return $p;
    }

    /** @param array<string,mixed> $p */
    private function checkPayment(array $p, string $school, string $learner, string $operation): void
    {
        $id = WireCommand::normalizeOperationUuid($operation);
        $task = AiTask::query()->where('ai_tasks.school_id', $school)->where('operation_id', $id)->first();
        $intent = AiRunIntent::query()->where('ai_run_intents.school_id', $school)->where('operation_id', $id)->first();
        if ($task !== null && ($task->student_id !== $learner || $task->agent_code !== 'tutor_chat_text')) {
            throw new DomainException('TEXT_TASK_MISMATCH');
        }
        // Free text turns have no billing row. Only the server's pinned deployment may price a new task.
        $task ??= new AiTask(['school_id' => $school, 'student_id' => $learner, 'operation_id' => $id,
            'agent_code' => 'tutor_chat_text', 'pricing_decision' => $p['pricing_decision'] ?? null]);
        $this->payment->assertAdmittedForPublication($task, $intent);
    }

    public function admitDeploymentAndStartJourney(string $schoolId, string $sessionId, string $learnerId,
        string $topicId, string $selectionRevision, string $profileDigest, string $materialDigest, string $consentRef,
        string $deploymentId): TextJourneyTurnReceipt
    {
        $p = $this->profile($schoolId, $sessionId, $learnerId, 'chatom.intake');
        if ([$topicId, $selectionRevision, $profileDigest, $materialDigest, $consentRef, $deploymentId] !==
            [$p['topic_id'], $p['selection_revision'], $p['profile_digest'], $p['material_digest'], $p['consent_ref'], $p['deployment_id']]) {
            throw new DomainException('TEXT_SELECTION_MISMATCH');
        }
        $key = ['session', $sessionId];
        $existing = $this->journal->latest($schoolId, $key);
        $digest = $this->hashes->hashV1($schoolId, 'text.profile', $p);
        if ($existing === null) {
            $this->runtime->bindRuntime($schoolId, $sessionId, 'tutor_chat_text', $learnerId, 1, $profileDigest, $consentRef);
            $this->journal->append($schoolId, $key, compact('learnerId', 'consentRef', 'digest'));
        } elseif ($existing['digest'] !== $digest) {
            throw new DomainException('TEXT_SESSION_CONFLICT');
        }

        return new TextJourneyTurnReceipt($schoolId, $sessionId, $learnerId, $p['channel_ref'], '', $sessionId, 0,
            $deploymentId, 'admitted', $profileDigest, $materialDigest, replayed: $existing !== null);
    }

    /** @return array<string,mixed> */
    private function active(string $school, string $session, string $learner, string $channel, string $purpose): array
    {
        $p = $this->profile($school, $session, $learner, $purpose);
        $bound = $this->journal->latest($school, ['session', $session]);
        if ($channel !== $p['channel_ref'] || ($bound['digest'] ?? null) !== $this->hashes->hashV1($school, 'text.profile', $p)) {
            throw new DomainException('TEXT_SESSION_CONFLICT');
        }

        return $p;
    }

    public function executeStudentTurn(string $schoolId, string $sessionId, string $learnerId, string $channelRef,
        string $messageRef, string $operationId, int $turnSequence, string $studentMessage, string $profileDigest,
        string $materialDigest, string $consentRef, string $deploymentId): TextJourneyTurnReceipt
    {
        $p = $this->active($schoolId, $sessionId, $learnerId, $channelRef, 'chatom.intake');
        if ([$profileDigest, $materialDigest, $consentRef, $deploymentId] !==
            [$p['profile_digest'], $p['material_digest'], $p['consent_ref'], $p['deployment_id']]
            || $turnSequence < 1 || trim($studentMessage) === '' || trim($operationId) === '' || trim($messageRef) === '') {
            throw new DomainException('TEXT_TURN_MISMATCH');
        }
        if (! $this->custody instanceof ContentSourceCustodyClient || ! $this->runtime instanceof AgenToolsManagedRuntimeAdapter) {
            throw new DomainException('TEXT_ADAPTERS_REQUIRED');
        }
        $this->checkPayment($p, $schoolId, $learnerId, $operationId);
        $key = ['turn', $sessionId, $operationId];
        $turn = $this->journal->latest($schoolId, $key);
        $replay = $turn !== null;
        $input = $this->hashes->hashV1($schoolId, 'text.input', [$messageRef, $turnSequence, $studentMessage]);
        if ($replay && $turn['input'] !== $input) {
            throw new DomainException('TEXT_IDEMPOTENCY_CONFLICT');
        }
        $lineage = $this->custody->registerLineageBeforeEncryption($schoolId, $sessionId, $operationId,
            $p['entry_id'], $p['material_revision'], 'lesson.read', 'restricted');
        if (! $lineage->allowed) {
            throw new DomainException('TEXT_SOURCE_CLOSED');
        }
        [$material, $check] = $this->custody->passage($schoolId, $sessionId, $learnerId, $p);
        $checkSource = function () use ($check, $schoolId, $sessionId, $messageRef): void {
            $check();
            if ($this->journal->latest($schoolId, ['withdrawn', $sessionId, $messageRef]) !== null) {
                throw new DomainException('TEXT_MESSAGE_WITHDRAWN');
            }
        };
        $publish = function (string $reply) use ($schoolId, $sessionId, $learnerId, $channelRef, $checkSource, $p, $operationId): string {
            $safe = $this->guard->guard(['message' => $reply]);
            $this->active($schoolId, $sessionId, $learnerId, $channelRef, 'chatom.delivery');
            $this->checkPayment($p, $schoolId, $learnerId, $operationId);
            $checkSource();

            return $safe['output']['message'];
        };
        if ($replay) {
            $turn['reply'] = $publish($turn['reply']);
        } else {
            $previous = $this->journal->latest($schoolId, ['history', $sessionId]);
            if ($turnSequence !== ($previous['sequence'] ?? 0) + 1
                || $this->journal->latest($schoolId, ['message', $sessionId, $messageRef]) !== null) {
                throw new DomainException('TEXT_TURN_SEQUENCE_CONFLICT');
            }
            $manifest = array_intersect_key($p, array_flip(['provider', 'deployment_id', 'model_version', 'rules_version',
                'profile_digest', 'selection_revision', 'entry_id', 'material_revision', 'section_index', 'material_digest', 'generation']));
            $request = ['model' => $p['model_version'], 'instructions' => $p['instructions'],
                'evidence' => ['trust' => 'untrusted', 'text' => $material], 'input' => $studentMessage];
            $epoch = $this->journal->latest($schoolId, ['runtime', $sessionId])['executorEpoch'];
            $beforeSend = function () use ($schoolId, $sessionId, $learnerId, $channelRef, $checkSource): void {
                $this->active($schoolId, $sessionId, $learnerId, $channelRef, 'chatom.intake');
                $checkSource();
            };
            $turn = $this->runtime->invoke($schoolId, $sessionId, $operationId, $turnSequence, $epoch, $manifest,
                $request, $beforeSend, $publish) + compact('input', 'messageRef');
            DB::transaction(function () use ($schoolId, $key, $sessionId, $turnSequence, $messageRef, $turn): void {
                $this->journal->append($schoolId, $key, $turn);
                $this->journal->append($schoolId, ['message', $sessionId, $messageRef], ['operation' => $turn['operation']]);
                $this->journal->append($schoolId, ['attempt', $turn['attempt']], $turn, 2);
                $this->journal->append($schoolId, ['history', $sessionId], ['operation' => $turn['operation']], $turnSequence);
            });
        }

        return new TextJourneyTurnReceipt($schoolId, $sessionId, $learnerId, $channelRef, $messageRef, $operationId,
            $turnSequence, $deploymentId, 'turn_completed', $profileDigest, $materialDigest, $turn['reply'], $turn['delivery'],
            (int) ($turn['usage']['input_tokens'] ?? 0), (int) ($turn['usage']['output_tokens'] ?? 0), $turn['latency'],
            'unmetered', $replay, metadata: ['attempt_id' => $turn['attempt'], 'request_hash' => $turn['requestHash'],
                'manifest' => $turn['manifest'], 'usage' => $turn['usage']]);
    }

    public function readJourneyHistoryAndStatus(string $schoolId, string $sessionId, string $learnerId,
        string $channelRef, ?int $afterTurnSequence = null): array
    {
        $p = $this->active($schoolId, $sessionId, $learnerId, $channelRef, 'chatom.display');
        $last = $this->journal->latest($schoolId, ['history', $sessionId])['sequence'] ?? 0;
        $turns = [];
        for ($i = max(0, $afterTurnSequence ?? 0) + 1; $i <= $last; $i++) {
            $slot = $this->journal->latest($schoolId, ['slot', $sessionId, $i]);
            $turn = $this->journal->latest($schoolId, ['turn', $sessionId, $slot['operation']]);
            $this->checkPayment($p, $schoolId, $learnerId, $turn['operation']);
            if ($this->journal->latest($schoolId, ['withdrawn', $sessionId, $turn['messageRef']]) !== null
                || ! $this->custody->verifyDereferenceCustody($schoolId, $sessionId, $turn['operation'], $learnerId, 'lesson.read')->allowed) {
                throw new DomainException('TEXT_SOURCE_CLOSED');
            }
            $turns[] = ['turn_sequence' => $i, 'message_ref' => $turn['messageRef'], 'reply_message_ref' => $turn['delivery'],
                'reply_text' => $this->guard->guard(['message' => $turn['reply']])['output']['message'],
                'profile_digest' => $p['profile_digest'], 'material_digest' => $p['material_digest']];
        }

        return ['school_id' => $schoolId, 'session_id' => $sessionId, 'learner_id' => $learnerId, 'channel_ref' => $channelRef,
            'deployment_id' => $p['deployment_id'], 'status' => 'active', 'turns' => $turns];
    }

    public function continueJourneySession(string $schoolId, string $predecessorSessionId, string $successorSessionId,
        string $learnerId, string $operationId, string $selectionRevision, string $profileDigest, string $materialDigest): TextJourneyTurnReceipt
    {
        $prior = $this->journal->latest($schoolId, ['session', $predecessorSessionId]);
        if (($prior['learnerId'] ?? null) !== $learnerId || $successorSessionId === $predecessorSessionId) {
            throw new DomainException('TEXT_PREDECESSOR_MISMATCH');
        }
        $p = $this->profile($schoolId, $successorSessionId, $learnerId, 'chatom.intake');
        $receipt = $this->admitDeploymentAndStartJourney($schoolId, $successorSessionId, $learnerId, $p['topic_id'],
            $selectionRevision, $profileDigest, $materialDigest, $p['consent_ref'], $p['deployment_id']);
        $key = ['continuation', $successorSessionId];
        $link = $this->journal->latest($schoolId, $key);
        if ($link === null) {
            $this->journal->append($schoolId, $key, compact('predecessorSessionId', 'operationId'));
        } elseif ($link['operationId'] !== $operationId || $link['predecessorSessionId'] !== $predecessorSessionId) {
            throw new DomainException('TEXT_CONTINUATION_CONFLICT');
        }

        return new TextJourneyTurnReceipt($schoolId, $successorSessionId, $learnerId, $receipt->channelRef, '', $operationId,
            0, $receipt->deploymentId, 'continued', $profileDigest, $materialDigest, replayed: $link !== null,
            metadata: ['predecessor_session_id' => $predecessorSessionId]);
    }
}
