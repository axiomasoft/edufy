<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Services;

use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Marketplace\Application\Ports\Moderation\PrescreenPort;
use Marketplace\Domain\Market\Enums\MktSubmissionStatus;
use Marketplace\Domain\Market\Models\MktSubmission;
use Throwable;

final readonly class MarketPrescreenRunner
{
    public function __construct(
        private StateMachinePort|false|null $machines = null,
        private PrescreenPort|false|null $prescreen = null,
        private TenantContext|false|null $tenant = null,
    ) {}

    public function run(string $submissionId): string
    {
        RuntimeOwnerAdmission::requireFor('commerce.domain.market.services.marketprescreenrunner.run', 'commerce');

        return RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class)->runFor(TenantKey::platform(), function () use ($submissionId): string {
            $submission = MktSubmission::query()->findOrFail($submissionId);
            if ($submission->status === MktSubmissionStatus::InReview) {
                return $submission->status->value;
            }
            if ($submission->status === MktSubmissionStatus::Submitted) {
                RuntimeOwnerAdmission::resolveCollaborator($this->machines, StateMachinePort::class)->fire(edge: 'course.start_prescreen', subjectType: 'mkt_submission', subjectId: $submissionId, actorId: null);
                $submission->refresh();
            }
            if ($submission->status !== MktSubmissionStatus::Prescreen) {
                return $submission->status->value;
            }

            // The named transition has committed: owner IO must happen outside its SQL locks.
            $this->recordStart(subject: $submission->attributesToArray());

            return RuntimeOwnerAdmission::resolveCollaborator($this->machines, StateMachinePort::class)->fire(
                edge: 'course.queue_for_review',
                subjectType: 'mkt_submission',
                subjectId: $submissionId,
                actorId: null,
                payload: ['_settled' => true],
            );
        });
    }

    /**
     * @param  array<string, mixed>  $subject
     */
    public function recordStart(array $subject): null
    {
        RuntimeOwnerAdmission::requireFor('commerce.domain.market.services.marketprescreenrunner.recordStart', 'commerce');
        $id = $subject['id'] ?? null;
        if (! is_string($id)) {
            return null;
        }
        $submission = MktSubmission::query()->findOrFail($id);
        try {
            $result = RuntimeOwnerAdmission::resolveCollaborator($this->prescreen, PrescreenPort::class)->start(verification: [
                'id' => $submission->id,
                'listing_id' => $submission->listing_id,
                'subject_type' => 'mkt_submissions',
            ]);
        } catch (Throwable) {
            $result = ['unconfigured' => true];
        }

        $updates = ['prescreen_verdict' => $this->verdict($result)];
        $taskId = $this->taskId($result);
        if ($taskId !== null) {
            try {
                MktSubmission::query()->whereKey($id)->update([...$updates, 'ai_task_id' => $taskId]);

                return null;
            } catch (QueryException) {
                // Порт вернул ссылку, которой нет в ai_tasks: заявка всё равно ждёт человека.
            }
        }
        MktSubmission::query()->whereKey($id)->update($updates);

        return null;
    }

    /**
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>  $payload
     */
    public function readyForHuman(array $subject, array $payload): bool
    {
        if (($payload['_settled'] ?? false) === true) {
            return true;
        }

        return is_string($subject['prescreen_verdict'] ?? null) && $subject['prescreen_verdict'] !== '';
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function verdict(array $result): string
    {
        if (($result['unconfigured'] ?? false) === true) {
            return 'held_without_case';
        }
        $reasons = is_array($result['reasons'] ?? null) ? $result['reasons'] : [];
        $raw = is_string($result['verdict'] ?? null) ? $result['verdict'] : 'hold';
        if ($raw === 'reject' || in_array('hard_block', $reasons, true)) {
            return 'hard_block';
        }

        return in_array($raw, ['allow', 'hold', 'reject'], true) ? $raw : 'hold';
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function taskId(array $result): ?string
    {
        $taskId = $result['task_id'] ?? null;
        if (! is_string($taskId) || ! Str::isUuid($taskId)) {
            return null;
        }

        return $taskId;
    }
}
