<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Edufy\Wire\Server\CredentialStore;
use Edufy\Wire\Server\WireKernel;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Journal\Domain\Models\Assignment;
use Journal\Domain\Models\Submission;
use Journal\Tests\Feature\Marks\JournalFixture;
use SchoolOrg\Tests\Support\CanonicalAccount as User;

/** C1.2 producer boundary: school.visibility.check for submission attachments (consumer: files). */
const VISIBILITY_BEARER = 'school-visibility-check-bearer-0001';

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-09-14 10:00:00 UTC'));
    config()->set('school.wire.credentials', [['caller' => 'files', 'sha256' => hash('sha256', VISIBILITY_BEARER), 'testing' => true,
        'operations' => ['school.visibility.check']]]);
    app()->forgetInstance(WireKernel::class);
    app()->forgetInstance(CredentialStore::class);
});

function visibilityCheck(string $type, string $id, string $account, string $school): TestResponse
{
    return test()->withToken(VISIBILITY_BEARER)->postJson('/internal/v1/visibility/check', [
        'operation_id' => (string) Str::uuid7(), 'correlation_id' => (string) Str::uuid7(), 'causation_id' => null, 'actor_credential' => null,
        'scope' => ['type' => 'school', 'owner' => 'school', 'id' => $school, 'purpose' => 'downloads.authorize'],
        'reason' => null, 'payload' => ['object_type' => $type, 'object_id' => $id, 'account_id' => $account], 'expected_revision' => null,
    ]);
}

it('shows a submission to its student, linked parent and subject teacher only', function (): void {
    $f = JournalFixture::make();
    JournalFixture::run(fixture: $f, operation: function () use ($f): void {
        $assignment = Assignment::factory()->create(['school_id' => $f['school']->id, 'class_subject_id' => $f['subject']->id, 'class_session_id' => $f['session']->id,
            'student_id' => $f['student']->id, 'created_by' => $f['teacher']->id]);
        $submission = Submission::factory()->create(['school_id' => $f['school']->id, 'assignment_id' => $assignment->id, 'student_id' => $f['student']->id, 'status' => 'submitted', 'submitted_at' => now()]);
        $school = $f['school']->id;
        foreach (['student' => true, 'parent' => true, 'teacher' => true] as $who => $visible) {
            $r = visibilityCheck('submission', $submission->id, $f[$who]->id, $school);
            expect($r->status())->toBe(200, (string) $r->getContent())->and($r->json('data.result.visible'))->toBe($visible, $who);
        }
        expect(visibilityCheck('submission', $submission->id, User::factory()->create()->id, $school)->json('data.result.visible'))->toBeFalse()
            ->and(visibilityCheck('submission', (string) Str::uuid7(), $f['student']->id, $school)->json('data.result'))->toBe(['visible' => false, 'revision' => 0])
            ->and(visibilityCheck('club', $submission->id, $f['student']->id, $school)->json('data.result.visible'))->toBeFalse();
    });
});
