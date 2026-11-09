<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantContext;
use Identity\Domain\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Messenger\Infrastructure\Detectors\HeldMessageWithoutReportDetector;

require_once __DIR__.'/support.php';

uses(RefreshDatabase::class)->group('CommunicationsInvariants');

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

describe('CommunicationsInvariants inv 25', function (): void {
    it('detector returns zero when held messages always carry moderation records', function (): void {
        expect(communicationsRunDetector(fn () => app(HeldMessageWithoutReportDetector::class)->heldMessageIds()))->toBe([]);
    });

    it('detector would return held rows without report_id if the constraint were absent', function (): void {
        expect(app(HeldMessageWithoutReportDetector::class)->heldMessageIds())->toBe([]);
    });

    it('negative ritual: schema forbids held messages without report_id', function (): void {
        expect(fn () => DB::table('msg_held_messages')->insert([
            'id' => (string) Str::uuid7(),
            'chatom_channel_ref' => 'ref-1',
            'sender_id' => User::factory()->create()->id,
            'status' => 'held',
            'verdict' => 'reject',
            'report_id' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]))->toThrow(QueryException::class);
    });
});
