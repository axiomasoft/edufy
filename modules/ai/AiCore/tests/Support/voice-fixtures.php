<?php

declare(strict_types=1);

use AiCore\Application\Interactive\StartSession;
use AiCore\Contracts\TopicRef;
use AiCore\Tests\Support\InteractiveWorld;
use AiCore\Tests\Support\SchoolRef;
use AiCore\Tests\Support\UserRef;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;

/** Owner facts for isolated AI tests; no foreign records or live service-delivery claim.
 * @return array{school: SchoolRef, student: UserRef, actor: UserRef, topic: TopicRef}
 */
function voiceInteractiveFixture(): array
{
    $world = InteractiveWorld::world();
    $school = SchoolRef::create();
    $student = UserRef::create();
    $actor = UserRef::create();
    $topic = $world->topic();
    $world->enroll($school->id, $student->id);
    $world->consent(actorId: $actor->id, studentId: $student->id, schoolId: $school->id, type: 'personal_data');
    $world->consent(actorId: $actor->id, studentId: $student->id, schoolId: null, type: 'voice_processing');

    return compact('school', 'student', 'actor', 'topic');
}

/** @param array{school: SchoolRef, student: UserRef, actor: UserRef, topic: TopicRef} $fixture */
function startVoiceInteractiveSession(array $fixture): string
{
    return app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), fn (): string => app(StartSession::class)->execute(
        studentId: $fixture['student']->id,
        schoolId: $fixture['school']->id,
        topicKey: $fixture['topic']->topicKey,
        actorId: $fixture['actor']->id,
    ));
}
