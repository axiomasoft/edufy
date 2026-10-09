<?php

declare(strict_types=1);

namespace Showcase\Application;

use LogicException;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Support\ModelSnapshot;
use Showcase\Contracts\ShowcaseWriter as ShowcaseWriterContract;
use Showcase\Domain\Enums\EnrollmentRequestStatus;
use Showcase\Domain\Enums\PageStatus;
use Showcase\Domain\Events\EnrollmentRequestCreated;
use Showcase\Domain\Events\EnrollmentRequestDecided;
use Showcase\Domain\Models\EnrollmentRequest;
use Showcase\Domain\Models\Page;
use Showcase\Domain\Models\Site;

final readonly class ShowcaseWriter implements ShowcaseWriterContract
{
    public function __construct(
        private StateMachinePort $machines,
        private EventBus $events,
        private EventRegistry $registry,
        private TenantContext $tenant,
    ) {}

    /** @param array<string, mixed>|null $settings */
    public function createSite(string $schoolId, string $slug, string $title, ?array $settings = null): string
    {
        $siteId = Site::query()->create([
            'school_id' => $schoolId,
            'slug' => $slug,
            'title' => $title,
            'settings' => $settings,
        ])->getKey();

        if (! is_string($siteId)) {
            throw new LogicException('Site identifier must be a UUID string.');
        }

        return $siteId;
    }

    public function publishSite(string $siteId, string $actorId): void
    {
        Site::query()->whereKey($siteId)->update([
            'is_published' => true,
            'published_at' => now(),
        ]);
    }

    public function upsertPage(string $siteId, string $slug, string $title, array $blocks, int $sortOrder = 0): string
    {
        $page = Page::query()->updateOrCreate(
            attributes: ['site_id' => $siteId, 'slug' => $slug],
            values: ['title' => $title, 'blocks' => $blocks, 'sort_order' => $sortOrder],
        );
        $pageId = $page->getKey();

        if (! is_string($pageId)) {
            throw new LogicException('Page identifier must be a UUID string.');
        }

        return $pageId;
    }

    public function publishPage(string $pageId, string $actorId): void
    {
        Page::query()->whereKey($pageId)->update([
            'status' => PageStatus::Published->value,
            'published_at' => now(),
        ]);
    }

    public function submitRequest(
        string $siteId,
        string $parentName,
        string $phone,
        ?string $email = null,
        ?string $comment = null,
        ?string $studentUserId = null,
        ?string $actorId = null,
    ): string {
        return $this->machines->create(
            edge: 'enrollment.request',
            subjectType: 'enrollment_request',
            payload: $this->creationPayload(
                siteId: $siteId,
                parentName: $parentName,
                phone: $phone,
                email: $email,
                comment: $comment,
                studentUserId: $studentUserId,
            ),
            actorId: $actorId,
        );
    }

    public function registerRequest(
        string $siteId,
        string $parentName,
        string $phone,
        string $actorId,
        ?string $email = null,
        ?int $childGrade = null,
        ?string $comment = null,
        ?string $studentUserId = null,
    ): string {
        return $this->machines->create(
            edge: 'enrollment.register',
            subjectType: 'enrollment_request',
            payload: $this->creationPayload(
                siteId: $siteId,
                parentName: $parentName,
                phone: $phone,
                email: $email,
                comment: $comment,
                studentUserId: $studentUserId,
                childGrade: $childGrade,
            ),
            actorId: $actorId,
        );
    }

    public function takeInReview(string $requestId, string $actorId, ?int $childGrade = null): void
    {
        $payload = $childGrade === null ? [] : ['child_grade' => $childGrade];

        $this->fire(edge: 'enrollment.take_in_review', requestId: $requestId, actorId: $actorId, payload: $payload);
    }

    public function supplementChildGrade(string $requestId, string $actorId, int $childGrade): void
    {
        $this->fire(
            edge: 'enrollment.supplement_child_grade',
            requestId: $requestId,
            actorId: $actorId,
            payload: ['child_grade' => $childGrade],
        );
    }

    public function approve(string $requestId, string $actorId): void
    {
        $this->fire(edge: 'enrollment.approve', requestId: $requestId, actorId: $actorId);
    }

    public function reject(string $requestId, string $actorId, ?string $reason = null): void
    {
        $this->fire(edge: 'enrollment.reject', requestId: $requestId, actorId: $actorId, payload: ['reason' => $reason]);
    }

    public function cancel(string $requestId, string $actorId): void
    {
        $this->fire(edge: 'enrollment.cancel', requestId: $requestId, actorId: $actorId);
    }

    public function activate(
        string $requestId,
        string $studentId,
        string $educationForm,
        string $enrolledAt,
        string $actorId,
        ?string $classId = null,
        ?string $entryOrderId = null,
    ): void {
        app(Enrollment\ActivateRequest::class)->execute(
            requestId: $requestId,
            studentId: $studentId,
            educationForm: $educationForm,
            enrolledAt: $enrolledAt,
            actorId: $actorId,
            classId: $classId,
            entryOrderId: $entryOrderId,
        );
    }

    /** @param array<string, mixed> $payload */
    public function requestAction(array $payload, ?string $actorId): string
    {
        [$siteKey, $schoolId] = $this->resolveSiteFromPayload(payload: $payload);

        $requestId = EnrollmentRequest::query()->create([
            'site_id' => $siteKey,
            'school_id' => $schoolId,
            'parent_name' => $payload['parent_name'],
            'phone' => $payload['phone'],
            'email' => $payload['email'] ?? null,
            'comment' => $payload['comment'] ?? null,
            'child_grade' => $payload['child_grade'] ?? null,
            'student_user_id' => $payload['student_user_id'] ?? null,
            'status' => EnrollmentRequestStatus::New->value,
        ])->getKey();

        if (! is_string($requestId)) {
            throw new LogicException('Enrollment request identifier must be a UUID string.');
        }

        $this->events->publish(new EnrollmentRequestCreated(
            tenant: $this->tenant,
            registry: $this->registry,
            payload: [
                'request_id' => $requestId,
                'site_id' => $siteKey,
                'school_id' => $schoolId,
            ],
            actor: $actorId === null
                ? ['type' => 'system', 'id' => null]
                : ['type' => 'user', 'id' => $actorId],
        ));

        return $requestId;
    }

    /** @param array<string, mixed> $payload */
    public function registerAction(array $payload, ?string $actorId): string
    {
        [$siteKey, $schoolId] = $this->resolveSiteFromPayload(payload: $payload);

        $requestId = EnrollmentRequest::query()->create([
            'site_id' => $siteKey,
            'school_id' => $schoolId,
            'parent_name' => $payload['parent_name'],
            'phone' => $payload['phone'],
            'email' => $payload['email'] ?? null,
            'comment' => $payload['comment'] ?? null,
            'child_grade' => $payload['child_grade'] ?? null,
            'student_user_id' => $payload['student_user_id'] ?? null,
            'status' => EnrollmentRequestStatus::New->value,
        ])->getKey();

        if (! is_string($requestId)) {
            throw new LogicException('Enrollment request identifier must be a UUID string.');
        }

        return $requestId;
    }

    /**
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>  $payload
     */
    public function transitionAction(string $kind, array $subject, array $payload): void
    {
        $requestId = $this->stringField(data: $subject, key: 'id');
        $updates = match ($kind) {
            'take_in_review' => array_filter([
                'processed_by' => $payload['_actor_id'] ?? null,
                'child_grade' => array_key_exists('child_grade', $payload) ? $payload['child_grade'] : null,
            ], fn (mixed $value): bool => $value !== null),
            'supplement_child_grade' => ['child_grade' => $payload['child_grade']],
            'reject' => ['comment' => $payload['reason'] ?? $subject['comment'] ?? null],
            default => [],
        };

        if ($updates !== []) {
            EnrollmentRequest::query()->whereKey($requestId)->update($updates);
        }

        match ($kind) {
            'approve' => $this->emitDecided(
                requestId: $requestId,
                schoolId: $this->stringField(data: $subject, key: 'school_id'),
                decision: 'approved',
                userId: is_string($subject['student_user_id'] ?? null) ? $subject['student_user_id'] : null,
                actorId: is_string($payload['_actor_id'] ?? null) ? $payload['_actor_id'] : null,
            ),
            'reject' => $this->emitDecided(
                requestId: $requestId,
                schoolId: $this->stringField(data: $subject, key: 'school_id'),
                decision: 'rejected',
                userId: is_string($subject['student_user_id'] ?? null) ? $subject['student_user_id'] : null,
                actorId: is_string($payload['_actor_id'] ?? null) ? $payload['_actor_id'] : null,
            ),
            'cancel' => $this->emitDecided(
                requestId: $requestId,
                schoolId: $this->stringField(data: $subject, key: 'school_id'),
                decision: 'cancelled',
                userId: null,
                actorId: is_string($payload['_actor_id'] ?? null) ? $payload['_actor_id'] : null,
            ),
            default => null,
        };
    }

    public function finalizeActivation(string $requestId, string $enrollmentId, string $actorId): void
    {
        EnrollmentRequest::query()->whereKey($requestId)->update([
            'status' => EnrollmentRequestStatus::Enrolled->value,
            'enrollment_id' => $enrollmentId,
            'processed_by' => $actorId,
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{0: string, 1: string}
     */
    private function resolveSiteFromPayload(array $payload): array
    {
        $site = Site::query()->findOrFail($this->stringField(data: $payload, key: 'site_id'));
        $siteKey = ModelSnapshot::scalarKeyString(model: $site);
        $schoolId = $site->getAttribute('school_id');

        if (! is_string($schoolId)) {
            throw new LogicException('Site identifiers must be UUID strings.');
        }

        return [$siteKey, $schoolId];
    }

    /** @param array<string, mixed> $data */
    private function stringField(array $data, string $key): string
    {
        $value = $data[$key] ?? null;
        if (! is_string($value) || $value === '') {
            throw new LogicException("Showcase field [{$key}] must be a non-empty string.");
        }

        return $value;
    }

    /** @return array<string, mixed> */
    private function creationPayload(
        string $siteId,
        string $parentName,
        string $phone,
        ?string $email,
        ?string $comment,
        ?string $studentUserId,
        ?int $childGrade = null,
    ): array {
        return array_filter([
            'site_id' => $siteId,
            'parent_name' => $parentName,
            'phone' => $phone,
            'email' => $email,
            'comment' => $comment,
            'student_user_id' => $studentUserId,
            'child_grade' => $childGrade,
        ], fn (mixed $value): bool => $value !== null);
    }

    /** @param array<string, mixed> $payload */
    private function fire(string $edge, string $requestId, string $actorId, array $payload = []): void
    {
        $this->machines->fire(
            edge: $edge,
            subjectType: 'enrollment_request',
            subjectId: $requestId,
            actorId: $actorId,
            payload: [...$payload, '_actor_id' => $actorId],
        );
    }

    private function emitDecided(
        string $requestId,
        string $schoolId,
        string $decision,
        ?string $userId,
        ?string $actorId,
    ): void {
        $payload = [
            'request_id' => $requestId,
            'school_id' => $schoolId,
            'decision' => $decision,
        ];

        if ($userId !== null) {
            $payload['user_id'] = $userId;
        }

        $this->events->publish(new EnrollmentRequestDecided(
            tenant: $this->tenant,
            registry: $this->registry,
            payload: $payload,
            actor: $actorId === null
                ? ['type' => 'system', 'id' => null]
                : ['type' => 'user', 'id' => $actorId],
        ));
    }
}
