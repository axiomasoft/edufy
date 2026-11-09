<?php

declare(strict_types=1);

namespace AiCore\Application\ChatTranscript;

use AiCore\Application\Ports\Commerce\EntitlementPort;
use AiCore\Application\Ports\Identity\ConsentRecord;
use AiCore\Application\Ports\Identity\ConsentScope;
use AiCore\Application\Ports\Identity\ConsentService;
use AiCore\Application\Ports\Platform\ErasureReviewSource;
use AiCore\Application\Ports\School\SchoolMembershipData;
use AiCore\Application\Ports\School\SchoolMembershipReader;
use AiCore\Domain\Enums\AiTaskStatus;
use AiCore\Domain\Enums\RecommendationStatus;
use AiCore\Domain\Enums\SummaryVisibility;
use AiCore\Domain\Models\AiLessonSummary;
use AiCore\Domain\Models\AiRecommendation;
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

/** Current school audiences over actual published owner rows; IDs and audience labels alone grant nothing. */
final readonly class ArtifactVisibility
{
    public function __construct(private TenantContext $tenant, private SchoolMembershipReader $memberships,
        private ConsentService $consents, private EntitlementPort $commerce, private ErasureReviewSource $erasures,
        private ?WireClient $identity, private ?WireClient $school = null) {}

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
        $this->authenticated($account, $credential, [$account]);
        $accepted = [];
        $enabled = $proofs = [];
        $objects = [...AiLessonSummary::query()->whereIn('id', $ids)->get(), ...AiRecommendation::query()->whereIn('id', $ids)->get()];
        $counts = array_count_values(array_map(static fn (AiLessonSummary|AiRecommendation $object): string => $object->id, $objects));
        foreach ($objects as $artifact) {
            // The public reference has no model discriminator. Never choose a winner for an ambiguous ID.
            if ($counts[$artifact->id] !== 1) {
                continue;
            }
            $agent = $artifact instanceof AiLessonSummary ? 'lesson_summary' : 'recommendations';
            $audience = $artifact instanceof AiLessonSummary ? $artifact->audience : 'parent';
            $published = $artifact instanceof AiLessonSummary ? $artifact->visibility_status === SummaryVisibility::Published
                : $artifact->status === RecommendationStatus::Published;

            if ($artifact->school_id !== $scope->id || ! in_array($audience, ['student', 'parent', 'teacher'], true)
                || ! $published || $artifact->published_at === null || $artifact->tombstoned_at !== null || $artifact->excluded_from_aggregate) {
                continue;
            }
            $task = AiTask::query()->find($artifact->ai_task_id);

            if ($task === null || $task->school_id !== $scope->id || $task->student_id !== $artifact->student_id
                || $task->agent_code !== $agent || $task->status !== AiTaskStatus::Completed) {
                continue;
            }
            $snapshot = $artifact->getRawOriginal();
            $taskSnapshot = $task->getRawOriginal();
            $key = $audience.':'.$artifact->student_id;
            $proofs[$key] ??= $this->current($account, $credential, $scope->id, $artifact->student_id, $audience);

            if (! ($enabled[$agent] ??= $this->commerce->isAgentEnabled($scope->id, $agent))) {
                continue;
            }
            $accepted[$artifact->id] = [$artifact, $snapshot, $taskSnapshot];
        }
        $this->tenant->assertKey($scope);
        foreach ($enabled as $agent => $allowed) {
            if ($allowed && ! $this->commerce->isAgentEnabled($scope->id, $agent)) {
                return $grants;
            }
        }
        foreach ($proofs as $key => $proof) {
            [$audience, $student] = explode(':', $key, 2);

            if ($this->current($account, $credential, $scope->id, $student, $audience) !== $proof) {
                return $grants;
            }
        }
        $this->authenticated($account, $credential, [$account]);
        $this->tenant->assertKey($scope);
        // Re-read actual owner objects after ALL remote IO. A concurrent suppression, audience edit,
        // tombstone, task transition or subject/school change cannot disclose the old snapshot.
        foreach ($accepted as $id => [$original, $snapshot, $taskSnapshot]) {
            $artifact = $original->newQuery()->find($id);
            $taskId = $artifact?->getAttribute('ai_task_id');
            $task = is_string($taskId) ? AiTask::query()->find($taskId) : null;
            $grants[$id] = $artifact !== null && $task !== null
                && $artifact->getRawOriginal() === $snapshot && $task->getRawOriginal() === $taskSnapshot;
        }

        return $grants;
    }

    private function current(string $account, string $credential, string $school, string $student, string $audience): string
    {
        $expires = $this->authenticated($account, $credential, array_values(array_unique([$account, $student])));
        $viewer = $this->memberships->inSchool($account, $school);
        $subject = $this->memberships->inSchool($student, $school);

        if (! $subject->student || ($audience === 'student' && ($account !== $student || ! $viewer->student))
            || ($audience === 'parent' && ! $viewer->parent)) {
            throw new WireException(ErrorCode::Forbidden);
        }
        $link = null;
        $parentConsent = null;

        if ($audience === 'parent') {
            $reply = $this->identity?->call('identity.guardianship.read', ['parent_id' => $account, 'student_ids' => [$student]],
                new CallContext(operationId: CallContext::uuid(), correlationId: CallContext::uuid(),
                    scope: ['type' => 'platform', 'owner' => 'identity', 'id' => null, 'purpose' => 'guardianship.read']));
            $body = is_array($reply?->data) ? ($reply->data['result'] ?? null) : null;
            $links = is_array($body) ? ($body['links'] ?? null) : null;
            $link = is_array($links) && count($links) === 1 ? ($links[0] ?? null) : null;
            $parentConsent = $this->consents->current($student, 'ai_parent_summary', ConsentScope::School, $school);
            $globalParent = $this->tenant->runFor(TenantKey::platform(), fn () => $this->consents->current($student, 'ai_parent_summary', ConsentScope::Platform, null));

            if (! $reply instanceof WireResult || ! $reply->ok() || $reply->pending()
                || ! is_array($link) || ($link['parent_id'] ?? null) !== $account || ($link['student_id'] ?? null) !== $student
                || ! $parentConsent instanceof ConsentRecord || ! $parentConsent->granted
                || $parentConsent->studentId !== $student || $parentConsent->schoolId !== $school
                || $parentConsent->actorId !== $account
                || ($globalParent instanceof ConsentRecord && ! $globalParent->granted)) {
                throw new WireException(ErrorCode::Forbidden);
            }
        }
        $teaching = $audience === 'teacher' ? $this->teaching($account, $student, $school, $viewer) : null;
        $globalBehavior = $this->tenant->runFor(TenantKey::platform(), function () use ($student): ?ConsentRecord {
            $behavior = $this->consents->current($student, 'ai_behavior_analysis', ConsentScope::Platform, null);

            if ($this->erasures->requests($student) !== [] || ($behavior instanceof ConsentRecord && ! $behavior->granted)) {
                throw new WireException(ErrorCode::Forbidden);
            }

            return $behavior;
        });
        $behavior = $this->consents->current($student, 'ai_behavior_analysis', ConsentScope::School, $school);

        if ($behavior instanceof ConsentRecord && ! $behavior->granted) {
            throw new WireException(ErrorCode::Forbidden);
        }
        $consent = $this->consents->current($student, 'personal_data', ConsentScope::School, $school);

        if (! $consent instanceof ConsentRecord || ! $consent->granted || $consent->studentId !== $student || $consent->schoolId !== $school
            || $this->erasures->requests($student) !== [] || $expires <= new DateTimeImmutable) {
            throw new WireException(ErrorCode::Forbidden);
        }

        return hash('sha256', json_encode([$viewer, $subject, $link, $consent, $parentConsent, $globalBehavior, $behavior, $teaching], JSON_THROW_ON_ERROR));
    }

    /** Current own-class educational relationship (Security_Design §3); staff status alone grants nothing.
     * @return array<string,mixed>
     */
    private function teaching(string $account, string $student, string $school, SchoolMembershipData $viewer): array
    {
        if (! $viewer->staffVerified || ! $this->school instanceof WireClient) {
            throw new WireException(ErrorCode::Forbidden);
        }
        $reply = $this->school->call('school.enrollment.verify', ['school_id' => $school, 'student_ids' => [$student]],
            new CallContext(CallContext::uuid(), CallContext::uuid(),
                ['type' => 'school', 'owner' => 'school', 'id' => $school, 'purpose' => 'enrollment.verify']));
        $data = is_array($reply->data) ? ($reply->data['result'] ?? null) : null;
        $students = is_array($data) ? ($data['students'] ?? null) : null;
        $row = is_array($students) && count($students) === 1 ? ($students[0] ?? null) : null;
        $classes = is_array($row) ? ($row['class_ids'] ?? null) : null;
        if (! $reply->ok() || $reply->pending() || ! is_array($row) || ($row['student_id'] ?? null) !== $student
            || ($row['enrolled'] ?? null) !== true || ! is_array($classes)) {
            throw new WireException(ErrorCode::Forbidden);
        }
        foreach ($classes as $id) {
            if (! is_string($id) || ! Str::isUuid($id)) {
                throw new WireException(ErrorCode::Forbidden);
            }
        }
        $shared = array_values(array_intersect($classes, [...$viewer->homeroomClassIds, ...$viewer->teachingClassIds]));
        if ($shared === []) {
            throw new WireException(ErrorCode::Forbidden);
        }
        $structure = $this->school->call('school.structure.read', ['school_id' => $school, 'class_ids' => $shared, 'include' => ['school', 'classes']],
            new CallContext(CallContext::uuid(), CallContext::uuid(),
                ['type' => 'school', 'owner' => 'school', 'id' => $school, 'purpose' => 'structure.read']));
        $facts = is_array($structure->data) ? ($structure->data['result'] ?? null) : null;
        $schoolFacts = is_array($facts) ? ($facts['school'] ?? null) : null;
        $classFacts = is_array($facts) ? ($facts['classes'] ?? null) : null;
        if (! $structure->ok() || $structure->pending() || ! is_array($facts)
            || ! is_array($schoolFacts) || ($schoolFacts['id'] ?? null) !== $school || ($schoolFacts['is_active'] ?? null) !== true
            || ! is_array($classFacts)) {
            throw new WireException(ErrorCode::Forbidden);
        }
        foreach ($classFacts as $class) {
            if (is_array($class) && in_array($class['id'] ?? null, $shared, true) && ($class['school_id'] ?? null) === $school
                && ($class['is_active'] ?? null) === true && ($class['year_is_current'] ?? null) === true) {
                return ['actor' => $account, 'enrollment' => $row, 'structure' => $facts];
            }
        }
        throw new WireException(ErrorCode::Forbidden);
    }

    /** @param list<string> $subjects */
    private function authenticated(string $account, string $credential, array $subjects): DateTimeImmutable
    {
        $response = $this->identity?->call('identity.principals.validate', ['audience' => 'community'],
            new CallContext(operationId: CallContext::uuid(), correlationId: CallContext::uuid(),
                scope: ['type' => 'platform', 'owner' => 'identity', 'id' => null, 'purpose' => 'principals.validate'],
                actorCredential: $credential));
        $facts = is_array($response?->data) ? ($response->data['result'] ?? null) : null;

        if (! $response instanceof WireResult || ! $response->ok() || $response->pending() || ! is_array($facts)
            || ($facts['account_id'] ?? null) !== $account) {
            throw new WireException(ErrorCode::Forbidden);
        }
        $principalReply = $this->identity->call('identity.principal.resolve', ['account_ids' => $subjects],
            new CallContext(operationId: CallContext::uuid(), correlationId: CallContext::uuid(),
                scope: ['type' => 'platform', 'owner' => 'identity', 'id' => null, 'purpose' => 'principal.resolve']));
        $body = is_array($principalReply->data) ? ($principalReply->data['result'] ?? null) : null;
        $rows = is_array($body) ? ($body['accounts'] ?? null) : null;

        if (! $principalReply->ok() || $principalReply->pending() || ! is_array($rows) || count($rows) !== count($subjects)) {
            throw new WireException(ErrorCode::Forbidden);
        }
        $seen = [];
        foreach ($rows as $principal) {
            $id = is_array($principal) ? ($principal['account_id'] ?? null) : null;

            if (! is_string($id) || ! in_array($id, $subjects, true) || isset($seen[$id]) || ($principal['canonical_id'] ?? null) !== $id
                || ($principal['exists'] ?? null) !== true || ($principal['status'] ?? null) !== 'active' || ($principal['writable'] ?? null) !== true) {
                throw new WireException(ErrorCode::Forbidden);
            }
            $seen[$id] = true;
        }

        $expires = $facts['expires_at'] ?? null;

        if (! is_string($expires) || new DateTimeImmutable($expires) <= new DateTimeImmutable) {
            throw new WireException(ErrorCode::Forbidden);
        }

        return new DateTimeImmutable($expires);
    }
}
