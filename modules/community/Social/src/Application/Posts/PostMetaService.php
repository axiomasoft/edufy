<?php

declare(strict_types=1);

namespace Social\Application\Posts;

use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Social\Application\Ports\Identity\ConsentScope;
use Social\Application\Ports\Identity\ConsentService;
use Social\Application\Ports\School\SchoolAudience;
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

        RuntimeOwnerAdmission::requireFor('community.application.posts.postmetaservice.createWithPost', 'community');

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
        RuntimeOwnerAdmission::requireFor('community.application.posts.postmetaservice.assertMediaPublicationConsents', 'community');
        foreach ($studentIds as $studentId) {
            $consent = RuntimeOwnerAdmission::resolveCollaborator($this->consents, ConsentService::class)->current(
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
        RuntimeOwnerAdmission::requireFor('community.application.posts.postmetaservice.assertAboutStudentMembership', 'community');
        if ($schoolId === null) {
            throw new SocialGateException('about_student_id requires a school context.');
        }

        $enrolled = app(SchoolAudience::class)->isStudentEnrolled(studentId: $aboutStudentId, schoolId: $schoolId);

        if (! $enrolled) {
            throw new SocialGateException('about_student_id must belong to the surface school.');
        }
    }
}
