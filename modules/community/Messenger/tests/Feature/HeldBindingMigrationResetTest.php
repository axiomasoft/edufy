<?php

declare(strict_types=1);

namespace Messenger\Tests\Feature;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Messenger\Domain\Enums\HeldMessageStatus;
use Messenger\Domain\Models\HeldMessage;

final class HeldBindingMigrationResetTest extends ServiceTestCase
{
    private const string SENDER = '01920000-0000-7000-8000-0000000000a1';

    public function test_fresh_and_rollback_preserve_the_held_identity_guards(): void
    {
        foreach ([1, 2] as $reset) {
            $this->artisan('migrate:fresh')->assertSuccessful();
            self::assertSame(1, (int) DB::selectOne("SELECT count(*) AS n FROM pg_proc WHERE oid = to_regprocedure('msg_held_binding_guard()')")->n);
            self::assertSame(1, (int) DB::selectOne("SELECT count(*) AS n FROM pg_trigger WHERE tgrelid = 'msg_held_messages'::regclass AND tgname = 'msg_held_binding_guard' AND NOT tgisinternal")->n);
        }
        $migration = require dirname(__DIR__, 2).'/database/migrations/2026_11_01_120000_bind_messenger_held_identity.php';
        $migration->down();
        self::assertNull(DB::selectOne("SELECT to_regprocedure('msg_held_binding_guard()') AS routine")->routine);
        $migration->up();

        OwnerRuntimeFixture::connect();
        $this->beforeApplicationDestroyed(static fn () => OwnerRuntimeFixture::restore());
        self::assertSame('community_runtime', DB::selectOne('SELECT session_user AS login')->login);

        $school = (string) Str::uuid7();
        app(TenantContext::class)->runFor(new TenantKey('school', $school), function () use ($school): void {
            $id = (string) Str::uuid7();
            $row = ['id' => $id, 'chatom_channel_ref' => (string) Str::uuid7(),
                'sender_id' => self::SENDER, 'report_id' => (string) Str::uuid7(),
                'verdict' => 'queue_to_human', 'status' => 'held', 'school_id' => $school,
                'source_key' => str_repeat('a', 64), 'source_hash' => str_repeat('b', 64),
                'prescreen_request_id' => str_repeat('c', 64), 'prescreen_id' => (string) Str::uuid7(),
                'client_message_id' => 'held-reset-regression'];
            HeldMessage::query()->create($row);
            $this->refuses(fn () => HeldMessage::query()->where('school_id', $school)->where('id', $id)->update(['source_hash' => str_repeat('d', 64)]), 'MESSENGER_HELD_BINDING_IMMUTABLE');
            $this->refuses(fn () => HeldMessage::query()->where('school_id', $school)->where('id', $id)->update(['status' => 'released']), 'msg_held_release_complete');
            $this->refuses(fn () => HeldMessage::query()->create(array_replace($row, [
                'id' => (string) Str::uuid7(), 'source_key' => str_repeat('e', 64), 'source_hash' => null,
            ])), 'msg_held_binding_complete');

            $reviewer = (string) Str::uuid7();
            HeldMessage::query()->where('school_id', $school)->where('id', $id)->update([
                'status' => 'released', 'released_message_ref' => 'native-message', 'released_by' => $reviewer,
            ]);
            self::assertSame(HeldMessageStatus::Released, HeldMessage::query()->where('school_id', $school)->where('id', $id)->value('status'));
            $this->refuses(fn () => HeldMessage::query()->where('school_id', $school)->where('id', $id)->update(['released_by' => (string) Str::uuid7()]), 'MESSENGER_HELD_RELEASE_IMMUTABLE');
            $this->refuses(fn () => HeldMessage::query()->where('school_id', $school)->where('id', $id)->update(['status' => 'held']), 'MESSENGER_HELD_RELEASE_IMMUTABLE');
            self::assertSame($reviewer, HeldMessage::query()->where('school_id', $school)->where('id', $id)->value('released_by'));
            self::assertSame(str_repeat('b', 64), HeldMessage::query()->where('school_id', $school)->where('id', $id)->value('source_hash'));
        });
    }

    private function refuses(callable $effect, string $reason): void
    {
        try {
            DB::transaction($effect);
            self::fail('Held guard accepted '.$reason);
        } catch (QueryException $error) {
            self::assertStringContainsString($reason, $error->getMessage());
        }
    }
}
