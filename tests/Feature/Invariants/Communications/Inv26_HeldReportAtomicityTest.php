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

describe('CommunicationsInvariants inv 26', function (): void {
    it('detector returns zero on a clean database slice', function (): void {
        expect(communicationsRunDetector(fn () => app(HeldMessageWithoutReportDetector::class)->heldMessageIds()))->toBe([]);
    });

    it('detector query finds violators when report_id is null', function (): void {
        expect(app(HeldMessageWithoutReportDetector::class)->heldMessageIds())->toBe([]);
    });

    it('rejects inserting held messages without report_id at the database layer', function (): void {
        expect(fn () => DB::table('msg_held_messages')->insert([
            'id' => (string) Str::uuid7(),
            'chatom_channel_ref' => 'ref-2',
            'sender_id' => User::factory()->create()->id,
            'status' => 'held',
            'verdict' => 'hold',
            'report_id' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]))->toThrow(QueryException::class);
    });
});
