<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Services;

use Marketplace\Application\Ports\School\PrescreenPort;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Marketplace\Domain\Market\Enums\MktSubmissionStatus;
use Marketplace\Domain\Market\Models\MktSubmission;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;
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
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.domain.market.services.marketprescreenrunner.run');
        return \Marketplace\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class)->runPlatform(function () use ($submissionId): string {
            $submission = MktSubmission::query()->findOrFail($submissionId);
            if ($submission->status === MktSubmissionStatus::InReview) {
                return $submission->status->value;
            }
            if ($submission->status === MktSubmissionStatus::Submitted) {
                \Marketplace\Infrastructure\Composition\OwnerAdmission::resolve($this->machines, \Edufy\Kernel\StateMachine\StateMachinePort::class)->fire(edge: 'course.start_prescreen', subjectType: 'mkt_submission', subjectId: $submissionId, actorId: null);
                $submission->refresh();
            }
            if ($submission->status !== MktSubmissionStatus::Prescreen) {
                return $submission->status->value;
            }

            return \Marketplace\Infrastructure\Composition\OwnerAdmission::resolve($this->machines, \Edufy\Kernel\StateMachine\StateMachinePort::class)->fire(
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
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.domain.market.services.marketprescreenrunner.recordStart');
        $id = $subject['id'] ?? null;
        if (! is_string($id)) {
            return null;
        }
        $submission = MktSubmission::query()->findOrFail($id);
        try {
            $result = \Marketplace\Infrastructure\Composition\OwnerAdmission::resolve($this->prescreen, \Marketplace\Application\Ports\School\PrescreenPort::class)->start(verification: [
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
