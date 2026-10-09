<?php

declare(strict_types=1);

namespace Social\Infrastructure\Erasure;

use Edufy\Kernel\Lifecycle\ErasureHandler;
use Edufy\Kernel\Lifecycle\ErasureReport;
use Platform\Contracts\LifecycleSchoolDirectory;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Support\ModelSnapshot;
use Social\Contracts\SocialPort;
use Social\Domain\Models\Poll;
use Social\Domain\Models\PollVote;
use Social\Domain\Models\PostMeta;
use Social\Domain\Models\PostPromotion;

final readonly class SocialErasureHandler implements ErasureHandler
{
    public function __construct(
        private SocialPort|false|null $port = null,
        private TenantContext|false|null $tenant = null,
        private LifecycleSchoolDirectory|false|null $schools = null,
    ) {}

    public function erase(string $subjectUserId, ?float $deadline = null): ErasureReport
    {
        \Social\Infrastructure\Composition\OwnerAdmission::require('community.infrastructure.erasure.socialerasurehandler.erase');
        $counts = ['host_rows_anonymized' => 0, 'port_not_implemented' => 0, 'port_failed' => 0];

        \Social\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class)->runPlatform(operation: function () use ($subjectUserId, &$counts): void {
            $counts['host_rows_anonymized'] += ModelSnapshot::intValue(PollVote::query()
                ->where('voter_id', $subjectUserId)
                ->delete());
        });

        foreach (\Social\Infrastructure\Composition\OwnerAdmission::resolve($this->schools, \Platform\Contracts\LifecycleSchoolDirectory::class)->schoolIds() as $schoolId) {
            \Social\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class)->runForSchool(schoolId: $schoolId, operation: function () use ($schoolId, $subjectUserId, &$counts): void {
                $promotionIds = array_values(array_unique(ModelSnapshot::stringList([
                    ...PostPromotion::query()->where('school_id', $schoolId)->where('about_student_id', $subjectUserId)->pluck('id')->all(),
                    ...PostPromotion::query()->where('school_id', $schoolId)->where('author_user_id', $subjectUserId)->pluck('id')->all(),
                    ...PostPromotion::query()->where('school_id', $schoolId)->whereJsonContains('depicted_student_ids', $subjectUserId)->pluck('id')->all(),
                ])));
                $counts['host_rows_anonymized'] += PostPromotion::query()->where('school_id', $schoolId)
                    ->whereIn('id', $promotionIds)
                    ->update(['body' => null, 'about_student_id' => null, 'depicted_student_ids' => null, 'author_user_id' => null]);

                $postRefs = PostMeta::query()->where('school_id', $schoolId)
                    ->where('about_student_id', $subjectUserId)
                    ->pluck('sockit_post_ref');

                $counts['host_rows_anonymized'] += PostMeta::query()->where('school_id', $schoolId)
                    ->where('about_student_id', $subjectUserId)
                    ->update(['about_student_id' => null, 'depicted_student_ids' => null, 'ai_task_id' => null]);

                if ($postRefs->isNotEmpty()) {
                    $counts['host_rows_anonymized'] += Poll::query()
                        ->whereIn('sockit_post_ref', $postRefs)
                        ->update(['question' => '', 'options' => '[]']);
                }
            });
        }

        $portResult = \Social\Infrastructure\Composition\OwnerAdmission::resolve($this->port, \Social\Contracts\SocialPort::class)->erase(subjectUserId: $subjectUserId);
        if (! $portResult->implemented) {
            $counts['port_not_implemented'] = 1;
        } elseif (! $portResult->success) {
            $counts['port_failed'] = 1;
        } else {
            $counts['port_erased'] = array_sum($portResult->counts);
        }

        return new ErasureReport(
            action: $counts['port_not_implemented'] > 0 ? 'retain' : 'anonymize',
            counts: $counts,
            retentionBasis: $counts['port_not_implemented'] > 0
                ? 'DP-08 §4.11: контент SocKit обходится через SocialPort::erase; драйвер не реализован.'
                : null,
        );
    }
}
