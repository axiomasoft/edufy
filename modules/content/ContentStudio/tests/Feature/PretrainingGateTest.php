<?php

declare(strict_types=1);

use ContentStudio\Application\Knowledge\RecordPretrainingCompletion;
use ContentStudio\Application\Ports\Platform\SettingsPort;
use ContentStudio\Contracts\PretrainingGate;
use ContentStudio\Domain\Knowledge\Models\KbPretrainingCompletion;
use ContentStudio\Domain\Knowledge\Models\KbTopic;
use Database\Seeders\SetDefinitionsSeeder;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Platform\Database\Seeders\SetScopeLevelsSeeder;
use Platform\Infrastructure\Isolation\PerimeterModelList;
use SchoolOrg\Domain\Models\School;
use Tests\System\Fixtures\SchoolOrgScopeLevelsSeeder;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(SetScopeLevelsSeeder::class);
    $this->seed(SchoolOrgScopeLevelsSeeder::class);
    $this->seed(SetDefinitionsSeeder::class);
    $this->tenant = app(TenantContext::class);
    $this->school = School::factory()->create();
    $this->student = User::factory()->create();
    $this->topic = KbTopic::factory()->create(['topic_key' => 'fractions-intro']);
});

afterEach(function (): void {
    $this->tenant->clear();
});

it('treats pretraining as satisfied when kb.pretraining_gate_enabled defaults to false', function (): void {
    $this->tenant->runFor(new TenantKey('school', $this->school->id), function (): void {
        expect(app(PretrainingGate::class)->isSatisfied(
            studentId: $this->student->id,
            topicId: $this->topic->id,
        ))->toBeTrue();
    });
});

it('requires pretraining completion when the school gate is enabled', function (): void {
    $this->tenant->runFor(new TenantKey('school', $this->school->id), function (): void {
        app(SettingsPort::class)->put(
            key: 'kb.pretraining_gate_enabled',
            level: 'school',
            scopeId: $this->school->id,
            value: true,
        );

        expect(app(PretrainingGate::class)->isSatisfied(
            studentId: $this->student->id,
            topicId: $this->topic->id,
        ))->toBeFalse();
    });
});

it('reports satisfied after RecordPretrainingCompletion when the gate is enabled', function (): void {
    $this->tenant->runFor(new TenantKey('school', $this->school->id), function (): void {
        app(SettingsPort::class)->put(
            key: 'kb.pretraining_gate_enabled',
            level: 'school',
            scopeId: $this->school->id,
            value: true,
        );

        app(RecordPretrainingCompletion::class)->execute(
            studentId: $this->student->id,
            topicId: $this->topic->id,
        );

        expect(app(PretrainingGate::class)->isSatisfied(
            studentId: $this->student->id,
            topicId: $this->topic->id,
        ))->toBeTrue();
    });
});

it('records pretraining idempotently and refreshes completed_at', function (): void {
    $firstAt = now()->subHour();
    $this->travelTo($firstAt);

    $first = app(RecordPretrainingCompletion::class)->execute(
        studentId: $this->student->id,
        topicId: $this->topic->id,
    );

    $this->travelTo(now()->addMinutes(30));

    $second = app(RecordPretrainingCompletion::class)->execute(
        studentId: $this->student->id,
        topicId: $this->topic->id,
    );

    expect(KbPretrainingCompletion::query()->count())->toBe(1)
        ->and($second->id)->toBe($first->id)
        ->and($second->completed_at?->getTimestamp())->toBeGreaterThan($firstAt->getTimestamp());
});

it('includes kb pretraining completions in inv 80 perimeter model list', function (): void {
    expect(PerimeterModelList::models())->toContain(KbPretrainingCompletion::class);
});

it('flags deliberate references to kb pretraining completion in scanned perimeter source', function (): void {
    $sample = '<?php namespace Gov\\Bad; use ContentStudio\\Domain\\Knowledge\\Models\\KbPretrainingCompletion; class X { public function run() { return KbPretrainingCompletion::query()->count(); } }';

    expect(PerimeterModelList::scanForViolations(source: $sample))
        ->toContain(KbPretrainingCompletion::class);
});
