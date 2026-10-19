<?php

declare(strict_types=1);

namespace ContentStudio\Tests\Feature;

use ContentStudio\Domain\Knowledge\Models\KbEntry;
use ContentStudio\Domain\Knowledge\Models\KbPublicationBasis;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;

/** DDL-only administrator contour, separate from the real runtime binding cases. */
final class KbPublicationBasisMigrationTest extends ServiceTestCase
{
    use CommittedDatabase;

    public function test_empty_rollback_and_reinstall_restore_owner_schema(): void
    {
        $migration = $this->migration();
        $withdrawal = require dirname(__DIR__, 2).'/database/migrations/2026_10_17_050000_create_kb_revision_withdrawals.php';
        $withdrawal->down();
        $migration->down();
        self::assertFalse(Schema::hasTable('kb_publication_bases'));
        self::assertFalse(Schema::hasColumn('kb_entries', 'material_revision'));
        $migration->up();
        $withdrawal->up();
        self::assertTrue(Schema::hasTable('kb_publication_bases'));
        self::assertTrue(Schema::hasColumn('kb_entries', 'published_basis_id'));
    }

    public static function custody(): array
    {
        return ['pending' => [false], 'accepted' => [true]];
    }

    #[DataProvider('custody')]
    public function test_pending_and_used_requests_cannot_be_reassigned_deleted_or_rolled_back(bool $accepted): void
    {
        app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($accepted): void {
            $entry = KbEntry::factory()->create();
            $id = (string) Str::uuid7();
            $verdictId = $accepted ? (string) Str::uuid7() : null;
            KbPublicationBasis::query()->create([
                'id' => $id, 'entry_id' => $entry->id, 'object_revision' => 1, 'school_id' => null,
                'request' => ['snapshot' => ['body' => 'frozen']],
                'prescreen_id' => $verdictId, 'request_verdict_revision' => $accepted ? 1 : null,
                'verdict_id' => $verdictId,
                'policy_version' => $accepted ? 1 : null, 'verdict_revision' => $accepted ? 1 : null,
                'accepted_at' => $accepted ? now() : null,
            ]);
            foreach ([fn () => KbPublicationBasis::query()->delete(),
                fn () => KbPublicationBasis::query()->update(['request' => '{}']),
                fn () => DB::getPdo()->prepare('UPDATE kb_publication_bases SET school_id = ? WHERE id = ?')->execute([(string) Str::uuid7(), $id]),
                fn () => $this->migration()->down()] as $attempt) {
                try {
                    DB::transaction($attempt);
                    self::fail('Custody must survive.');
                } catch (\PDOException $error) {
                    self::assertSame('23514', $error->getCode());
                }
            }
            self::assertTrue(Schema::hasTable('kb_publication_bases'));
            self::assertSame(1, KbPublicationBasis::query()->count());
        });
    }

    private function migration(): object
    {
        return require dirname(__DIR__, 2).'/database/migrations/2026_10_17_040000_create_kb_publication_bases.php';
    }
}
