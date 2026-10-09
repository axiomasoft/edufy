<?php

declare(strict_types=1);

use AiCore\Contracts\CrisisReportData;
use AiCore\Contracts\CrisisReporter;
use AiCore\Domain\Models\AiCrisisEvent;
use AiCore\Infrastructure\Detectors\CrisisEventWithoutNotificationDetector;
use Database\Seeders\SetDefinitionsSeeder;
use Edufy\Kernel\Tenancy\TenantContext;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Platform\Database\Seeders\SetScopeLevelsSeeder;
use SchoolOrg\Domain\Models\School;

require_once __DIR__.'/support.php';

uses(RefreshDatabase::class)->group('CommunicationsInvariants');

beforeEach(function (): void {
    $this->seed(SetScopeLevelsSeeder::class);
    $this->seed(SetDefinitionsSeeder::class);
});

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

describe('CommunicationsInvariants inv 27', function (): void {
    it('detector returns zero on a clean database slice', function (): void {
        expect(communicationsRunDetector(fn () => app(CrisisEventWithoutNotificationDetector::class)->eventIds()))->toBe([]);
    });

    it('detector returns crisis events missing parent notification', function (): void {
        $student = User::factory()->create();
        AiCrisisEvent::factory()->create([
            'student_id' => $student->id,
            'parent_notified_at' => null,
        ]);

        expect(communicationsRunDetector(fn () => app(CrisisEventWithoutNotificationDetector::class)->eventIds()))->not->toBeEmpty();
    });

    it('negative ritual: crisis reporter sets parent_notified_at', function (): void {
        $school = School::factory()->create();
        $student = User::factory()->create();
        $eventId = app(TenantContext::class)->runForSchool(
            schoolId: $school->id,
            operation: fn () => app(CrisisReporter::class)->report(new CrisisReportData(
                studentId: $student->id,
                schoolId: $school->id,
                triggerSource: 'test',
                category: 'self_harm',
                actionTaken: 'notified_parent',
            )),
        );
        $event = AiCrisisEvent::query()->findOrFail($eventId);
        expect($event->parent_notified_at)->not->toBeNull();
    });
});
