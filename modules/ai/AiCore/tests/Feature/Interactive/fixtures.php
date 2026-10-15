<?php

declare(strict_types=1);

use AiCore\Application\Interactive\StartSession;
use AiCore\Contracts\TopicRef;
use AiCore\Tests\Support\InteractiveWorld;
use AiCore\Tests\Support\SchoolRef;
use AiCore\Tests\Support\UserRef;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;

/** @return array{school: SchoolRef, student: UserRef, actor: UserRef, topic: TopicRef} */
function interactiveFixture(bool $withConsent = true): array
{
    $school = SchoolRef::create();
    $student = UserRef::create();
    $actor = UserRef::create();
    $topic = InteractiveWorld::world()->topic();

    app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($school, $student, $actor, $withConsent): void {
        InteractiveWorld::world()->enroll($school->id, $student->id);
        if ($withConsent) {
            InteractiveWorld::world()->consent(actorId: $actor->id, studentId: $student->id, schoolId: $school->id, type: 'personal_data', granted: true);
        }
    });

    return compact('school', 'student', 'actor', 'topic');
}

/** @param array{school: SchoolRef, student: UserRef, actor: UserRef, topic: TopicRef} $fixture */
function startInteractiveSession(array $fixture): string
{
    return app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), fn (): string => app(StartSession::class)->execute(
        studentId: $fixture['student']->id,
        schoolId: $fixture['school']->id,
        topicKey: $fixture['topic']->topicKey,
        actorId: $fixture['actor']->id,
    ));
}
