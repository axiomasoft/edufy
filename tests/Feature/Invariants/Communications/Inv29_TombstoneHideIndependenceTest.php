<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantContext;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Messenger\Domain\Models\ModerationRecord;
use Messenger\Infrastructure\Detectors\HiddenWithoutModeratorDetector;
use SchoolOrg\Domain\Models\School;

require_once __DIR__.'/support.php';

uses(RefreshDatabase::class)->group('CommunicationsInvariants');

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

describe('CommunicationsInvariants inv 29', function (): void {
    it('detector returns zero on a clean database slice', function (): void {
        expect(communicationsRunDetector(fn () => app(HiddenWithoutModeratorDetector::class)->recordIds()))->toBe([]);
    });

    it('detector returns hidden moderation records without hidden_by', function (): void {
        $school = School::factory()->create();
        communicationsRunForSchool(schoolId: $school->id, operation: fn () => ModerationRecord::factory()->create([
            'school_id' => $school->id,
            'status' => 'hidden',
            'hidden_by' => null,
        ]));
        expect(communicationsRunDetector(fn () => app(HiddenWithoutModeratorDetector::class)->recordIds()))->not->toBeEmpty();
    });

    it('negative ritual: hidden status requires hidden_by in the detector contract', function (): void {
        $school = School::factory()->create();
        $record = communicationsRunForSchool(schoolId: $school->id, operation: fn () => ModerationRecord::factory()->create([
            'school_id' => $school->id,
            'status' => 'flagged',
            'hidden_by' => User::factory()->create()->id,
        ]));
        expect(communicationsRunDetector(fn () => app(HiddenWithoutModeratorDetector::class)->recordIds()))->toBe([]);
        communicationsRunForSchool(schoolId: $school->id, operation: fn () => $record->update(['status' => 'hidden', 'hidden_by' => null]));
        expect(communicationsRunDetector(fn () => app(HiddenWithoutModeratorDetector::class)->recordIds()))->not->toBeEmpty();
    });
});
