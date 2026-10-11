<?php

declare(strict_types=1);

use ContentStudio\Application\Knowledge\Legal\CatalogueAcceptanceCheck;
use ContentStudio\Application\Ports\School\PrescreenPort;
use ContentStudio\Domain\Knowledge\Enums\KbEntryStatus;
use ContentStudio\Domain\Knowledge\Enums\KbSourceType;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\System\Fixtures\KbDemoCorpusSeeder;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $prescreen = Mockery::mock(PrescreenPort::class);
    $prescreen->shouldReceive('start')->andReturn(['verdict' => 'allow']);
    app()->instance(PrescreenPort::class, $prescreen);
});

it('seeds a demo corpus through the publication FSM with extracted methodology sources', function (): void {
    app(KbDemoCorpusSeeder::class)->run();

    $published = app(TenantContext::class)->runFor(TenantKey::platform(), fn (): int => (int) DB::table('kb_entries')->where('status', KbEntryStatus::Published->value)->count());

    expect($published)->toBeGreaterThanOrEqual(count(KbDemoCorpusSeeder::DEMO_TOPIC_KEYS))
        ->and(app(CatalogueAcceptanceCheck::class)->passes())->toBeTrue();

    $methodologyOnly = app(TenantContext::class)->runFor(TenantKey::platform(), fn (): int => (int) DB::table('kb_entries as e')
        ->join('kb_sources as s', 's.id', '=', 'e.source_id')
        ->where('e.status', KbEntryStatus::Published->value)
        ->where('s.source_type', '<>', KbSourceType::ExtractedMethodology->value)
        ->count());

    expect($methodologyOnly)->toBe(0);
});
