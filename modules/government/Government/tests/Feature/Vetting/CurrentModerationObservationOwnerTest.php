<?php

declare(strict_types=1);

namespace Government\Tests\Feature\Vetting;

use Closure;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Outbox\PolicySnapshot;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Edufy\Tools\Testing\OwnerApplications;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Government\Application\Ports\Moderation\CurrentPrescreen;
use Government\Application\Ports\School\PrescreenPort;
use Government\Application\Vetting\VettingClock;
use Government\Contracts\MinistryVettingProcess;
use Government\Domain\Models\Ministry;
use Government\Domain\Models\MinistryStaff;
use Government\Domain\Models\MinistryStaffVerification;
use Government\Infrastructure\Clients\Moderation\HttpPrescreenPort;
use Government\Tests\Support\ControlledVettingClock;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Support\Facades\DB;
use LogicException;
use RuntimeException;

require_once dirname(__DIR__, 6).'/tools/testing/OwnerApplications.php';

/** Real status/holds; kb-producer completion is a component fixture, never production human authorization. */
final class CurrentModerationObservationOwnerTest extends ServiceTestCase
{
    private ControlledVettingClock $clock;

    private ?OwnerApplications $owners = null;

    private array $environment = [];

    private string $reviewer;

    private string $candidate;

    private string $url;

    private string $bearer;

    private array $basis;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock = new ControlledVettingClock;
        $this->app->instance(VettingClock::class, $this->clock);
        $this->artisan('migrate:fresh')->assertSuccessful();
        OwnerRuntimeFixture::connect();
        $this->assertSame('government_runtime', DB::selectOne('SELECT session_user AS login')->login);
        [$this->reviewer, $this->candidate] = json_decode(getenv('EDUFY_TEST_CANONICAL_ACCOUNTS'), true, flags: JSON_THROW_ON_ERROR);
        $this->owners = new OwnerApplications;
        $setup = $this->owners->run('identity', 'modules/identity/Identity/tests/Fixtures/government-reviewer-admission.php',
            ['action' => 'setup', 'account' => $this->reviewer]);
        $this->assertSame('identity_runtime', $setup['login']);
        $identity = bin2hex(random_bytes(24));
        $url = $this->owners->serve('identity', [['caller' => 'government', 'sha256' => hash('sha256', $identity), 'testing' => true,
            'operations' => ['identity.principal.resolve', 'identity.global_grants.holders']]]);
        $this->env('GOVERNMENT_IDENTITY_URL', $url);
        $this->env('GOVERNMENT_IDENTITY_CREDENTIAL', $identity);
        $this->bearer = bin2hex(random_bytes(24));
        $this->url = $this->owners->serve('moderation', [['caller' => 'government', 'sha256' => hash('sha256', $this->bearer),
            'testing' => true, 'operations' => ['moderation.prescreen.request', 'moderation.prescreen.status']]]);
        $this->env('GOVERNMENT_MODERATION_URL', $this->url);
        $this->env('GOVERNMENT_MODERATION_CREDENTIAL', $this->bearer);
        $this->basis = ['user_id' => $this->candidate, 'ministry_id' => Ministry::factory()->create()->id,
            'basis_kind' => 'order', 'basis_reference' => 'Current status basis', 'basis_file_id' => null,
            'requested_until' => today()->addMonth()->toDateString()];
        app(PolicySnapshot::class)->remember('platform', null, 1, ['gov.appointment_max_months' => 12], []);
        config()->set('database.connections.moderation_probe', config('database.connections.pgsql'));
        $this->assertInstanceOf(HttpPrescreenPort::class, app(CurrentPrescreen::class));
        $this->assertFalse(class_exists('Moderation\\Domain\\Models\\PrescreenVerdict'));
    }

    protected function tearDown(): void
    {
        $this->owners?->stop();
        DB::purge('moderation_probe');
        foreach ($this->environment as $key => $value) {
            putenv($value === false ? $key : $key.'='.$value);
        }
        OwnerRuntimeFixture::restore();
        parent::tearDown();
    }

    public function test_real_hold_survives_reload_payload_cannot_allow_and_owner_completion_recovers_current_case(): void
    {
        $this->platform(function (): void {
            $v = $this->held();
            $this->app->forgetInstance(MinistryVettingProcess::class);
            $this->assertSame('hold', app(CurrentPrescreen::class)->current($v->attributesToArray())['verdict']);
            $this->denied(fn () => $this->resolve($v, ['verdict' => 'allow', 'reasons' => ['forged']]));
            $this->assertSame('prescreen_hold', $v->fresh()->status);
            $this->assertFalse($v->fresh()->prescreen_completed);
            $done = $this->complete($v);
            $this->assertSame(['government', 'ministry_staff_verification', $v->id, 0, 'allowed'],
                [$done['owner'], $done['object_type'], $done['object_id'], $done['object_revision'], $done['verdict']]);
            $this->assertSame('in_review', $this->resolve($v, ['verdict' => 'reject', 'reasons' => ['untrusted']]));
            $this->assertTrue($v->fresh()->prescreen_completed);
            $this->assertStringNotContainsString('untrusted', $v->fresh()->review_notes);
            $this->assertSame(0, MinistryStaff::query()->count());
            $this->record('hold-recovery', ['request' => $v->request_id, 'case' => $v->case_id,
                'real_hold' => true, 'completion' => 'owner-local component fixture; not human authority acceptance', 'payload_not_authoritative' => true]);
        });
    }

    public function test_owner_denial_wins_over_allow_hint_and_resubmit_invalidates_old_case_and_hash(): void
    {
        $this->platform(function (): void {
            $v = $this->held();
            $old = $v->attributesToArray();
            $oldHash = $this->fixture('inspect', $v)['verdict']['content_hash'];
            $this->complete($v, 'reject');
            $this->assertSame('changes_requested', $this->resolve($v, ['verdict' => 'allow']));
            $this->assertFalse($v->fresh()->prescreen_completed);
            $this->assertSame('submitted', $this->process()->fire('gov_vetting.resubmit', $v->id,
                [...$this->basis, 'basis_reference' => 'Changed hash and revision'], $this->candidate));
            $this->assertSame('prescreen_hold', $this->process()->startPrescreen($v->id));
            $v->refresh();
            $this->assertSame(1, $v->basis_revision);
            $this->assertNotSame($old['request_id'], $v->request_id);
            $this->assertNotSame($old['case_id'], $v->case_id);
            $new = $this->fixture('inspect', $v)['verdict'];
            $this->assertSame([$v->id, 1], [$new['object_id'], $new['object_revision']]);
            $this->assertNotSame($oldHash, $new['content_hash']);
            $this->denied(fn () => $this->resolve($v, ['request_id' => $old['request_id'], 'case_id' => $old['case_id']]));
            $this->denied(fn () => app(CurrentPrescreen::class)->current($old));
            $this->assertSame('prescreen_hold', $v->fresh()->status);
        });
    }

    public function test_real_revocation_newer_revision_outage_and_ambient_transaction_cannot_approve(): void
    {
        $this->platform(function (): void {
            $v = $this->held();
            $this->complete($v);
            $this->assertSame('in_review', $this->resolve($v));
            $this->fixture('revoke', $v);
            $this->denied(fn () => $this->approve($v));
            $this->env('GOVERNMENT_MODERATION_URL', 'http://127.0.0.1:9');
            $this->denied(fn () => $this->approve($v));
            $this->env('GOVERNMENT_MODERATION_URL', $this->url);
            // A real newer object revision makes the older status non-current even without local edits.
            $next = app(PrescreenPort::class)->start([...$v->attributesToArray(), 'basis_revision' => 1,
                'content' => ['kind' => 'profile_field', 'text' => 'Newer remote basis'], 'media' => []]);
            $this->assertSame('hold', $next['verdict']);
            $this->denied(fn () => app(CurrentPrescreen::class)->current($v->attributesToArray()));
            DB::transaction(function () use ($v): void {
                $this->denied(fn () => app(CurrentPrescreen::class)->current($v->attributesToArray()));
                $this->denied(fn () => $this->approve($v));
            });
            $this->assertSame('in_review', $v->fresh()->status);
            $this->assertSame(0, MinistryStaff::query()->count());
        });
    }

    public function test_status_io_is_outside_locks_and_captured_local_binding_is_rechecked_after_response(): void
    {
        $this->platform(function (): void {
            $v = $this->held();
            $this->complete($v);
            $calls = 0;
            $this->transport(function () use ($v, &$calls): void {
                $calls++;
                $this->assertSame(0, DB::transactionLevel());
                DB::connection('moderation_probe')->transaction(function ($probe) use ($v): void {
                    $probe->statement("SET LOCAL lock_timeout = '150ms'");
                    $row = $probe->table('idt_ministry_staff_verifications')->where('id', $v->id)->lockForUpdate()->first();
                    $this->assertNotNull($row);
                    $probe->table('idt_ministry_staff_verifications')->where('id', $v->id)->update(['request_id' => CallContext::uuid()]);
                });
            });
            $this->denied(fn () => $this->resolve($v));
            $this->assertSame(1, $calls);
            $this->assertSame('prescreen_hold', $v->fresh()->status);
            $this->assertFalse($v->fresh()->prescreen_completed);
        });
    }

    public function test_status_rejects_corrupt_request_case_revision_completeness_and_current_metadata(): void
    {
        $this->platform(function (): void {
            $v = $this->held();
            $this->complete($v);
            foreach ([['prescreen_id' => CallContext::uuid()], ['object_revision' => 1], ['held_id' => CallContext::uuid()],
                ['held_id' => null], ['complete' => false], ['current' => false], ['status' => 'revoked'],
                ['verdict' => 'rejected', 'complete' => false]] as $corruption) {
                $this->transport(static fn () => null, $corruption);
                $this->denied(fn () => $this->resolve($v, ['verdict' => 'allow']));
                $this->assertSame('prescreen_hold', $v->fresh()->status);
                $this->assertFalse($v->fresh()->prescreen_completed);
            }
        });
    }

    public function test_approval_rechecks_completion_binding_and_observation_deadline_under_lock(): void
    {
        $this->platform(function (): void {
            $v = $this->held();
            $this->complete($v);
            $this->resolve($v);
            $calls = 0;
            $this->transport(function () use ($v, &$calls): void {
                $calls++;
                $this->assertSame(0, DB::transactionLevel());
                DB::connection('moderation_probe')->table('idt_ministry_staff_verifications')->where('id', $v->id)->update(['prescreen_completed' => false]);
            });
            $this->denied(fn () => $this->approve($v));
            $this->assertSame(1, $calls);
            $v->update(['prescreen_completed' => true]);
            $this->transport(function (): void {
                $this->clock->advance(2.05);
            });
            $this->denied(fn () => $this->approve($v));
            $this->assertSame('in_review', $v->fresh()->status);
            $this->assertSame(0, MinistryStaff::query()->count());
        });
    }

    private function held(): MinistryStaffVerification
    {
        $id = $this->process()->submit($this->basis, $this->candidate);
        $this->assertSame('prescreen_hold', $this->process()->startPrescreen($id));
        $v = MinistryStaffVerification::query()->findOrFail($id);
        $actual = $this->fixture('inspect', $v)['verdict'];
        $this->assertSame([$v->id, $v->basis_revision, 'held', 'active', 'committed'],
            [$actual['object_id'], $actual['object_revision'], $actual['verdict'], $actual['status'], $actual['preparation']]);

        return $v;
    }

    public function test_lock_delay_expires_held_observation_and_post_response_revoke_has_the_adopted_race(): void
    {
        $this->platform(function (): void {
            $v = $this->held();
            $this->complete($v);
            $afterResponse = false;
            $delay = true;
            $this->transport(function () use (&$afterResponse): void {
                $afterResponse = true;
            });
            DB::connection()->beforeExecuting(function ($sql) use (&$delay, &$afterResponse): void {
                if ($delay && $afterResponse && str_contains($sql, 'idt_ministry_staff_verifications') && str_contains($sql, 'for update')) {
                    $delay = false;
                    $this->clock->advance(2.05);
                }
            });
            $this->denied(fn () => $this->resolve($v));
            $this->assertFalse($delay);
            $this->assertSame('prescreen_hold', $v->fresh()->status);
            $this->assertFalse($v->fresh()->prescreen_completed);
            $this->transport(static fn () => null);
            $this->assertSame('in_review', $this->resolve($v));
            $revoked = false;
            $this->transport(function () use ($v, &$revoked): void {
                if (! $revoked) {
                    $this->fixture('revoke', $v);
                    $revoked = true;
                }
            });
            // Captured allowed response precedes this revoke; no cross-owner atomic revocation is promised.
            $this->assertSame('approved', $this->approve($v));
            $this->assertTrue($revoked);
            $this->assertSame(1, MinistryStaff::query()->count());
            $this->denied(fn () => app(CurrentPrescreen::class)->current($v->fresh()->attributesToArray()));
            $this->record('observation-boundary', ['expired_after_lock_delay' => 'denied',
                'revoke_after_last_response' => 'bounded race; approved historical result retained', 'new_status_observes_revoke' => true]);
        });
    }

    private function complete(MinistryStaffVerification $v, string $verdict = 'allow'): array
    {
        return $this->fixture('resolve', $v, ['resolved_verdict' => $verdict])['verdict'];
    }

    private function fixture(string $action, MinistryStaffVerification $v, array $extra = []): array
    {
        $out = $this->owners->run('moderation', 'modules/moderation/Moderation/tests/Fixtures/kb-producer.php',
            $extra + ['action' => $action, 'verdict' => $v->request_id, 'actor' => $this->reviewer]);
        $this->assertSame('moderation_runtime', $out['login']);

        return $out;
    }

    private function resolve(MinistryStaffVerification $v, array $extra = []): string
    {
        return $this->process()->applyModerationResolution($v->id, $extra + ['request_id' => $v->request_id, 'case_id' => $v->case_id]);
    }

    private function approve(MinistryStaffVerification $v): string
    {
        return $this->process()->fire('gov_vetting.approve', $v->id, ['basis_verified' => true, 'basis_verified_offline' => true], $this->reviewer);
    }

    private function transport(Closure $after, array $corruption = []): void
    {
        $stack = HandlerStack::create();
        $stack->push(fn ($next) => fn ($request, $options) => $next($request, $options)->then(function ($response) use ($after, $corruption) {
            $after();
            if ($corruption !== []) {
                // Named hostile response fixture layered after the actual owner response, never production authority.
                $body = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
                $body['data']['result'] = array_replace($body['data']['result'], $corruption);

                return $response->withBody(Utils::streamFor(json_encode($body, JSON_THROW_ON_ERROR)));
            }

            return $response;
        }));
        app()->instance(CurrentPrescreen::class, new HttpPrescreenPort(new WireClient(new ContractCatalog(dirname(base_path(), 2).'/contracts'),
            new OwnerEndpoint('government', 'moderation', $this->url, $this->bearer, true), http: new Client(['handler' => $stack])),
            fn ($purpose) => new CallContext(CallContext::uuid(), CallContext::uuid(), ['type' => 'platform', 'owner' => 'moderation', 'id' => null, 'purpose' => $purpose])));
    }

    private function process(): MinistryVettingProcess
    {
        return app(MinistryVettingProcess::class);
    }

    private function platform(Closure $run): mixed
    {
        return app(TenantContext::class)->runFor(TenantKey::platform(), $run);
    }

    private function denied(Closure $run): void
    {
        try {
            $run();
        } catch (LogicException|RuntimeException) {
            $this->addToAssertionCount(1);

            return;
        }
        $this->fail('Expected current moderation admission to refuse.');
    }

    private function env(string $key, string $value): void
    {
        if (! array_key_exists($key, $this->environment)) {
            $this->environment[$key] = getenv($key);
        }
        putenv($key.'='.$value);
    }

    private function record(string $name, array $data): void
    {
        $dir = dirname(base_path(), 2).'/storage/hybrid/government-current-moderation-observation/runtime';
        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        file_put_contents($dir.'/'.getenv('TEST_RUN_ID').'-'.$name.'.json', json_encode($data, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
    }
}
