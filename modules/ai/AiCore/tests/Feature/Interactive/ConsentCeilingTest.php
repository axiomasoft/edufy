<?php

declare(strict_types=1);

use AiCore\Application\Interactive\Consent\ApplyBiometricConsentRevocations;
use AiCore\Application\Interactive\Consent\InteractiveConsentGate;
use AiCore\Application\Interactive\Consent\ResolveConsentCeiling;
use AiCore\Application\Interactive\StartSession;
use AiCore\Application\Maintenance\EnsureTaskPartitions;
use AiCore\Application\Ports\Platform\SettingsPort;
use AiCore\Contracts\AvatarAdapterCatalog;
use AiCore\Contracts\LibrarySegment;
use AiCore\Contracts\TopicRef;
use AiCore\Database\Seeders\AiAgentsSeeder;
use AiCore\Domain\Sessions\Enums\RealtimeMediaMode;
use AiCore\Domain\Sessions\Models\AiSession;
use AiCore\Tests\Support\AiPolicy;
use AiCore\Tests\Support\CommittedRunDatabase;
use AiCore\Tests\Support\InteractiveWorld;
use AiCore\Tests\Support\SchoolRef;
use AiCore\Tests\Support\UserRef;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

require_once __DIR__.'/../../Support/biometric-fixtures.php';

uses(ServiceTestCase::class, CommittedRunDatabase::class);

beforeEach(function (): void {
    AiPolicy::forPlatform();
    $this->seed(AiAgentsSeeder::class);
    app(EnsureTaskPartitions::class)->execute();
    config(['aicore.llm.driver' => 'fake']);
});

afterEach(fn () => app(TenantContext::class)->clear());

it('refuses to start an interactive session without base consent', function (): void {
    $fixture = consentCeilingFixture();

    app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), function () use ($fixture): void {
        expect(fn () => app(StartSession::class)->execute(
            studentId: $fixture['student']->id,
            schoolId: $fixture['school']->id,
            topicKey: $fixture['topic']->topicKey,
            actorId: $fixture['actor']->id,
        ))->toThrow(ValidationException::class, 'базовое согласие');
        expect(AiSession::query()->count())->toBe(0);
    });
});

it('starts at library_assist when biometric consent is absent for any requested variant', function (): void {
    consentCeilingAllowAvatar();
    $fixture = consentCeilingFixture(withBaseConsent: true);
    consentCeilingPublishClip($fixture['topic']);
    app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), function () use ($fixture): void {
        app(SettingsPort::class)->put(
            key: 'realtime_tutor.default_variant',
            level: 'school',
            scopeId: $fixture['school']->id,
            value: RealtimeMediaMode::Hybrid->value,
        );
    });

    $sessionId = consentCeilingStart($fixture);
    $mode = app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), fn (): ?RealtimeMediaMode => AiSession::query()->findOrFail($sessionId)->realtime_media_mode);

    expect($mode)->toBe(RealtimeMediaMode::LibraryAssist);
});

it('drops the active session after a committed revocation event and current owner recheck', function (): void {
    consentCeilingAllowAvatar();
    $fixture = consentCeilingFixture(withBaseConsent: true);
    consentCeilingPublishClip($fixture['topic']);
    InteractiveWorld::world()->consent($fixture['actor']->id, $fixture['student']->id, null, ResolveConsentCeiling::BIOMETRIC_TYPE, true);
    app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), function () use ($fixture): void {
        app(SettingsPort::class)->put(
            key: 'realtime_tutor.default_variant',
            level: 'school',
            scopeId: $fixture['school']->id,
            value: RealtimeMediaMode::Hybrid->value,
        );
    });

    $sessionId = consentCeilingStart($fixture);

    $before = app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), fn () => AiSession::query()->findOrFail($sessionId)->realtime_media_mode);
    expect($before)->toBe(RealtimeMediaMode::Hybrid);
    InteractiveWorld::world()->consent($fixture['actor']->id, $fixture['student']->id, null, ResolveConsentCeiling::BIOMETRIC_TYPE, false);
    biometricIntent(biometricEvent($fixture['student']->id));
    expect(app(ApplyBiometricConsentRevocations::class)->execute())->toBe(['applied' => 1, 'unresolved' => 0]);

    $mode = app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), fn (): ?RealtimeMediaMode => AiSession::query()->findOrFail($sessionId)->realtime_media_mode);

    expect($mode)->toBe(RealtimeMediaMode::LibraryAssist);
});

it('does not raise the ceiling for a self-written biometric consent while the age threshold is unset', function (): void {
    $fixture = consentCeilingFixture(withBaseConsent: true);
    app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($fixture): void {
        InteractiveWorld::world()->consent(actorId: $fixture['student']->id, studentId: $fixture['student']->id, schoolId: null, type: ResolveConsentCeiling::BIOMETRIC_TYPE, granted: true);
    });

    $ceiling = app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), fn (): RealtimeMediaMode => app(InteractiveConsentGate::class)->maximumMode(
        studentId: $fixture['student']->id,
        schoolId: $fixture['school']->id,
    ));
    $resolver = app(ResolveConsentCeiling::class);

    expect($ceiling)->toBe(RealtimeMediaMode::LibraryAssist)
        ->and($resolver->writerIsAuthorized(
            actorId: $fixture['student']->id,
            studentId: $fixture['student']->id,
            selfConsentAgeThreshold: null,
            studentAgeYears: 16,
        ))->toBeFalse()
        ->and($resolver->writerIsAuthorized(
            actorId: $fixture['actor']->id,
            studentId: $fixture['student']->id,
            selfConsentAgeThreshold: null,
            studentAgeYears: null,
        ))->toBeTrue();
});

it('requires voice_processing before a voice session and keeps the interactive contour open', function (): void {
    config(['aicore.voice.driver' => 'fake']);
    $fixture = consentCeilingFixture(withBaseConsent: true);
    $sessionId = consentCeilingStart($fixture);

    app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), function () use ($fixture): void {
        expect(fn () => app(InteractiveConsentGate::class)->assertVoiceProcessing(studentId: $fixture['student']->id))
            ->toThrow(ValidationException::class, 'voice_processing');
    });

    app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($fixture): void {
        InteractiveWorld::world()->consent(actorId: $fixture['actor']->id, studentId: $fixture['student']->id, schoolId: null, type: ResolveConsentCeiling::VOICE_TYPE, granted: true);
    });

    app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), function () use ($fixture, $sessionId): void {
        app(InteractiveConsentGate::class)->assertVoiceProcessing(studentId: $fixture['student']->id);
        expect(AiSession::query()->findOrFail($sessionId)->status->value)->toBe('active');
    });
});

it('stores no voice or face embedding columns', function (): void {
    $schema = DB::selectOne('SELECT current_schema() AS name')->name;
    $columns = DB::table('information_schema.columns')->where('table_schema', $schema)->pluck('column_name');
    expect($columns)->not->toBeEmpty();
    $forbidden = $columns->filter(fn (string $column): bool => preg_match('/embedding|voice_template|face_template|voice_vector|face_vector|biometric_template/i', $column) === 1)->values()->all();
    expect($forbidden)->toBe([]);
});

/** @return array{school: SchoolRef, student: UserRef, actor: UserRef, topic: TopicRef} */
function consentCeilingFixture(bool $withBaseConsent = false): array
{
    $school = SchoolRef::create();
    $student = UserRef::create();
    $actor = UserRef::create();
    $topic = InteractiveWorld::world()->topic();

    app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($school, $student, $actor, $withBaseConsent): void {
        InteractiveWorld::world()->enroll($school->id, $student->id);
        if ($withBaseConsent) {
            InteractiveWorld::world()->consent(actorId: $actor->id, studentId: $student->id, schoolId: $school->id, type: InteractiveConsentGate::BASE_TYPE, granted: true);
        }
    });

    return compact('school', 'student', 'actor', 'topic');
}

/** @param array{school: SchoolRef, student: UserRef, actor: UserRef, topic: TopicRef} $fixture */
function consentCeilingStart(array $fixture): string
{
    return app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), fn (): string => app(StartSession::class)->execute(
        studentId: $fixture['student']->id,
        schoolId: $fixture['school']->id,
        topicKey: $fixture['topic']->topicKey,
        actorId: $fixture['actor']->id,
    ));
}

function consentCeilingAllowAvatar(): void
{
    app()->instance(AvatarAdapterCatalog::class, new class implements AvatarAdapterCatalog
    {
        public function available(): bool
        {
            return true;
        }
    });
}

function consentCeilingPublishClip(TopicRef $topic): void
{
    $segment = new LibrarySegment(assetId: (string) Str::uuid7(), moduleId: (string) Str::uuid7(), topicId: $topic->id, storageRef: 'owner-test/approved-clip', durationSeconds: 60);
    InteractiveWorld::world()->segment($segment);
}
