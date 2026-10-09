<?php

declare(strict_types=1);

use AiCore\Application\Interactive\StartSession;
use ContentStudio\Domain\Knowledge\Models\KbTopic;
use Contingent\Domain\Models\SchoolEnrollment;
use Edufy\Kernel\Tenancy\TenantContext;
use Identity\Domain\Models\Consent;
use Identity\Domain\Models\User;
use SchoolOrg\Domain\Models\School;

/** @return array{school: School, student: User, actor: User, topic: KbTopic} */
function voiceInteractiveFixture(): array
{
    $school = School::factory()->create();
    $student = User::factory()->create();
    $actor = User::factory()->create();
    $topic = KbTopic::factory()->create();

    app(TenantContext::class)->runForSchool($school->id, function () use ($school, $student, $actor): void {
        SchoolEnrollment::factory()->create(['school_id' => $school->id, 'student_id' => $student->id]);
        Consent::factory()->create([
            'parent_id' => $actor->id,
            'student_id' => $student->id,
            'school_id' => $school->id,
            'type' => 'personal_data',
            'granted' => true,
        ]);
    });
    app(TenantContext::class)->runPlatform(function () use ($actor, $student): void {
        Consent::factory()->create([
            'parent_id' => $actor->id,
            'student_id' => $student->id,
            'school_id' => null,
            'type' => 'voice_processing',
            'granted' => true,
        ]);
    });

    return compact('school', 'student', 'actor', 'topic');
}

/** @param array{school: School, student: User, actor: User, topic: KbTopic} $fixture */
function startVoiceInteractiveSession(array $fixture): string
{
    return app(TenantContext::class)->runForSchool(
        $fixture['school']->id,
        fn (): string => app(StartSession::class)->execute(
            studentId: $fixture['student']->id,
            schoolId: $fixture['school']->id,
            topicKey: $fixture['topic']->topic_key,
            actorId: $fixture['actor']->id,
        ),
    );
}
