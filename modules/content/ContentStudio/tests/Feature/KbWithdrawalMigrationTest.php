<?php

declare(strict_types=1);

namespace ContentStudio\Tests\Feature;

use ContentStudio\Domain\Knowledge\Models\KbEntry;
use ContentStudio\Domain\Knowledge\Models\KbPublicationBasis;
use ContentStudio\Domain\Knowledge\Models\KbRevisionWithdrawal;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/** Administrator DDL/custody contour only; fabricated schema rows never count as owner publication acceptance. */
final class KbWithdrawalMigrationTest extends ServiceTestCase
{
    use CommittedDatabase;

    public function test_empty_rollback_and_reinstall_restore_owner_schema(): void
    {
        $migration = $this->migration();
        $migration->down();
        self::assertFalse(Schema::hasTable('kb_revision_withdrawals'));
        $migration->up();
        self::assertTrue(Schema::hasTable('kb_revision_withdrawals'));
    }

    public function test_used_withdrawal_authority_cannot_be_deleted_reassigned_or_rolled_back(): void
    {
        app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
            $entry = KbEntry::factory()->create();
            $verdict = (string) Str::uuid7();
            $basis = KbPublicationBasis::query()->create(['entry_id' => $entry->id, 'object_revision' => 1, 'school_id' => null,
                'request' => [], 'prescreen_id' => $verdict, 'request_verdict_revision' => 1,
                'verdict_id' => $verdict, 'policy_version' => 1, 'verdict_revision' => 1, 'accepted_at' => now()]);
            $row = KbRevisionWithdrawal::query()->create(['basis_id' => $basis->id, 'event_id' => (string) Str::uuid7(),
                'school_id' => null, 'effect' => 'publication_blocked', 'created_at' => now()]);
            foreach ([fn () => KbRevisionWithdrawal::query()->delete(),
                fn () => KbRevisionWithdrawal::query()->update(['event_id' => (string) Str::uuid7()]),
                fn () => DB::getPdo()->prepare('UPDATE kb_revision_withdrawals SET school_id = ? WHERE id = ?')->execute([(string) Str::uuid7(), $row->id]),
                fn () => $this->migration()->down()] as $attempt) {
                try {
                    DB::transaction($attempt);
                    self::fail('Durable withdrawal custody must survive.');
                } catch (\PDOException $error) {
                    self::assertSame('23514', $error->getCode());
                }
            }
            self::assertTrue(Schema::hasTable('kb_revision_withdrawals'));
            self::assertSame(1, KbRevisionWithdrawal::query()->count());
        });
    }

    private function migration(): object
    {
        return require dirname(__DIR__, 2).'/database/migrations/2026_10_17_050000_create_kb_revision_withdrawals.php';
    }
}
