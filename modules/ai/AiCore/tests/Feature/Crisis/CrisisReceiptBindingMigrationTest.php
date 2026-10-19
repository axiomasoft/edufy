<?php

declare(strict_types=1);

use AiCore\Contracts\CrisisReportData;
use AiCore\Contracts\CrisisReporter;
use AiCore\Domain\Events\CrisisDetected;
use AiCore\Domain\Models\AiCrisisEvent;
use AiCore\Tests\Support\AiPolicy;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

uses(ServiceTestCase::class, CommittedDatabase::class);

beforeEach(fn () => AiPolicy::forPlatform());
afterEach(fn () => app(TenantContext::class)->clear());

function crisisReceiptBindingMigration(): Migration
{
    $module = dirname((new ReflectionClass(AiCrisisEvent::class))->getFileName(), 4);

    return require $module.'/database/migrations/2026_10_16_140000_bind_crisis_notification_receipts.php';
}

function crisisBindingSignal(AiCrisisEvent $crisis, string $school, ?string $student = null): CrisisDetected
{
    return app(TenantContext::class)->runFor(new TenantKey('school', $school), function () use ($crisis, $student): CrisisDetected {
        $signal = new CrisisDetected(tenant: app(TenantContext::class), registry: app(EventRegistry::class),
            payload: ['crisis_event_id' => $crisis->id, 'student_id' => $student ?? $crisis->student_id]);
        DB::transaction(fn () => app(EventBus::class)->publish($signal));

        return $signal;
    });
}

it('binds a unique owning outbox origin without a notification timestamp or worker-scope inference', function (): void {
    $migration = crisisReceiptBindingMigration();
    $migration->down();
    $legacy = AiCrisisEvent::factory()->create();
    $school = (string) Str::uuid7();
    $signal = crisisBindingSignal($legacy, $school);
    app(TenantContext::class)->runFor(new TenantKey('school', (string) Str::uuid7()), fn () => $migration->up());
    $current = $legacy->refresh();
    expect($current->notification_source_event_id)->toBe($signal->eventId)->and($current->notification_school_id)->toBe($school)
        ->and($current->notification_receipt_event_id)->toBeNull()->and($current->parent_notified_at)->toBeNull();
});

it('leaves ambiguous missing or mismatched legacy origins unbound', function (string $reason): void {
    $migration = crisisReceiptBindingMigration();
    $migration->down();
    $legacy = AiCrisisEvent::factory()->create();
    $school = (string) Str::uuid7();
    if ($reason !== 'missing') {
        $signal = crisisBindingSignal($legacy, $school, student: $reason === 'student' ? (string) Str::uuid7() : null);
        if ($reason === 'duplicate') {
            crisisBindingSignal($legacy, $school);
        }
        if ($reason === 'origin') {
            DB::table('carrier_outbox')->where('id', $signal->eventId)->update(['origin_scope_type' => null, 'origin_scope_id' => null]);
        }
    }
    $migration->up();
    expect($legacy->refresh()->notification_source_event_id)->toBeNull()->and($legacy->notification_school_id)->toBeNull()
        ->and($legacy->notification_receipt_event_id)->toBeNull()->and($legacy->parent_notified_at)->toBeNull();
})->with(['missing', 'duplicate', 'origin', 'student']);

it('refuses schema rollback after a real detection binds its source and preserves every reference', function (): void {
    $school = (string) Str::uuid7();
    AiPolicy::forSchool($school);
    $id = app(TenantContext::class)->runFor(new TenantKey('school', $school), fn () => app(CrisisReporter::class)->report(new CrisisReportData(
        studentId: (string) Str::uuid7(), schoolId: $school, triggerSource: 'synthetic_test', category: 'self_harm', actionTaken: 'notify_staff',
    )));
    $before = AiCrisisEvent::query()->findOrFail($id)->getAttributes();
    expect(fn () => crisisReceiptBindingMigration()->down())->toThrow(QueryException::class, 'ai_crisis_notification_rollback_safe');
    expect(AiCrisisEvent::query()->findOrFail($id)->getAttributes())->toBe($before)
        ->and(Schema::hasColumn((new AiCrisisEvent)->getTable(), 'notification_receipt_event_id'))->toBeTrue();
});

it('round trips unused binding columns while retaining the original legacy row', function (): void {
    $legacy = AiCrisisEvent::factory()->create(['parent_notified_at' => now()]);
    $before = $legacy->parent_notified_at;
    $migration = crisisReceiptBindingMigration();
    $migration->down();
    expect(Schema::hasColumn((new AiCrisisEvent)->getTable(), 'notification_source_event_id'))->toBeFalse();
    $migration->up();
    expect($legacy->refresh()->parent_notified_at->equalTo($before))->toBeTrue()
        ->and($legacy->notification_source_event_id)->toBeNull()->and($legacy->notification_receipt_event_id)->toBeNull();
});
