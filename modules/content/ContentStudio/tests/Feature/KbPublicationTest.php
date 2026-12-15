<?php

declare(strict_types=1);

namespace ContentStudio\Tests\Feature;

use ContentStudio\Application\Knowledge\Publication\KbPublicationBinding;
use ContentStudio\Application\Knowledge\Publication\PublishEntry;
use ContentStudio\Application\Knowledge\Publication\SubmitEntry;
use ContentStudio\Application\Ports\Moderation\PublicationPrescreen;
use ContentStudio\Contracts\KbContext;
use ContentStudio\Contracts\KbResolverPort;
use ContentStudio\Domain\Knowledge\Enums\KbEntryStatus;
use ContentStudio\Domain\Knowledge\Enums\KbLegalStatus;
use ContentStudio\Domain\Knowledge\Enums\KbSourceType;
use ContentStudio\Domain\Knowledge\Models\KbEntry;
use ContentStudio\Domain\Knowledge\Models\KbPublicationBasis;
use ContentStudio\Domain\Knowledge\Models\KbSource;
use ContentStudio\Domain\Knowledge\Models\KbTopic;
use ContentStudio\Infrastructure\Knowledge\KbCacheKey;
use ContentStudio\Tests\Support\KbAuditReadFixture;
use ContentStudio\Tests\Support\KbOwnerFixture;
use ContentStudio\Tests\Support\KbPrescreenFixture;
use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\StateMachine\StateMachineRegistry;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Runtime\StateMachine\NamedStateMachine;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Data\Context\IsolationIdentity;
use Tenant\Data\Context\Purpose;
use Tenant\Data\Context\Selection;

require_once __DIR__.'/../Support/KbOwnerFixture.php';

/** Actual content_runtime and K1; Moderation is a named external port fixture, not real LLM acceptance. */
#[Group('k1-real')]
final class KbPublicationTest extends ServiceTestCase
{
    use KbOwnerFixture;

    private const string ACTOR = '01920000-0000-7000-8000-0000000000b1';

    private const string MODERATOR = '01920000-0000-7000-8000-0000000000b2';

    private KbPrescreenFixture $prescreen;

    protected function setUp(): void
    {
        parent::setUp();
        $this->connectKbOwner();
        $this->enableKbComponentCapabilities();
        $this->prescreen = new KbPrescreenFixture;
        $this->app->instance(PublicationPrescreen::class, $this->prescreen);
    }

    protected function tearDown(): void
    {
        $this->restoreKbOwner();
        parent::tearDown();
    }

    public function test_current_exact_basis_is_published_and_locally_lookupable_without_confusing_display_version(): void
    {
        $this->scope(function (): void {
            self::assertSame('content_runtime', DB::selectOne('SELECT session_user AS login')->login);
            $topic = KbTopic::factory()->create();
            $first = $this->draft(['topic_id' => $topic->id, 'version' => 7]);
            $this->publish($first);
            $second = $this->draft(['topic_id' => $topic->id]);
            $this->publish($second);
            $basis = KbPublicationBasis::query()->findOrFail($second->fresh()->published_basis_id);
            self::assertSame(8, $second->fresh()->version);
            self::assertSame(1, $basis->object_revision);
            self::assertSame(1, $basis->request['object_revision']);
            self::assertSame(hash('sha256', $basis->request['snapshot']['body']), $basis->request['content_hash']);
            self::assertNotSame($basis->id, $basis->verdict_id);
            self::assertSame(KbEntryStatus::Archived, $first->fresh()->status);
            self::assertSame($basis->id, app(KbPublicationBinding::class)->accepted('content', $basis->verdict_id, 1, null)?->id);
            self::assertNull(app(KbPublicationBinding::class)->accepted('school', $basis->verdict_id, 1, null));
            self::assertNull(app(KbPublicationBinding::class)->accepted('content', $basis->verdict_id, 2, null));
            self::assertNotNull(Cache::store('central')->get(app(KbCacheKey::class)->topic($topic->id).':generation'));
            self::assertSame(self::MODERATOR, $second->fresh()->moderated_by);
            self::assertNotNull($second->fresh()->moderated_at);
            self::assertSame(2, DB::table('carrier_outbox')->whereRaw("payload->>'action' = ?", ['kb_entry.publish'])->count());
            self::assertSame(2, KbAuditReadFixture::query()->where('action', 'kb_entry.publish')->count());
        });
    }

    public function test_platform_addition_invalidates_a_warm_school_resolution(): void
    {
        $first = $this->scope(function (): KbEntry {
            $entry = $this->draft();
            $this->publish($entry);

            return $entry;
        });
        $school = new IsolationIdentity('school', (string) Str::uuid7());
        app(TenantRuntime::class)->run(Selection::single($school), new Purpose('test:kb'), function () use ($first, $school): void {
            self::assertSame('tenant', config('cache.default'));
            $context = new KbContext(scopeIds: ['school' => $school->id], studentAge: 7);
            $resolver = app(KbResolverPort::class);
            $keys = app(KbCacheKey::class);
            $topic = $keys->topic($first->topic_id);
            $generation = Cache::store('central')->get($topic.':generation');
            self::assertIsString($generation);
            self::assertCount(1, $resolver->resolve($first->topic_id, $context)->entries);
            $key = $keys->resolve($topic, $context->scopeIds, 7, $generation);
            self::assertSame($first->id, Cache::store('tenant')->get($key)['entries'][0]['entry_id']);

            $added = $this->scope(function () use ($first): KbEntry {
                $entry = $this->draft(['topic_id' => $first->topic_id, 'age_min' => 6, 'age_max' => 8]);
                $this->publish($entry);

                return $entry;
            });
            $nextGeneration = Cache::store('central')->get($topic.':generation');
            self::assertTrue(Str::isUuid($nextGeneration, 7));
            self::assertNotSame($generation, $nextGeneration);
            self::assertSame($first->id, Cache::store('tenant')->get($key)['entries'][0]['entry_id']);
            self::assertEqualsCanonicalizing([$first->id, $added->id], array_column($resolver->resolve($first->topic_id, $context)->entries, 'entryId'));
        });
    }

    public function test_acceptance_requires_the_publication_transaction_before_locking(): void
    {
        $this->scope(function (): void {
            $entry = $this->draft();
            $outcome = app(KbPublicationBinding::class)->prepare($entry->id);
            self::assertSame(0, DB::transactionLevel());
            try {
                app(KbPublicationBinding::class)->accept($outcome);
                self::fail('Acceptance outside the publication transaction must be refused.');
            } catch (LogicException $error) {
                self::assertSame('KB acceptance requires the local publication transaction.', $error->getMessage());
            }
            self::assertNull($outcome->basis->fresh()->getAttribute('accepted_at'));
            $this->publish($entry);
            self::assertSame(KbEntryStatus::Published, $entry->fresh()->status);
        });
    }

    public static function invalidResponses(): array
    {
        return ['stale' => [['current' => false]], 'revoked' => [['status' => 'revoked']],
            'incomplete' => [['complete' => false]], 'reject' => [['verdict' => 'rejected']],
            'held' => [['verdict' => 'held', 'complete' => false]], 'old revision' => [['object_revision' => 0]],
            'policy changed' => [['policy_version' => 2]], 'wrong verdict' => [['prescreen_id' => '01920000-0000-7000-8000-0000000000ff']],
            'missing verdict' => [['prescreen_id' => null]], 'edited' => [['content_out' => 'rewritten body']],
            'legacy allow' => [['verdict' => 'allow']], 'missing policy' => [['policy_version' => null]]];
    }

    #[DataProvider('invalidResponses')]
    public function test_publication_denies_noncurrent_or_wrong_binding_responses(array $changes): void
    {
        $this->scope(function () use ($changes): void {
            $entry = $this->draft();
            $this->submit($entry);
            $this->prescreen->onRequest = static fn (array $request, string $operation, array $result): array => [...$result, ...$changes];
            $this->denied(fn () => $this->publish($entry));
            self::assertSame(KbEntryStatus::PendingModeration, $entry->fresh()->status);
            self::assertNull($entry->fresh()->published_basis_id);
        });
    }

    public function test_status_disagreement_and_content_leak_cannot_authorize_publication(): void
    {
        $this->scope(function (): void {
            $entry = $this->draft();
            $this->submit($entry);
            foreach ([['prescreen_id' => (string) Str::uuid7()], ['current' => false], ['content_out' => 'secret']] as $changes) {
                $this->prescreen->onStatus = static fn (array $result): array => [...$result, ...$changes];
                $this->denied(fn () => $this->publish($entry));
            }
            self::assertNull($entry->fresh()->published_basis_id);
        });
    }

    public function test_timeout_retains_exact_request_and_operation_for_retry(): void
    {
        $this->scope(function (): void {
            $entry = $this->draft();
            $this->prescreen->onRequest = static fn (): never => throw new CapabilityUnavailable('moderation.prescreen.request', 'moderation', 'timeout:unknown');
            $this->denied(fn () => $this->submit($entry));
            self::assertSame(KbEntryStatus::Draft, $entry->fresh()->status);
            self::assertSame(1, KbPublicationBasis::query()->count());
            $this->prescreen->onRequest = null;
            $this->submit($entry);
            self::assertSame($this->prescreen->calls[0], $this->prescreen->calls[1]);
            $this->publish($entry);
            self::assertSame($this->prescreen->calls[0], $this->prescreen->calls[2]);
        });
    }

    public function test_concurrent_material_edit_during_remote_io_is_unlocked_and_late_allow_is_fenced(): void
    {
        $this->scope(function (): void {
            $entry = $this->draft();
            $this->submit($entry);
            config()->set('database.connections.kb_racer', config('database.connections.pgsql'));
            $this->prescreen->onRequest = function (array $request, string $operation, array $result) use ($entry): array {
                DB::connection('kb_racer')->transaction(function () use ($entry): void {
                    DB::connection('kb_racer')->statement("SET LOCAL lock_timeout = '500ms'");
                    DB::connection('kb_racer')->table('kb_entries')->where('id', $entry->id)->lock('FOR UPDATE NOWAIT')->first();
                    DB::connection('kb_racer')->table('kb_entries')->where('id', $entry->id)->update(['content' => json_encode($this->content('r2'))]);
                });

                return $result;
            };
            $this->denied(fn () => $this->publish($entry));
            self::assertSame(2, $entry->fresh()->material_revision);
            self::assertNull($entry->fresh()->published_basis_id);
            self::assertSame(1, KbPublicationBasis::query()->firstOrFail()->object_revision);
        });
    }

    public function test_edit_then_revert_still_requires_a_new_revision_and_old_allow_cannot_publish(): void
    {
        $this->scope(function (): void {
            $entry = $this->draft();
            $original = $entry->content;
            $this->submit($entry);
            $entry->update(['content' => $this->content('changed')]);
            $entry->update(['content' => $original]);
            self::assertSame(3, $entry->fresh()->material_revision);
            $old = array_values($this->prescreen->results)[0];
            $this->prescreen->onRequest = static fn (): array => $old;
            $this->denied(fn () => $this->publish($entry));
            self::assertNull($entry->fresh()->published_basis_id);
        });
    }

    public function test_held_then_exact_human_allow_uses_request_replay_before_metadata_status(): void
    {
        $this->scope(function (): void {
            $entry = $this->draft();
            $this->prescreen->onRequest = static fn (array $request, string $operation, array $result): array => [...$result, 'verdict' => 'held', 'complete' => false, 'held_id' => (string) Str::uuid7()];
            $this->submit($entry);
            self::assertNull(KbPublicationBasis::query()->firstOrFail()->verdict_id);
            $this->denied(fn () => $this->publish($entry));
            $this->prescreen->onRequest = null;
            foreach ($this->prescreen->results as $operation => $result) {
                $this->prescreen->results[$operation] = [...$result, 'verdict' => 'allowed', 'complete' => true, 'revision' => 2];
            }
            $this->publish($entry);
            self::assertSame(KbEntryStatus::Published, $entry->fresh()->status);
        });
    }

    public function test_submit_reject_returns_to_draft_and_cannot_expose(): void
    {
        $this->scope(function (): void {
            $entry = $this->draft();
            $this->prescreen->onRequest = static fn (array $request, string $operation, array $result): array => [...$result, 'verdict' => 'rejected'];
            $this->submit($entry);
            self::assertSame(KbEntryStatus::Draft, $entry->fresh()->status);
            self::assertNull(KbPublicationBasis::query()->firstOrFail()->verdict_id);
        });
    }

    public function test_human_completion_confirms_current_verdict_without_reusing_a_forbidden_old_operation(): void
    {
        $this->scope(function (): void {
            $entry = $this->draft();
            $original = null;
            $this->prescreen->onRequest = function (array $request, string $operation, array $result) use (&$original): array {
                if ($original === null) {
                    $original = $operation;

                    return $this->prescreen->results[$operation] = [...$result, 'verdict' => 'held', 'complete' => false];
                }
                if ($operation === $original) {
                    // Actual WireKernel rejects replay after PrescreenDecisions' revision-bound authorization changes.
                    throw new CapabilityUnavailable('moderation.prescreen.request', 'moderation', 'wire:forbidden:not_applied');
                }

                return $this->prescreen->results[$operation] = $this->prescreen->results[$original];
            };
            $this->submit($entry);
            $this->prescreen->results[$original] = [...$this->prescreen->results[$original], 'verdict' => 'allowed', 'complete' => true, 'revision' => 2];
            $real = app(StateMachinePort::class);
            /** @var AuditPort&Mockery\MockInterface $audit */
            $audit = Mockery::mock(AuditPort::class);
            $audit->shouldReceive('write')->andThrow(new RuntimeException('confirmation commit rollback fixture'));
            $this->app->instance(StateMachinePort::class, new NamedStateMachine(app(StateMachineRegistry::class), app(TenantContext::class), $audit));
            $this->denied(fn () => $this->publish($entry));
            self::assertNull($entry->fresh()->published_basis_id);
            self::assertNull(KbPublicationBasis::query()->firstOrFail()->verdict_id);
            $this->app->instance(StateMachinePort::class, $real);
            $this->publish($entry);
            self::assertSame(KbEntryStatus::Published, $entry->fresh()->status);
            self::assertNotSame($original, $this->prescreen->calls[1][1]);
            self::assertSame($this->prescreen->calls[0][0], $this->prescreen->calls[1][0]);
            self::assertSame($this->prescreen->calls[1], $this->prescreen->calls[2]);
            self::assertSame(2, KbPublicationBasis::query()->firstOrFail()->verdict_revision);
        });
    }

    public function test_legal_failure_metadata_failure_and_noncanonical_moderator_do_not_publish(): void
    {
        $this->scope(function (): void {
            $source = KbSource::factory()->create(['source_type' => KbSourceType::SovietTextbook->value, 'legal_status' => KbLegalStatus::LegalReviewPending->value, 'created_by' => self::ACTOR]);
            $entry = $this->draft(['source_id' => $source->id]);
            $this->submit($entry);
            $this->denied(fn () => $this->publish($entry));
            // Preserve the original approved-source positive through the actual owning named edge.
            app(StateMachinePort::class)->fire('kb_source.approve', 'kb_source', $source->id, self::ACTOR, [
                'legal_reviewed_by' => 'External Counsel', 'legal_reviewed_at' => now()->toIso8601String(),
                'legal_review_notes' => 'Review complete', 'public_domain_basis' => 'PD basis on file',
            ]);
            $this->publish($entry);
            self::assertSame(KbLegalStatus::Approved, $source->fresh()->legal_status);
            self::assertSame(KbEntryStatus::Published, $entry->fresh()->status);
            $valid = $this->draft();
            $this->submit($valid);
            $this->denied(fn () => app(PublishEntry::class)->execute($valid->id, self::MODERATOR, []));
            $this->denied(fn () => app(PublishEntry::class)->execute($valid->id, self::MODERATOR, ['moderated_by' => (string) Str::uuid7(), 'moderated_at' => now()->toIso8601String()]));
            self::assertNull($valid->fresh()->published_basis_id);
        });
    }

    public function test_age_and_scope_edits_invalidate_basis_and_school_mismatch_fails_before_io(): void
    {
        $this->scope(function (): void {
            $entry = $this->draft(['age_min' => 8, 'age_max' => 10]);
            $this->submit($entry);
            $entry->update(['age_min' => 13, 'age_max' => 16]);
            $old = array_values($this->prescreen->results)[0];
            $this->prescreen->onRequest = static fn (): array => $old;
            $this->denied(fn () => $this->publish($entry));
            self::assertSame('child', $this->prescreen->calls[0][0]['age_band']);
            self::assertSame('teen', $this->prescreen->calls[1][0]['age_band']);
            $school = $this->draft(['scope_type' => 'org_schools', 'scope_id' => (string) Str::uuid7()]);
            $calls = count($this->prescreen->calls);
            $this->denied(fn () => $this->submit($school));
            self::assertCount($calls, $this->prescreen->calls);
            try {
                DB::transaction(fn () => $this->draft(['age_min' => 16, 'age_max' => 8]));
                self::fail('Invalid age interval must be denied by the owner schema.');
            } catch (QueryException $error) {
                self::assertSame('23514', $error->getCode());
            }
        });
    }

    public function test_school_scope_lookup_requires_exact_school_and_material(): void
    {
        $school = (string) Str::uuid7();
        app(TenantContext::class)->runFor(new TenantKey('school', $school), function () use ($school): void {
            $entry = $this->draft(['scope_type' => 'org_schools', 'scope_id' => $school]);
            $this->publish($entry);
            $basis = KbPublicationBasis::query()->firstOrFail();
            self::assertSame($school, $basis->request['school_id']);
            self::assertSame($basis->id, app(KbPublicationBinding::class)->accepted('content', $basis->verdict_id, 1, $school)?->id);
            $this->denied(fn () => app(KbPublicationBinding::class)->accepted('content', $basis->verdict_id, 1, (string) Str::uuid7()));
        });
    }

    public function test_direct_status_mutation_and_published_material_edits_are_denied(): void
    {
        $this->scope(function (): void {
            $entry = $this->draft();
            $this->denied(fn () => $entry->update(['status' => 'published']));
            $this->denied(fn () => DB::table('kb_entries')->where('id', $entry->id)->update(['status' => 'published']));
            $this->publish($entry);
            $this->denied(fn () => DB::transaction(fn () => $entry->fresh()->update(['content' => $this->content('unsafe')])));
            self::assertEquals($this->content('r1'), $entry->fresh()->content);
        });
    }

    public function test_publish_rollback_restores_previous_pointer_display_version_and_audit_then_retries_exactly(): void
    {
        $this->scope(function (): void {
            $first = $this->draft();
            $this->publish($first);
            $second = $this->draft(['topic_id' => $first->topic_id]);
            $this->submit($second);
            /** @var AuditPort&Mockery\MockInterface $audit */
            $audit = Mockery::mock(AuditPort::class);
            $audit->shouldReceive('write')->andThrow(new RuntimeException('audit rollback fixture'));
            $real = app(StateMachinePort::class);
            $this->app->instance(StateMachinePort::class, new NamedStateMachine(app(StateMachineRegistry::class), app(TenantContext::class), $audit));
            $this->denied(fn () => $this->publish($second));
            self::assertSame(KbEntryStatus::Published, $first->fresh()->status);
            self::assertSame(KbEntryStatus::PendingModeration, $second->fresh()->status);
            self::assertNull($second->fresh()->published_basis_id);
            self::assertSame(1, $second->fresh()->version);
            self::assertSame(1, DB::table('carrier_outbox')->whereRaw("payload->>'action' = ?", ['kb_entry.publish'])->count());
            self::assertSame(1, KbAuditReadFixture::query()->where('action', 'kb_entry.publish')->count());
            $this->app->instance(StateMachinePort::class, $real);
            $this->publish($second);
            self::assertSame(KbEntryStatus::Archived, $first->fresh()->status);
            self::assertSame(2, $second->fresh()->version);
            self::assertSame($this->prescreen->calls[2], $this->prescreen->calls[3]);
            self::assertSame($this->prescreen->calls[3], $this->prescreen->calls[4]);
        });
    }

    public function test_ambient_transaction_fails_before_remote_io_or_basis(): void
    {
        $this->scope(function (): void {
            $entry = $this->draft();
            DB::beginTransaction();
            try {
                $this->denied(fn () => $this->submit($entry));
            } finally {
                DB::rollBack();
            }
            self::assertSame(0, KbPublicationBasis::query()->count());
            self::assertSame([], $this->prescreen->calls);
        });
    }

    public function test_edit_requires_and_accepts_only_the_new_material_revision(): void
    {
        $this->scope(function (): void {
            $entry = $this->draft();
            $this->submit($entry);
            $old = KbPublicationBasis::query()->firstOrFail();
            $entry->update(['content' => $this->content('r2')]);
            $this->publish($entry);
            $current = KbPublicationBasis::query()->findOrFail($entry->fresh()->published_basis_id);
            self::assertSame(2, $current->object_revision);
            self::assertNotSame($old->id, $current->id);
            self::assertNotSame($old->verdict_id, $current->verdict_id);
            self::assertNotSame($old->request['content_hash'], $current->request['content_hash']);
            self::assertEquals($this->content('r2'), json_decode($current->request['snapshot']['body'], true)['content']);
            // Canonical attribution is metadata; existing actor anonymization must not change the material basis.
            $entry->fresh()->update(['created_by' => self::MODERATOR]);
            self::assertSame(2, $entry->fresh()->material_revision);
            self::assertSame($current->id, $entry->fresh()->published_basis_id);
        });
    }

    public function test_submit_acceptance_and_outbox_rollback_preserve_request_for_exact_retry(): void
    {
        $this->scope(function (): void {
            $entry = $this->draft();
            /** @var AuditPort&Mockery\MockInterface $audit */
            $audit = Mockery::mock(AuditPort::class);
            $audit->shouldReceive('write')->andThrow(new RuntimeException('submit audit rollback fixture'));
            $real = app(StateMachinePort::class);
            $this->app->instance(StateMachinePort::class, new NamedStateMachine(app(StateMachineRegistry::class), app(TenantContext::class), $audit));
            $this->denied(fn () => $this->submit($entry));
            self::assertSame(KbEntryStatus::Draft, $entry->fresh()->status);
            self::assertNull(KbPublicationBasis::query()->firstOrFail()->verdict_id);
            self::assertSame(0, KbAuditReadFixture::query()->count());
            self::assertSame(0, DB::table('carrier_outbox')->count());
            $this->app->instance(StateMachinePort::class, $real);
            $this->submit($entry);
            self::assertSame($this->prescreen->calls[0], $this->prescreen->calls[1]);
        });
    }

    public function test_failed_publication_does_not_leave_an_allow_context_for_direct_fsm_reuse(): void
    {
        $this->scope(function (): void {
            $entry = $this->draft();
            $this->submit($entry);
            $this->denied(fn () => app(PublishEntry::class)->execute($entry->id, self::MODERATOR, []));
            $this->denied(fn () => app(StateMachinePort::class)->fire('kb_entry.publish', 'kb_entry', $entry->id, self::MODERATOR,
                ['moderated_by' => self::MODERATOR, 'moderated_at' => now()->toIso8601String()]));
            self::assertNull($entry->fresh()->published_basis_id);
        });
    }

    private function draft(array $overrides = []): KbEntry
    {
        return KbEntry::factory()->create(['created_by' => self::ACTOR, 'content' => $this->content('r1'), ...$overrides]);
    }

    private function content(string $marker): array
    {
        return ['schema_version' => 1, 'sections' => [['kind' => 'method', 'body' => ['marker' => $marker]]]];
    }

    private function scope(callable $callback): mixed
    {
        return app(TenantContext::class)->runFor(TenantKey::platform(), $callback);
    }

    private function submit(KbEntry $entry): void
    {
        app(SubmitEntry::class)->execute($entry->id, self::ACTOR);
        $entry->refresh();
    }

    private function publish(KbEntry $entry): void
    {
        if ($entry->fresh()->status === KbEntryStatus::Draft) {
            $this->submit($entry);
        }
        app(PublishEntry::class)->execute($entry->id, self::MODERATOR, ['moderated_by' => self::MODERATOR, 'moderated_at' => now()->toIso8601String()]);
    }

    private function denied(callable $action): void
    {
        try {
            $action();
            self::fail('Expected publication denial.');
        } catch (LogicException|RuntimeException $error) {
            self::assertNotSame('', $error->getMessage());
        }
    }
}
