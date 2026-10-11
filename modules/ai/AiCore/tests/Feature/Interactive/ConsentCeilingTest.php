<?php

declare(strict_types=1);

use AiCore\Application\Interactive\Consent\InteractiveConsentGate;
use AiCore\Application\Interactive\Consent\ResolveConsentCeiling;
use AiCore\Application\Interactive\StartSession;
use AiCore\Application\Maintenance\EnsureTaskPartitions;
use AiCore\Application\Ports\Identity\ConsentRequest;
use AiCore\Application\Ports\Identity\ConsentScope;
use AiCore\Application\Ports\Identity\ConsentService;
use AiCore\Application\Ports\Platform\SettingsPort;
use AiCore\Contracts\AvatarAdapterCatalog;
use AiCore\Database\Seeders\AiAgentsSeeder;
use AiCore\Domain\Enums\AgentCode;
use AiCore\Domain\Models\AiAgent;
use AiCore\Domain\Models\AiTask;
use AiCore\Domain\Sessions\Enums\RealtimeMediaMode;
use AiCore\Domain\Sessions\Models\AiSession;
use ContentStudio\Domain\Content\Enums\AgeRating;
use ContentStudio\Domain\Content\Enums\ContentModuleStatus;
use ContentStudio\Domain\Content\Enums\VidAssetType;
use ContentStudio\Domain\Content\Models\CntCourse;
use ContentStudio\Domain\Content\Models\CntModule;
use ContentStudio\Domain\Content\Models\VidAsset;
use ContentStudio\Domain\Content\Models\VidGenerationJob;
use ContentStudio\Domain\Knowledge\Models\KbEntry;
use ContentStudio\Domain\Knowledge\Models\KbTopic;
use Contingent\Domain\Models\SchoolEnrollment;
use Database\Seeders\SetDefinitionsSeeder;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Domain\Models\Consent;
use Identity\Domain\Models\ParentLink;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Platform\Database\Seeders\SetScopeLevelsSeeder;
use SchoolOrg\Domain\Models\School;
use Tests\System\Fixtures\SchoolOrgScopeLevelsSeeder;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(SetScopeLevelsSeeder::class);
    $this->seed(SetDefinitionsSeeder::class);
    $this->seed(SchoolOrgScopeLevelsSeeder::class);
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
            topicKey: $fixture['topic']->topic_key,
            actorId: $fixture['actor']->id,
        ))->toThrow(ValidationException::class, 'базовое согласие');
        expect(AiSession::query()->count())->toBe(0);
    });
});

it('starts at library_assist when biometric consent is absent for any requested variant', function (): void {
    consentCeilingAllowAvatar();
    $fixture = consentCeilingFixture(withBaseConsent: true);
    consentCeilingPublishClip($fixture['topic'], $fixture['actor']);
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

it('drops the active session to library_assist as soon as biometric consent is revoked', function (): void {
    consentCeilingAllowAvatar();
    $fixture = consentCeilingFixture(withBaseConsent: true);
    consentCeilingPublishClip($fixture['topic'], $fixture['actor']);
    ParentLink::factory()->create([
        'parent_id' => $fixture['actor']->id,
        'student_id' => $fixture['student']->id,
    ]);
    app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($fixture): void {
        app(ConsentService::class)->grant(new ConsentRequest(
            actorId: $fixture['actor']->id,
            studentId: $fixture['student']->id,
            type: ResolveConsentCeiling::BIOMETRIC_TYPE,
            scope: ConsentScope::Platform,
            schoolId: null,
            policyVersion: '1.0',
        ));
    });
    app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), function () use ($fixture): void {
        app(SettingsPort::class)->put(
            key: 'realtime_tutor.default_variant',
            level: 'school',
            scopeId: $fixture['school']->id,
            value: RealtimeMediaMode::Hybrid->value,
        );
    });

    $sessionId = consentCeilingStart($fixture);

    app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($fixture): void {
        app(ConsentService::class)->revoke(new ConsentRequest(
            actorId: $fixture['actor']->id,
            studentId: $fixture['student']->id,
            type: ResolveConsentCeiling::BIOMETRIC_TYPE,
            scope: ConsentScope::Platform,
            schoolId: null,
            policyVersion: '1.0',
        ));
    });

    $mode = app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), fn (): ?RealtimeMediaMode => AiSession::query()->findOrFail($sessionId)->realtime_media_mode);

    expect($mode)->toBe(RealtimeMediaMode::LibraryAssist);
});

it('does not raise the ceiling for a self-written biometric consent while the age threshold is unset', function (): void {
    $fixture = consentCeilingFixture(withBaseConsent: true);
    app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($fixture): void {
        Consent::factory()->create([
            'parent_id' => $fixture['student']->id,
            'student_id' => $fixture['student']->id,
            'school_id' => null,
            'type' => ResolveConsentCeiling::BIOMETRIC_TYPE,
            'granted' => true,
        ]);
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
        Consent::factory()->create([
            'parent_id' => $fixture['actor']->id,
            'student_id' => $fixture['student']->id,
            'school_id' => null,
            'type' => ResolveConsentCeiling::VOICE_TYPE,
            'granted' => true,
        ]);
    });

    app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), function () use ($fixture, $sessionId): void {
        app(InteractiveConsentGate::class)->assertVoiceProcessing(studentId: $fixture['student']->id);
        expect(AiSession::query()->findOrFail($sessionId)->status->value)->toBe('active');
    });
});

it('stores no voice or face embedding columns', function (): void {
    $columns = DB::table('information_schema.columns')
        ->where('table_schema', 'public')
        ->whereRaw("column_name ~* '(embedding|voice_template|face_template|voice_vector|face_vector|biometric_template)'")
        ->pluck('column_name');

    expect($columns)->toBeEmpty();
});

/** @return array{school: School, student: User, actor: User, topic: KbTopic} */
function consentCeilingFixture(bool $withBaseConsent = false): array
{
    $school = School::factory()->create();
    $student = User::factory()->create();
    $actor = User::factory()->create();
    $topic = KbTopic::factory()->create();

    app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($school, $student, $actor, $withBaseConsent): void {
        SchoolEnrollment::factory()->create(['school_id' => $school->id, 'student_id' => $student->id]);
        if ($withBaseConsent) {
            Consent::factory()->create([
                'parent_id' => $actor->id,
                'student_id' => $student->id,
                'school_id' => $school->id,
                'type' => InteractiveConsentGate::BASE_TYPE,
                'granted' => true,
            ]);
        }
    });

    return compact('school', 'student', 'actor', 'topic');
}

/** @param array{school: School, student: User, actor: User, topic: KbTopic} $fixture */
function consentCeilingStart(array $fixture): string
{
    return app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), fn (): string => app(StartSession::class)->execute(
        studentId: $fixture['student']->id,
        schoolId: $fixture['school']->id,
        topicKey: $fixture['topic']->topic_key,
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

function consentCeilingPublishClip(KbTopic $topic, User $author): void
{
    app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($topic, $author): void {
        $entry = KbEntry::factory()->create(['topic_id' => $topic->id, 'created_by' => $author->id]);
        $course = CntCourse::factory()->create(['kb_entry_id' => $entry->id]);
        CntModule::factory()->create([
            'course_id' => $course->id,
            'sequence' => 1,
            'status' => ContentModuleStatus::Published->value,
            'age_rating' => AgeRating::cases()[0]->value,
            'age_rating_basis' => 'consent ceiling fixture',
            'production_manifest' => ['schema_version' => 1],
        ]);
        $agent = AiAgent::query()->where('code', AgentCode::Tutor->value)->firstOrFail();
        $task = AiTask::factory()->create([
            'agent_id' => $agent->id,
            'agent_code' => $agent->code,
        ]);
        $moduleId = CntModule::query()->where('course_id', $course->id)->value('id');
        $job = VidGenerationJob::factory()->create([
            'module_id' => $moduleId,
            'ai_task_id' => $task->id,
        ]);
        VidAsset::factory()->create([
            'module_id' => $moduleId,
            'generation_job_id' => $job->id,
            'asset_type' => VidAssetType::VideoClip->value,
        ]);
    });
}
