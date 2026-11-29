<?php

declare(strict_types=1);

use AiCore\AiCoreServiceProvider;
use AiCore\Application\Interactive\Consent\ApplyBiometricConsentRevocations;
use AiCore\Application\Interactive\Consent\RecordBiometricConsentRevocation;
use AiCore\Application\Ports\Identity\ConsentService;
use AiCore\Application\Ports\School\SchoolMembershipReader;
use AiCore\Domain\Sessions\Models\AiSession;
use AiCore\Infrastructure\Clients\Identity\HttpConsentService;
use AiCore\Infrastructure\Clients\School\HttpSchoolMembershipReader;
use AiCore\Infrastructure\Unavailable\IdentityConsentService;
use AiCore\Tests\Support\InteractiveWorld;
use AiCore\Tests\Support\LocalAuditRow;
use Composer\Autoload\ClassLoader;
use Edufy\Kernel\Audit\AuditKey;
use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;
use Edufy\Kernel\Events\EventEnvelopeData;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Outbox\LocalAuditWriter;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Testing\DoubleServer;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

// Real commits are required; each case gets a clean run-owned schema rather than leaking committed rows to the next.
uses(ServiceTestCase::class, CommittedDatabase::class);

require_once __DIR__.'/../../Support/biometric-fixtures.php';

beforeEach(function (): void {
    $this->world = InteractiveWorld::bind();
    $this->student = (string) Str::uuid7();
    $this->parent = (string) Str::uuid7();
    $this->school = (string) Str::uuid7();
    $this->world->enroll($this->school, $this->student);
    $this->world->consent($this->parent, $this->student, null, 'ai_video_biometric', false);
});

afterEach(fn () => app(TenantContext::class)->clear());

it('degrades the existing session after receipt commit even when the avatar adapter is down', function (): void {
    $session = app(TenantContext::class)->runFor(new TenantKey('school', $this->school), fn () => AiSession::query()->create([
        'student_id' => $this->student, 'school_id' => $this->school, 'status' => 'active', 'realtime_media_mode' => 'hybrid',
    ]));
    $id = biometricIntent(biometricEvent($this->student));
    expect(app(ApplyBiometricConsentRevocations::class)->execute())->toBe(['applied' => 1, 'unresolved' => 0]);
    expect(DB::table('carrier_intents')->where('id', $id)->value('state'))->toBe('confirmed');
    $mode = app(TenantContext::class)->runFor(new TenantKey('school', $this->school), fn () => AiSession::query()->findOrFail($session->id)->realtime_media_mode->value);
    expect($mode)->toBe('library_assist');
    expect(app(ApplyBiometricConsentRevocations::class)->execute())->toBe(['applied' => 0, 'unresolved' => 0]);
});

it('rechecks the current owner decision when an old revocation arrives after a new grant', function (): void {
    $event = biometricEvent($this->student);
    $this->world->consent($this->parent, $this->student, null, 'ai_video_biometric', true);
    $session = app(TenantContext::class)->runFor(new TenantKey('school', $this->school), fn () => AiSession::query()->create([
        'student_id' => $this->student, 'school_id' => $this->school, 'status' => 'active', 'realtime_media_mode' => 'hybrid',
    ]));
    biometricIntent($event);
    expect(app(ApplyBiometricConsentRevocations::class)->execute()['applied'])->toBe(1);
    $mode = app(TenantContext::class)->runFor(new TenantKey('school', $this->school), fn () => AiSession::query()->findOrFail($session->id)->realtime_media_mode->value);
    expect($mode)->toBe('hybrid');
});

it('retains owner failure and interrupted claims as visible operator work without automatic replay', function (string $state): void {
    $id = biometricIntent(biometricEvent($this->student), $state);
    app()->instance(ConsentService::class, new IdentityConsentService);
    $result = app(ApplyBiometricConsentRevocations::class)->execute();
    expect($result)->toBe(['applied' => 0, 'unresolved' => 1]);
    expect(DB::table('carrier_intents')->where('id', $id)->value('state'))->toBe($state === 'pending' ? 'uncertain' : 'submitting');
    expect(app(ApplyBiometricConsentRevocations::class)->execute())->toBe($result);
    $this->artisan('ai:consents:apply')->expectsOutput('Applied 0; unresolved 1.')->assertFailed();
})->with(['pending', 'submitting']);

it('rejects malformed or wrong-scope events before creating local effects', function (): void {
    $event = biometricEvent($this->student);
    $wrong = new EventEnvelopeData($event->eventId, $event->name, 1, $event->occurredAt, $this->school, $event->actor, $event->payload);
    expect(fn () => app(RecordBiometricConsentRevocation::class)->intent($wrong))->toThrow(LogicException::class);
    expect(DB::table('carrier_intents')->count())->toBe(0);
});

it('refuses to perform owner IO inside the receipt transaction', function (): void {
    DB::transaction(function (): void {
        expect(fn () => app(ApplyBiometricConsentRevocations::class)->execute())->toThrow(LogicException::class);
    });
});

it('excludes ai:ensure-partitions from the runtime schedule while keeping the four runtime jobs and maintenance command', function (): void {
    $commands = array_map(static fn ($event): ?string => $event->command, app(Schedule::class)->events());
    $joined = implode("\n", array_filter($commands));

    expect($joined)->not->toContain('ai:ensure-partitions')
        ->and($joined)->toContain('ai:tasks:sweep')
        ->and($joined)->toContain('ai:runs:leases')
        ->and($joined)->toContain('ai:sessions:sweep')
        ->and($joined)->toContain('ai:consents:apply')
        ->and(Artisan::all())->toHaveKey('ai:ensure-partitions')
        ->and(Artisan::all())->toHaveKey('ai:consents:reconcile');
});

it('reconciles interrupted submitting and uncertain intents with durable audit', function (string $state): void {
    $session = app(TenantContext::class)->runFor(new TenantKey('school', $this->school), fn () => AiSession::query()->create([
        'student_id' => $this->student, 'school_id' => $this->school, 'status' => 'active', 'realtime_media_mode' => 'hybrid',
    ]));
    $event = biometricEvent($this->student);
    $id = biometricIntent($event, $state);
    $operatorId = (string) Str::uuid7();

    $this->artisan('ai:consents:reconcile', [
        '--id' => [$id],
        '--reason' => 'Identity recovered after transient outage',
        '--operator' => $operatorId,
    ])->expectsOutput('Reconciled 1; failed 0; unresolved 0; failed_rows 0.')->assertSuccessful();

    expect(DB::table('carrier_intents')->where('id', $id)->value('state'))->toBe('confirmed');
    $mode = app(TenantContext::class)->runFor(new TenantKey('school', $this->school), fn () => AiSession::query()->findOrFail($session->id)->realtime_media_mode->value);
    expect($mode)->toBe('library_assist');

    $audit = app(TenantContext::class)->runFor(TenantKey::platform(), fn () => LocalAuditRow::query()
        ->where('action', 'ai.biometric_consent.reconciled')
        ->where('object_id', $id)
        ->sole());
    $payload = is_string($audit->payload) ? json_decode($audit->payload, true, flags: JSON_THROW_ON_ERROR) : $audit->payload;

    expect($audit->actor_id)->toBe($operatorId)
        ->and($audit->object_type)->toBe('carrier_intent')
        ->and($payload)->toEqual([
            'intent_id' => $id,
            'event_id' => $event->eventId,
            'student_id' => $this->student,
            'previous_state' => $state,
            'reason' => 'Identity recovered after transient outage',
            'operator_id' => $operatorId,
        ]);
})->with(['submitting', 'uncertain']);

it('preserves hybrid mode when consent was regranted before reconciliation and confirms with audit', function (): void {
    $this->world->consent($this->parent, $this->student, null, 'ai_video_biometric', true);
    $session = app(TenantContext::class)->runFor(new TenantKey('school', $this->school), fn () => AiSession::query()->create([
        'student_id' => $this->student, 'school_id' => $this->school, 'status' => 'active', 'realtime_media_mode' => 'hybrid',
    ]));
    $id = biometricIntent(biometricEvent($this->student), 'uncertain');

    $this->artisan('ai:consents:reconcile', [
        '--id' => [$id],
        '--reason' => 'Guardian regranted biometric consent before reconciliation',
        '--operator' => 'oncall-ops',
    ])->expectsOutput('Reconciled 1; failed 0; unresolved 0; failed_rows 0.')->assertSuccessful();

    expect(DB::table('carrier_intents')->where('id', $id)->value('state'))->toBe('confirmed');
    $mode = app(TenantContext::class)->runFor(new TenantKey('school', $this->school), fn () => AiSession::query()->findOrFail($session->id)->realtime_media_mode->value);
    expect($mode)->toBe('hybrid');

    $audit = app(TenantContext::class)->runFor(TenantKey::platform(), fn () => LocalAuditRow::query()
        ->where('action', 'ai.biometric_consent.reconciled')
        ->where('object_id', $id)
        ->sole());
    $payload = is_string($audit->payload) ? json_decode($audit->payload, true, flags: JSON_THROW_ON_ERROR) : $audit->payload;

    expect($audit->actor_id)->toBeNull()
        ->and($payload['operator_id'] ?? null)->toBe('oncall-ops');
});

it('rejects the entire batch before any side effect when any requested id is invalid or non-reconcilable', function (string $badState): void {
    $session = app(TenantContext::class)->runFor(new TenantKey('school', $this->school), fn () => AiSession::query()->create([
        'student_id' => $this->student, 'school_id' => $this->school, 'status' => 'active', 'realtime_media_mode' => 'hybrid',
    ]));
    $validId = biometricIntent(biometricEvent($this->student), 'uncertain');
    $otherStudent = (string) Str::uuid7();
    $this->world->enroll($this->school, $otherStudent);
    $this->world->consent($this->parent, $otherStudent, null, 'ai_video_biometric', false);
    $badId = $badState === 'missing' ? (string) Str::uuid7() : biometricIntent(biometricEvent($otherStudent), $badState);

    expect(fn () => app(ApplyBiometricConsentRevocations::class)->reconcile([$validId, $badId], 'Mixed batch validation'))
        ->toThrow(InvalidArgumentException::class);
    $this->artisan('ai:consents:reconcile', [
        '--id' => [$validId, $badId],
        '--reason' => 'Mixed batch validation',
    ])->assertFailed();

    expect(DB::table('carrier_intents')->where('id', $validId)->value('state'))->toBe('uncertain');
    $mode = app(TenantContext::class)->runFor(new TenantKey('school', $this->school), fn () => AiSession::query()->findOrFail($session->id)->realtime_media_mode->value);
    expect($mode)->toBe('hybrid');
    $auditCount = app(TenantContext::class)->runFor(TenantKey::platform(), fn () => LocalAuditRow::query()->where('action', 'ai.biometric_consent.reconciled')->count());
    expect($auditCount)->toBe(0);
})->with(['confirmed', 'pending', 'failed', 'missing']);

it('rolls back carrier_intents confirmation atomically if audit write fails', function (): void {
    app(TenantContext::class)->runFor(new TenantKey('school', $this->school), fn () => AiSession::query()->create([
        'student_id' => $this->student, 'school_id' => $this->school, 'status' => 'active', 'realtime_media_mode' => 'hybrid',
    ]));
    $id = biometricIntent(biometricEvent($this->student), 'uncertain');
    $realAudit = new LocalAuditWriter(app(TenantContext::class));

    app()->instance(AuditPort::class, new class($realAudit) implements AuditPort
    {
        public function __construct(private readonly LocalAuditWriter $inner) {}

        public function write(AuditRecord $record): AuditKey
        {
            if ($record->action === 'ai.biometric_consent.reconciled') {
                throw new RuntimeException('Simulated carrier_audit failure.');
            }

            return $this->inner->write($record);
        }

        public function sensitiveRead(AuditRecord $record, callable $read): mixed
        {
            return $this->inner->sensitiveRead($record, $read);
        }

        public function find(AuditKey $key): ?AuditRecord
        {
            return $this->inner->find($key);
        }
    });

    $result = app(ApplyBiometricConsentRevocations::class)->reconcile([$id], 'Audit failure rollback check');
    expect($result)->toBe(['reconciled' => 0, 'failed' => 1, 'unresolved' => 1, 'failed_rows' => 0])
        ->and(DB::table('carrier_intents')->where('id', $id)->value('state'))->toBe('uncertain');

    $this->artisan('ai:consents:reconcile', [
        '--id' => [$id],
        '--reason' => 'Audit failure rollback check',
    ])->expectsOutput('Reconciled 0; failed 1; unresolved 1; failed_rows 0.')->assertFailed();

    expect(DB::table('carrier_intents')->where('id', $id)->value('state'))->toBe('uncertain');
    $auditCount = app(TenantContext::class)->runFor(TenantKey::platform(), fn () => LocalAuditRow::query()->where('action', 'ai.biometric_consent.reconciled')->count());
    expect($auditCount)->toBe(0);
});

it('fails closed on both execute and reconcile while a second PostgreSQL session holds the advisory lock', function (): void {
    $pendingStudent = (string) Str::uuid7();
    $this->world->enroll($this->school, $pendingStudent);
    $this->world->consent($this->parent, $pendingStudent, null, 'ai_video_biometric', false);

    $uncertainSession = app(TenantContext::class)->runFor(new TenantKey('school', $this->school), fn () => AiSession::query()->create([
        'student_id' => $this->student, 'school_id' => $this->school, 'status' => 'active', 'realtime_media_mode' => 'hybrid',
    ]));
    $pendingSession = app(TenantContext::class)->runFor(new TenantKey('school', $this->school), fn () => AiSession::query()->create([
        'student_id' => $pendingStudent, 'school_id' => $this->school, 'status' => 'active', 'realtime_media_mode' => 'hybrid',
    ]));

    $uncertainId = biometricIntent(biometricEvent($this->student), 'uncertain');
    $pendingId = biometricIntent(biometricEvent($pendingStudent), 'pending');

    config(['database.connections.biometric_lock_probe' => DB::connection()->getConfig()]);
    $probe = DB::connection('biometric_lock_probe');
    $acquired = $probe->selectOne(
        'SELECT pg_try_advisory_lock(?, ?) AS acquired',
        [ApplyBiometricConsentRevocations::LOCK_CLASS_ID, ApplyBiometricConsentRevocations::LOCK_OBJ_ID],
        false,
    );
    expect((bool) $acquired->acquired)->toBeTrue();

    try {
        expect(fn () => app(ApplyBiometricConsentRevocations::class)->execute())->toThrow(RuntimeException::class);
        expect(fn () => app(ApplyBiometricConsentRevocations::class)->reconcile([$uncertainId], 'Contended session test'))->toThrow(RuntimeException::class);
        $this->artisan('ai:consents:reconcile', [
            '--id' => [$uncertainId],
            '--reason' => 'Contended session test',
        ])->assertFailed();

        expect(DB::table('carrier_intents')->where('id', $uncertainId)->value('state'))->toBe('uncertain')
            ->and(DB::table('carrier_intents')->where('id', $pendingId)->value('state'))->toBe('pending');
        app(TenantContext::class)->runFor(new TenantKey('school', $this->school), function () use ($uncertainSession, $pendingSession): void {
            expect(AiSession::query()->findOrFail($uncertainSession->id)->realtime_media_mode->value)->toBe('hybrid')
                ->and(AiSession::query()->findOrFail($pendingSession->id)->realtime_media_mode->value)->toBe('hybrid');
        });
    } finally {
        $probe->selectOne(
            'SELECT pg_advisory_unlock(?, ?)',
            [ApplyBiometricConsentRevocations::LOCK_CLASS_ID, ApplyBiometricConsentRevocations::LOCK_OBJ_ID],
            false,
        );
        DB::purge('biometric_lock_probe');
    }

    expect(app(ApplyBiometricConsentRevocations::class)->execute())->toBe(['applied' => 1, 'unresolved' => 1]);
    expect(DB::table('carrier_intents')->where('id', $pendingId)->value('state'))->toBe('confirmed');

    $this->artisan('ai:consents:reconcile', [
        '--id' => [$uncertainId],
        '--reason' => 'Unlocked recovery succeeds',
    ])->expectsOutput('Reconciled 1; failed 0; unresolved 0; failed_rows 0.')->assertSuccessful();

    expect(DB::table('carrier_intents')->where('id', $uncertainId)->value('state'))->toBe('confirmed');
    app(TenantContext::class)->runFor(new TenantKey('school', $this->school), function () use ($uncertainSession, $pendingSession): void {
        expect(AiSession::query()->findOrFail($uncertainSession->id)->realtime_media_mode->value)->toBe('library_assist')
            ->and(AiSession::query()->findOrFail($pendingSession->id)->realtime_media_mode->value)->toBe('library_assist');
    });
});

it('fails closed on both execute and reconcile when the pinned session disconnects and reconnects before mutating carrier_intents', function (): void {
    $pendingStudent = (string) Str::uuid7();
    $this->world->enroll($this->school, $pendingStudent);
    $this->world->consent($this->parent, $pendingStudent, null, 'ai_video_biometric', false);

    $pendingSession = app(TenantContext::class)->runFor(new TenantKey('school', $this->school), fn () => AiSession::query()->create([
        'student_id' => $pendingStudent, 'school_id' => $this->school, 'status' => 'active', 'realtime_media_mode' => 'hybrid',
    ]));
    $uncertainSession = app(TenantContext::class)->runFor(new TenantKey('school', $this->school), fn () => AiSession::query()->create([
        'student_id' => $this->student, 'school_id' => $this->school, 'status' => 'active', 'realtime_media_mode' => 'hybrid',
    ]));

    $pendingId = biometricIntent(biometricEvent($pendingStudent), 'pending');
    $uncertainId = biometricIntent(biometricEvent($this->student), 'uncertain');

    $disconnectNextIntentUpdate = false;
    DB::connection()->beforeExecuting(function (string $query) use (&$disconnectNextIntentUpdate): void {
        if ($disconnectNextIntentUpdate && str_starts_with(strtolower(ltrim($query)), 'update "carrier_intents"')) {
            $disconnectNextIntentUpdate = false;
            DB::disconnect();
        }
    });

    try {
        $disconnectNextIntentUpdate = true;
        expect(fn () => app(ApplyBiometricConsentRevocations::class)->execute())->toThrow(RuntimeException::class);

        expect(DB::table('carrier_intents')->where('id', $pendingId)->value('state'))->toBe('pending');
        $pendingMode = app(TenantContext::class)->runFor(new TenantKey('school', $this->school), fn () => AiSession::query()->findOrFail($pendingSession->id)->realtime_media_mode->value);
        expect($pendingMode)->toBe('hybrid');

        $disconnectNextIntentUpdate = true;
        expect(fn () => app(ApplyBiometricConsentRevocations::class)->reconcile([$uncertainId], 'Reconnect fence check'))->toThrow(RuntimeException::class);

        expect(DB::table('carrier_intents')->where('id', $uncertainId)->value('state'))->toBe('uncertain');
        $auditCount = app(TenantContext::class)->runFor(TenantKey::platform(), fn () => LocalAuditRow::query()
            ->where('action', 'ai.biometric_consent.reconciled')
            ->count());
        expect($auditCount)->toBe(0);
    } finally {
        $disconnectNextIntentUpdate = false;
    }

    expect(app(ApplyBiometricConsentRevocations::class)->execute())->toBe(['applied' => 1, 'unresolved' => 1]);
    expect(DB::table('carrier_intents')->where('id', $pendingId)->value('state'))->toBe('confirmed');

    $reconciled = app(ApplyBiometricConsentRevocations::class)->reconcile([$uncertainId], 'Post-reconnect recovery succeeds');
    expect($reconciled)->toBe(['reconciled' => 1, 'failed' => 0, 'unresolved' => 0, 'failed_rows' => 0]);
    expect(DB::table('carrier_intents')->where('id', $uncertainId)->value('state'))->toBe('confirmed');
    app(TenantContext::class)->runFor(new TenantKey('school', $this->school), function () use ($pendingSession, $uncertainSession): void {
        expect(AiSession::query()->findOrFail($pendingSession->id)->realtime_media_mode->value)->toBe('library_assist')
            ->and(AiSession::query()->findOrFail($uncertainSession->id)->realtime_media_mode->value)->toBe('library_assist');
    });
});

it('reconciles through configured production HTTP ConsentService and SchoolMembershipReader adapters', function (): void {
    $catalog = new ContractCatalog(dirname(base_path(), 2).'/contracts');
    $autoload = dirname((new ReflectionClass(ClassLoader::class))->getFileName(), 2).'/autoload.php';
    $run = getenv('TEST_RUN_ID') ?: 'local';
    $identityDouble = (new DoubleServer(
        $catalog->contractsDir,
        'identity',
        'ai',
        sys_get_temp_dir().'/edufy-wire-'.$run.'/ai-bio-identity-'.bin2hex(random_bytes(4)),
        $autoload,
    ))->start();
    $schoolDouble = (new DoubleServer(
        $catalog->contractsDir,
        'school',
        'ai',
        sys_get_temp_dir().'/edufy-wire-'.$run.'/ai-bio-school-'.bin2hex(random_bytes(4)),
        $autoload,
    ))->start();

    $previousIdentityUrl = getenv('AI_IDENTITY_URL');
    $previousIdentityCred = getenv('AI_IDENTITY_CREDENTIAL');
    $previousSchoolUrl = getenv('AI_SCHOOL_URL');
    $previousSchoolCred = getenv('AI_SCHOOL_CREDENTIAL');

    try {
        $identityEndpoint = $identityDouble->endpoint();
        $schoolEndpoint = $schoolDouble->endpoint();
        putenv('AI_IDENTITY_URL='.$identityEndpoint->baseUrl);
        putenv('AI_IDENTITY_CREDENTIAL='.substr($identityEndpoint->authorization(), 7));
        putenv('AI_SCHOOL_URL='.$schoolEndpoint->baseUrl);
        putenv('AI_SCHOOL_CREDENTIAL='.substr($schoolEndpoint->authorization(), 7));

        (new AiCoreServiceProvider(app()))->register();

        expect(app(ConsentService::class))->toBeInstanceOf(HttpConsentService::class)
            ->and(app(SchoolMembershipReader::class))->toBeInstanceOf(HttpSchoolMembershipReader::class);

        $identityDouble->plan([
            'identity.consent.read' => [
                'scenario' => 'success',
                'data' => [
                    'result' => [
                        'consents' => [[
                            'type' => 'ai_video_biometric',
                            'current' => [
                                'id' => (string) Str::uuid7(),
                                'actor_id' => $this->parent,
                                'student_id' => $this->student,
                                'type' => 'ai_video_biometric',
                                'school_id' => null,
                                'policy_version' => 'v1',
                                'granted' => false,
                                'granted_at' => '2026-10-16T00:00:00Z',
                            ],
                        ]],
                        'revocations' => [],
                    ],
                ],
            ],
        ]);
        $schoolDouble->plan([
            'school.actor_context.resolve' => [
                'scenario' => 'success',
                'data' => [
                    'result' => [
                        'actor_id' => $this->student,
                        'memberships' => [[
                            'school_id' => $this->school,
                            'student' => true,
                            'parent' => false,
                            'staff' => false,
                            'staff_verified' => false,
                            'positions' => [],
                            'homeroom_class_ids' => [],
                            'teaching_class_ids' => [],
                        ]],
                        'roles' => [],
                        'decision_version' => 'v1:fixture',
                    ],
                ],
            ],
        ]);

        $session = app(TenantContext::class)->runFor(new TenantKey('school', $this->school), fn () => AiSession::query()->create([
            'student_id' => $this->student, 'school_id' => $this->school, 'status' => 'active', 'realtime_media_mode' => 'hybrid',
        ]));
        $id = biometricIntent(biometricEvent($this->student), 'uncertain');

        $this->artisan('ai:consents:reconcile', [
            '--id' => [$id],
            '--reason' => 'HTTP boundary recovery check',
        ])->expectsOutput('Reconciled 1; failed 0; unresolved 0; failed_rows 0.')->assertSuccessful();

        expect(DB::table('carrier_intents')->where('id', $id)->value('state'))->toBe('confirmed');
        $mode = app(TenantContext::class)->runFor(new TenantKey('school', $this->school), fn () => AiSession::query()->findOrFail($session->id)->realtime_media_mode->value);
        expect($mode)->toBe('library_assist');
    } finally {
        $identityDouble->stop();
        $schoolDouble->stop();
        putenv($previousIdentityUrl === false ? 'AI_IDENTITY_URL' : 'AI_IDENTITY_URL='.$previousIdentityUrl);
        putenv($previousIdentityCred === false ? 'AI_IDENTITY_CREDENTIAL' : 'AI_IDENTITY_CREDENTIAL='.$previousIdentityCred);
        putenv($previousSchoolUrl === false ? 'AI_SCHOOL_URL' : 'AI_SCHOOL_URL='.$previousSchoolUrl);
        putenv($previousSchoolCred === false ? 'AI_SCHOOL_CREDENTIAL' : 'AI_SCHOOL_CREDENTIAL='.$previousSchoolCred);
    }
});
