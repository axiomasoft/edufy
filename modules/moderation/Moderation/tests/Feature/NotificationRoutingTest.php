<?php

declare(strict_types=1);

namespace Moderation\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Moderation\Application\Processes\AppealProcess;
use Moderation\Application\Processes\ComplaintProcess;
use Moderation\Domain\Enums\SanctionKind;
use Moderation\Domain\Models\Sanction;
use Moderation\Tests\Support\ModerationTestSupport;
use Tests\TestCase;

/**
 * C5.1 (B5 split): moderation is the producer. It publishes each complaint, sanction and appeal fact exactly once in
 * its owner-local outbox, scoped to the school of the case, with the payload Notifications routes on (the authorized
 * audience is resolved by Notifications from the owner payload: modules/notifications/.../Routing/EventRoutingRegistryTest
 * and B5.1 intent tests). Legacy assertions on Notification/DomainEventInbox rows of the monolith moved to that owner.
 */
final class NotificationRoutingTest extends TestCase
{
    use ModerationTestSupport, RefreshDatabase;

    public function test_complaint_sanction_and_appeal_route_once_to_their_authorized_audiences(): void
    {
        $this->installCanonicalReferenceStub();
        $this->scriptOwners();
        $schoolA = $this->uuid();
        $schoolB = $this->uuid();
        $teacher = $this->uuid();
        $adminA = $this->uuid();
        $adminB = $this->uuid();
        $reviewer = $this->uuid();
        $this->school->addStaff($schoolA, $teacher)->addReviewer($schoolA, $adminA)->addReviewer($schoolB, $adminB);
        $this->school->platformModerators[] = $reviewer;
        $this->policy('school', $schoolA);

        $this->inSchool($schoolA, function () use ($adminA, $reviewer, $schoolA, $teacher): void {
            $complaint = app(ComplaintProcess::class);
            $reportId = $complaint->report([
                'school_id' => $schoolA,
                'reportable_type' => 'users',
                'reportable_id' => $teacher,
                'reason' => 'other',
            ], $adminA);
            self::assertSame([['report_id' => $reportId, 'school_id' => $schoolA, 'reportable_id' => $teacher]], $this->outbox('moderation.complaint.reported'));

            $complaint->fire('sanctions.take_in_review', $reportId, [], $adminA);
            $complaint->fire('sanctions.resolve_with_sanction', $reportId, [
                'user_id' => $teacher,
                'kind' => SanctionKind::TeachingSuspension->value,
            ], $adminA);
            $sanctionId = (string) Sanction::query()->where('report_id', $reportId)->value('id');
            self::assertEquals([['sanction_id' => $sanctionId, 'user_id' => $teacher, 'school_id' => $schoolA, 'kind' => 'teaching_suspension']], $this->outbox('moderation.sanction.issued'));

            $appeal = app(AppealProcess::class);
            $appealId = $appeal->submit(['sanction_id' => $sanctionId], $teacher);
            $appeal->fire('sanctions.appeal_take_in_review', $appealId, [], $reviewer);
            $appeal->fire('sanctions.appeal_uphold', $appealId, [], $reviewer);
            $resolved = $this->outbox('moderation.appeal.resolved');
            self::assertCount(1, $resolved);
            self::assertEquals(['user_id' => $teacher, 'status' => 'upheld'], array_intersect_key($resolved[0], ['user_id' => true, 'status' => true]));
        });

        foreach (['moderation.complaint.reported', 'moderation.sanction.issued'] as $event) {
            self::assertSame([], array_values(array_filter($this->outbox($event), static fn (array $p): bool => ($p['school_id'] ?? null) === $schoolB)));
        }
    }
}
