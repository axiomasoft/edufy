<?php

declare(strict_types=1);

namespace AiCore\Application\ChatTranscript;

use AiCore\Application\Ports\Commerce\EntitlementPort;
use AiCore\Application\Ports\Identity\ConsentRecord;
use AiCore\Application\Ports\Identity\ConsentScope;
use AiCore\Application\Ports\Identity\ConsentService;
use AiCore\Application\Ports\Platform\ErasureReviewSource;
use AiCore\Application\Ports\School\SchoolMembershipReader;
use AiCore\Domain\Enums\AiTaskStatus;
use AiCore\Domain\Enums\SummaryVisibility;
use AiCore\Domain\Models\AiLessonSummary;
use AiCore\Domain\Models\AiTask;
use DateTimeImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Client\WireResult;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\WireException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Published student-audience lesson summaries only. A task/result ID alone never grants display. */
final readonly class ArtifactVisibility
{
    public function __construct(private TenantContext $tenant, private SchoolMembershipReader $memberships,
        private ConsentService $consents, private EntitlementPort $commerce, private ErasureReviewSource $erasures,
        private ?WireClient $identity) {}

    /**
     * @param  list<string>  $ids
     * @return array<string,bool>
     */
    public function visible(string $account, array $ids, ?string $credential): array
    {
        $grants = array_fill_keys($ids, false);
        $scope = $this->tenant->key();
        if (config('aicore.chatom.enabled') !== true || DB::transactionLevel() !== 0 || $scope->type !== 'school'
            || $scope->id === null || ! Str::isUuid($account) || $ids === [] || count($ids) > 100
            || ! $this->identity instanceof WireClient || $credential === null || $credential === '') {
            throw new WireException(ErrorCode::Forbidden);
        }
        foreach ($ids as $id) {
            if (! Str::isUuid($id)) {
                throw new WireException(ErrorCode::Invalid);
            }
        }
        $proof = $this->current($account, $credential, $scope->id);
        $accepted = [];
        $enabled = null;
        foreach (AiLessonSummary::query()->whereIn('id', $ids)->get() as $summary) {
            if ($summary->school_id !== $scope->id || $summary->student_id !== $account || $summary->audience !== 'student'
                || $summary->visibility_status !== SummaryVisibility::Published || $summary->published_at === null
                || $summary->tombstoned_at !== null || $summary->excluded_from_aggregate) {
                continue;
            }
            $task = AiTask::query()->find($summary->ai_task_id);
            if ($task === null || $task->school_id !== $scope->id || $task->student_id !== $account
                || $task->agent_code !== 'lesson_summary' || $task->status !== AiTaskStatus::Completed) {
                continue;
            }
            $snapshot = $summary->getRawOriginal();
            $taskSnapshot = $task->getRawOriginal();
            if (! ($enabled ??= $this->commerce->isAgentEnabled($scope->id, 'lesson_summary'))) {
                continue;
            }
            $accepted[$summary->id] = [$snapshot, $taskSnapshot];
        }
        $this->tenant->assertKey($scope);
        $current = $this->current($account, $credential, $scope->id);
        if ($current->id !== $proof->id || $current->policyVersion !== $proof->policyVersion) {
            return $grants;
        }
        // Re-read actual owner objects after ALL remote IO. A concurrent suppression, audience edit,
        // tombstone, task transition or subject/school change cannot disclose the old snapshot.
        foreach ($accepted as $id => [$snapshot, $taskSnapshot]) {
            $summary = AiLessonSummary::query()->find($id);
            $task = $summary === null ? null : AiTask::query()->find($summary->ai_task_id);
            $grants[$id] = $summary !== null && $task !== null
                && $summary->getRawOriginal() === $snapshot && $task->getRawOriginal() === $taskSnapshot;
        }

        return $grants;
    }

    private function current(string $account, string $credential, string $school): ConsentRecord
    {
        $response = $this->identity?->call('identity.principals.validate', ['audience' => 'community'],
            new CallContext(operationId: CallContext::uuid(), correlationId: CallContext::uuid(),
                scope: ['type' => 'platform', 'owner' => 'identity', 'id' => null, 'purpose' => 'principals.validate'],
                actorCredential: $credential));
        $facts = is_array($response?->data) ? ($response->data['result'] ?? null) : null;
        if (! $response instanceof WireResult || ! $response->ok() || $response->pending() || ! is_array($facts)
            || ($facts['account_id'] ?? null) !== $account || ! $this->memberships->inSchool($account, $school)->student) {
            throw new WireException(ErrorCode::Forbidden);
        }
        $principalReply = $this->identity->call('identity.principal.resolve', ['account_ids' => [$account]],
            new CallContext(operationId: CallContext::uuid(), correlationId: CallContext::uuid(),
                scope: ['type' => 'platform', 'owner' => 'identity', 'id' => null, 'purpose' => 'principal.resolve']));
        $body = is_array($principalReply->data) ? ($principalReply->data['result'] ?? null) : null;
        $rows = is_array($body) ? ($body['accounts'] ?? null) : null;
        $principal = is_array($rows) && count($rows) === 1 ? ($rows[0] ?? null) : null;
        if (! $principalReply->ok() || $principalReply->pending() || ! is_array($principal)
            || ($principal['account_id'] ?? null) !== $account || ($principal['canonical_id'] ?? null) !== $account
            || ($principal['exists'] ?? null) !== true || ($principal['status'] ?? null) !== 'active'
            || ($principal['writable'] ?? null) !== true) {
            throw new WireException(ErrorCode::Forbidden);
        }
        $this->tenant->runFor(TenantKey::platform(), function () use ($account): void {
            $behavior = $this->consents->current($account, 'ai_behavior_analysis', ConsentScope::Platform, null);
            if ($this->erasures->requests($account) !== [] || ($behavior instanceof ConsentRecord && ! $behavior->granted)) {
                throw new WireException(ErrorCode::Forbidden);
            }
        });
        $behavior = $this->consents->current($account, 'ai_behavior_analysis', ConsentScope::School, $school);
        if ($behavior instanceof ConsentRecord && ! $behavior->granted) {
            throw new WireException(ErrorCode::Forbidden);
        }
        $consent = $this->consents->current($account, 'personal_data', ConsentScope::School, $school);
        if (! $consent instanceof ConsentRecord || ! $consent->granted || $consent->studentId !== $account || $consent->schoolId !== $school
            || $this->erasures->requests($account) !== []) {
            throw new WireException(ErrorCode::Forbidden);
        }

        $expires = $facts['expires_at'] ?? null;
        if (! is_string($expires) || new DateTimeImmutable($expires) <= new DateTimeImmutable) {
            throw new WireException(ErrorCode::Forbidden);
        }

        return $consent;
    }
}
