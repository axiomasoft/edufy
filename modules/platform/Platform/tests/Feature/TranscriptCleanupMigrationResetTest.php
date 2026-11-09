<?php

declare(strict_types=1);

namespace Platform\Tests\Feature;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\WireException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Platform\Application\Lifecycle\TranscriptCleanupGrants;
use Platform\Domain\Models\TranscriptCleanupGrant;

final class TranscriptCleanupMigrationResetTest extends ServiceTestCase
{
    public function test_resets_preserve_grant_shape_current_authority_and_immutable_revocation(): void
    {
        foreach ([1, 2] as $reset) {
            $this->artisan('migrate:fresh')->assertSuccessful();
            self::assertSame(1, (int) DB::selectOne("SELECT count(*) AS n FROM pg_proc WHERE oid = to_regprocedure('transcript_cleanup_grant_guard()')")->n);
            self::assertSame(1, (int) DB::selectOne("SELECT count(*) AS n FROM pg_trigger WHERE tgrelid = 'transcript_cleanup_grants'::regclass AND tgname = 'transcript_cleanup_grant_guard' AND NOT tgisinternal")->n);
        }
        $migration = require dirname(__DIR__, 2).'/database/migrations/2026_11_02_010000_create_transcript_cleanup_grants.php';
        $migration->down();
        self::assertNull(DB::selectOne("SELECT to_regprocedure('transcript_cleanup_grant_guard()') AS routine")->routine);
        $migration->up();

        OwnerRuntimeFixture::connect();
        $this->beforeApplicationDestroyed(static fn () => OwnerRuntimeFixture::restore());
        self::assertSame('platform_runtime', DB::selectOne('SELECT session_user AS login')->login);
        config(['platform.transcript_cleanup.enabled' => true]);
        $school = (string) Str::uuid7();
        app(TenantContext::class)->runFor(new TenantKey('school', $school), function () use ($school): void {
            $job = ['tenant' => 'school-'.$school, 'session' => 'edufy:chatom:channel:'.Str::uuid7(),
                'source' => 'chatom:source:'.str_repeat('a', 64), 'watermark' => 1,
                'dependency' => 'context', 'operation' => 'fixture:reset', 'hash' => 'sha-256:'.str_repeat('b', 64),
                'store' => 'synthetic.reset', 'payloads' => [['id' => 'fixture:payload',
                    'hash' => 'sha-256:'.str_repeat('c', 64), 'classification' => 'private-invocation',
                    'purpose' => 'chatom.intake', 'retention_until' => now()->subMinute()->toIso8601String(),
                    'copies_hash' => str_repeat('d', 64)]]];
            $grants = app(TranscriptCleanupGrants::class);
            $grant = $grants->issue($job);
            self::assertSame($grant['id'], $grants->current($grant['id'], $grant['token'], $grant['job_hash'])['id']);
            $row = fn () => TranscriptCleanupGrant::query()->where('school_id', $school)->whereKey($grant['id']);
            $this->refusesSql(fn () => $row()->update(['job_hash' => str_repeat('e', 64)]), 'immutable cleanup authority');
            $this->refusesSql(fn () => $row()->delete(), 'retain revocation tombstone');
            $attributes = $row()->firstOrFail()->toArray();
            foreach (['token_hash' => 'invalid', 'policy' => 'invalid', 'job' => [],
                'expires_at' => now()->addMinutes(6)->toIso8601String()] as $field => $invalid) {
                $copy = array_replace($attributes, ['id' => (string) Str::uuid7(),
                    'token_hash' => hash('sha256', (string) Str::uuid7()), $field => $invalid]);
                $this->refusesSql(fn () => TranscriptCleanupGrant::query()->create($copy), 'transcript_cleanup_grant_shape');
            }
            $grants->revoke($grant['id']);
            $revoked = $row()->firstOrFail()->revoked_at;
            self::assertNotNull($revoked);
            $grants->revoke($grant['id']);
            self::assertEquals($revoked, $row()->firstOrFail()->revoked_at);
            $this->refusesSql(fn () => $row()->update(['revoked_at' => null]), 'immutable cleanup authority');
            $this->refusesSql(fn () => $row()->delete(), 'retain revocation tombstone');
            try {
                $grants->current($grant['id'], $grant['token'], $grant['job_hash']);
                self::fail('Revoked cleanup authority remained current');
            } catch (WireException $error) {
                self::assertSame('forbidden', $error->error->value);
            }
            self::assertSame(1, $row()->count());
        });
    }

    private function refusesSql(callable $effect, string $reason): void
    {
        try {
            DB::transaction($effect);
            self::fail('Cleanup grant guard accepted '.$reason);
        } catch (QueryException $error) {
            self::assertStringContainsString($reason, $error->getMessage());
        }
    }
}
