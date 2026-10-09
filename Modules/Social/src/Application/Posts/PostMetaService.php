<?php

declare(strict_types=1);

namespace Social\Application\Posts;

use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\StudentEnrollment;
use Identity\Contracts\ConsentScope;
use Identity\Contracts\ConsentService;
use Social\Application\SocialGateException;
use Social\Domain\Enums\PostMetaKind;
use Social\Domain\Models\PostMeta;

final readonly class PostMetaService
{
    public function __construct(private ConsentService|false|null $consents = null) {}

    /**
     * @param  list<string>|null  $depictedStudentIds
     */
    public function createWithPost(
        string $sockitPostRef,
        ?string $schoolId,
        PostMetaKind $kind = PostMetaKind::Post,
        ?string $aboutStudentId = null,
        ?array $depictedStudentIds = null,
        ?string $sourcePostRef = null,
        ?string $aiTaskId = null,
    ): PostMeta {
        $this->assertPublicationMetadata(
            schoolId: $schoolId, aboutStudentId: $aboutStudentId,
            depictedStudentIds: $depictedStudentIds,
        );

        \Social\Infrastructure\Composition\OwnerAdmission::require('community.application.posts.postmetaservice.createWithPost');
        return PostMeta::query()->create([
            'sockit_post_ref' => $sockitPostRef,
            'school_id' => $schoolId,
            'kind' => $kind,
            'about_student_id' => $aboutStudentId,
            'depicted_student_ids' => $depictedStudentIds,
            'source_post_ref' => $sourcePostRef,
            'ai_task_id' => $aiTaskId,
        ]);
    }

    /** @param list<string>|null $depictedStudentIds */
    public function assertPublicationMetadata(
        ?string $schoolId,
        ?string $aboutStudentId,
        ?array $depictedStudentIds,
        bool $isPublic = false,
    ): void {
        if ($aboutStudentId !== null) {
            $this->assertAboutStudentMembership(aboutStudentId: $aboutStudentId, schoolId: $schoolId);
        }
        $studentIds = $depictedStudentIds ?? [];
        if ($isPublic && $aboutStudentId !== null) {
            $studentIds[] = $aboutStudentId;
        }
        if ($studentIds !== []) {
            $this->assertMediaPublicationConsents(
                studentIds: array_values(array_unique($studentIds)), schoolId: $schoolId,
            );
        }
    }

    /**
     * @param  list<string>  $studentIds
     */
    public function assertMediaPublicationConsents(array $studentIds, ?string $schoolId): void
    {
        \Social\Infrastructure\Composition\OwnerAdmission::require('community.application.posts.postmetaservice.assertMediaPublicationConsents');
        foreach ($studentIds as $studentId) {
            $consent = \Social\Infrastructure\Composition\OwnerAdmission::resolve($this->consents, \Identity\Contracts\ConsentService::class)->current(
                studentId: $studentId,
                type: 'media_publication',
                scope: ConsentScope::School,
                schoolId: $schoolId,
            );

            if ($consent === null || ! $consent->granted) {
                throw new SocialGateException('media_publication consent is required for depicted students.');
            }
        }
    }

    public function assertAboutStudentMembership(string $aboutStudentId, ?string $schoolId): void
    {
        \Social\Infrastructure\Composition\OwnerAdmission::require('community.application.posts.postmetaservice.assertAboutStudentMembership');
        if ($schoolId === null) {
            throw new SocialGateException('about_student_id requires a school context.');
        }

        $enrolled = SchoolEnrollment::query()
            ->where(column: 'student_id', operator: '=', value: $aboutStudentId)
            ->where(column: 'school_id', operator: '=', value: $schoolId)
            ->whereIn(column: 'status', values: ['active', 'academic_leave'])
            ->exists()
            || StudentEnrollment::query()
                ->where(column: 'student_id', operator: '=', value: $aboutStudentId)
                ->where(column: 'school_id', operator: '=', value: $schoolId)
                ->where(column: 'is_active', operator: '=', value: true)
                ->exists();

        if (! $enrolled) {
            throw new SocialGateException('about_student_id must belong to the surface school.');
        }
    }
}
