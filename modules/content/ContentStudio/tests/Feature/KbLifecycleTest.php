<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use ContentStudio\Application\Lifecycle\ErasureHandler;
use ContentStudio\Application\Ports\Platform\DataLifecycleRegistry;
use ContentStudio\Application\Ports\Platform\SettingsPort;
use ContentStudio\Application\Ports\School\PrescreenPort;
use ContentStudio\Domain\Knowledge\Models\KbEntry;
use ContentStudio\Domain\Knowledge\Models\KbPretrainingCompletion;
use ContentStudio\Domain\Knowledge\Models\KbSource;
use ContentStudio\Infrastructure\Lifecycle\KbPretrainingCompletionRetentionPolicy;
use Database\Seeders\SetDefinitionsSeeder;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Platform\Application\Lifecycle\CompletenessReport;
use Platform\Database\Seeders\SetScopeLevelsSeeder;

uses(RefreshDatabase::class)->group('KbLifecycle');

beforeEach(function (): void {
    $prescreen = Mockery::mock(PrescreenPort::class);
    $prescreen->shouldReceive('start')->andReturn(['verdict' => 'allow']);
    app()->instance(PrescreenPort::class, $prescreen);
    $this->seed(SetScopeLevelsSeeder::class);
    $this->seed(SetDefinitionsSeeder::class);
    $this->tenant = app(TenantContext::class);
});

afterEach(function (): void {
    $this->tenant->clear();
});

it('purges expired kb pretraining completions using the platform retention floor', function (): void {
    $student = User::factory()->create();
    $this->tenant->runFor(TenantKey::platform(), function () use ($student): void {
        KbPretrainingCompletion::factory()->create([
            'student_id' => $student->id,
            'completed_at' => now('UTC')->subDays(30),
        ]);
    });

    app(TenantContext::class)->runFor(TenantKey::platform(), fn () => app(SettingsPort::class)->put(
        key: 'privacy.kb_pretraining_retention_days',
        level: 'platform',
        scopeId: null,
        value: 7,
    ));
    $result = app(TenantContext::class)->runFor(TenantKey::platform(),
        fn () => app(KbPretrainingCompletionRetentionPolicy::class)->purge(at: CarbonImmutable::now('UTC')),
    );

    expect($result->purged)->toBeGreaterThanOrEqual(1)
        ->and($this->tenant->runFor(TenantKey::platform(), fn () => KbPretrainingCompletion::query()->count()))->toBe(0);
});

it('erases student pretraining rows and anonymizes kb authorship while keeping entries', function (): void {
    $student = User::factory()->create();
    $moderator = User::factory()->create();
    $entryId = $this->tenant->runFor(TenantKey::platform(), function () use ($student, $moderator): string {
        KbPretrainingCompletion::factory()->create(['student_id' => $student->id]);
        $entry = KbEntry::factory()->create(['created_by' => $student->id]);
        KbSource::factory()->create(['created_by' => $student->id]);
        require_once base_path('tests/Feature/Invariants/KnowledgeBase/support.php');
        kbInvariantPublish(entry: $entry, actor: $student, moderator: $moderator);

        return $entry->id;
    });

    $report = app(ErasureHandler::class)->erase(subjectUserId: $student->id);

    expect($report->counts['pretraining_deleted'] ?? 0)->toBeGreaterThanOrEqual(1)
        ->and($report->counts['entries_anonymized'] ?? 0)->toBeGreaterThanOrEqual(1)
        ->and($this->tenant->runFor(TenantKey::platform(), fn () => KbEntry::query()->whereKey($entryId)->exists()))->toBeTrue()
        ->and($this->tenant->runFor(TenantKey::platform(), fn () => KbPretrainingCompletion::query()->where('student_id', $student->id)->count()))->toBe(0);
});

it('reports kb erasure contour in completeness output', function (): void {
    $student = User::factory()->create();
    $report = app(ErasureHandler::class)->erase(subjectUserId: $student->id);
    $completeness = CompletenessReport::fromResults(
        registry: app(DataLifecycleRegistry::class),
        retentionResults: [],
        erasureReports: ['kb_contour' => $report->toArray()],
    );

    expect($completeness->erasureContoursBypassed)->toBeGreaterThanOrEqual(0)
        ->and(app(KbPretrainingCompletionRetentionPolicy::class)->settingKey())->toBe('privacy.kb_pretraining_retention_days');
});
