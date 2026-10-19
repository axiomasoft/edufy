<?php

declare(strict_types=1);

use AiCore\Domain\Enums\CrisisSourceType;
use AiCore\Domain\Models\AiCrisisEvent;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Moderation\Contracts\PrescreenGate;
use Notifications\Contracts\NotificationCategory;
use Notifications\Domain\Models\Notification;

require_once __DIR__.'/support.php';

uses(RefreshDatabase::class);

beforeEach(function (): void {
    crisisP10Seed();
});

it('creates one crisis event and one crisis notification when prescreen allows risky content', function (): void {
    $fixture = crisisP10Fixture();
    crisisP10BindPrescreenRunner(verdict: 'allow');

    app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), function () use ($fixture): void {
        $result = app(PrescreenGate::class)->screen(request: crisisP10PrescreenRequest(fixture: $fixture));
        expect($result['state'])->toBe('published');
    });

    crisisP10DeliverPending(schoolId: $fixture['school']->id);

    app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), function (): void {
        expect(AiCrisisEvent::query()->count())->toBe(1)
            ->and(Notification::query()->where('category', NotificationCategory::Crisis)->count())->toBeGreaterThanOrEqual(1);
    });
});

it('persists factual prescreen source types in ai_crisis_events', function (): void {
    $fixture = crisisP10Fixture();
    crisisP10BindPrescreenRunner(verdict: 'allow');

    app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), function () use ($fixture): void {
        app(PrescreenGate::class)->screen(request: crisisP10PrescreenRequest(fixture: $fixture, overrides: [
            'surface' => 'class_community',
            'subject_type' => 'soc_posts',
            'content_ref' => 'post-ref-42',
        ]));
    });

    $count = DB::table('ai_crisis_events')
        ->whereIn('source_type', CrisisSourceType::factualPrescreenValues())
        ->count();

    expect($count)->toBeGreaterThan(0);
});
