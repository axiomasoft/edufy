<?php

namespace Platform\Tests\Feature;

use DateTimeImmutable;
use DateTimeZone;
use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;
use Edufy\Kernel\StateMachine\NamedTransition;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;
use Platform\Contracts\SettingsPort;
use Platform\Database\Seeders\SetScopeLevelsSeeder;
use Platform\Domain\Models\AuditLog;
use Platform\Domain\Models\SetDefinition;
use Platform\Domain\Models\SetScopeLevel;
use Platform\Domain\Models\SetValue;
use Platform\Domain\Settings\SettingsScopeRegistry;
use Platform\Infrastructure\Settings\SettingsCacheKey;
use Platform\Tests\Feature\Fixtures\SchoolRecord;
use Platform\Tests\Support\CanonicalReferenceStub;
use Tests\TestCase;

final class PlatformCoreTest extends TestCase
{
    use DatabaseMigrations;

    private string $schoolA;

    private string $schoolB;

    private string $actor;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.default' => 'array']);
        $this->schoolA = (string) Str::uuid();
        $this->schoolB = (string) Str::uuid();
        $this->actor = (string) Str::uuid();
        CanonicalReferenceStub::install();
        $this->seed(SetScopeLevelsSeeder::class);
        Schema::create('fixture_school_records', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('school_id');
            $table->string('status')->default('draft');
            $table->string('name')->default('fixture');
            $table->timestampsTz();
        });
        Cache::flush();
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('fixture_school_records');
        parent::tearDown();
    }

    private function tenant(): TenantContext
    {
        return app(TenantContext::class);
    }

    private function settingsFixture(array $constraints = [], string $type = 'enum', mixed $default = 'auto'): SetDefinition
    {
        // This fixture deliberately uses fixture_school_records as its class carrier.
        app()->instance(SettingsScopeRegistry::class, new SettingsScopeRegistry);
        app()->forgetInstance(SettingsPort::class);
        foreach (['school', 'class'] as $level) {
            SetScopeLevel::query()->where('key', $level)->update(['is_active' => true]);
        }

        app(SettingsPort::class)->registerScope(level: 'class', authorize: fn (?string $id, ?string $school): bool => SchoolRecord::query()->whereKey($id)->where('school_id', $school)->exists());

        return SetDefinition::factory()->create(['value_type' => $type, 'default_value' => $default,
            'constraints' => $constraints ?: ($type === 'enum' ? ['enum' => ['auto', 'request', 'off']] : []), 'scope_levels' => ['school', 'class']]);
    }

    public function test_worker_context_is_scoped_and_restored_after_exception(): void
    {
        $tenant = $this->tenant();
        $a = $tenant->runFor(new TenantKey('school', $this->schoolA), fn () => SchoolRecord::query()->create(['school_id' => $this->schoolA]));
        $b = $tenant->runFor(new TenantKey('school', $this->schoolB), fn () => SchoolRecord::query()->create(['school_id' => $this->schoolB]));
        $tenant->runFor(new TenantKey('school', $this->schoolA), function () use ($a, $b): void {
            $this->assertSame([$a->id], SchoolRecord::query()->pluck('id')->all());
            $this->assertNull(SchoolRecord::query()->find($b->id));
            $this->assertSame(0, SchoolRecord::query()->whereKey($b->id)->update(['name' => 'forbidden']));
        });

        try {
            $tenant->runFor(new TenantKey('school', $this->schoolA), fn () => throw new LogicException('job failed'));
        } catch (LogicException $e) {
            $this->assertSame('job failed', $e->getMessage());
        }

        $tenant->runFor(new TenantKey('school', $this->schoolB), fn () => $this->assertSame([$b->id], SchoolRecord::query()->pluck('id')->all()));
        $tenant->runFor(TenantKey::platform(), fn () => $this->assertSame(0, SchoolRecord::query()->count()));
        $this->expectException(LogicException::class);
        SchoolRecord::query()->count();
    }

    public function test_cross_tenant_create_and_reassignment_are_rejected(): void
    {
        $tenant = $this->tenant();
        $tenant->runFor(new TenantKey('school', $this->schoolA), function (): void {
            try {
                SchoolRecord::query()->create(['school_id' => $this->schoolB]);
                $this->fail('cross-tenant create accepted');
            } catch (LogicException) {
                $this->assertSame(0, SchoolRecord::query()->count());
            }

            $record = SchoolRecord::query()->create(['school_id' => $this->schoolA]);
            $this->expectException(LogicException::class);
            SchoolRecord::query()->whereKey($record->id)->update(['school_id' => $this->schoolB]);
        });
    }

    public function test_raw_tenant_query_is_rejected(): void
    {
        $this->tenant()->runFor(new TenantKey('school', $this->schoolA), function (): void {
            $this->expectException(LogicException::class);
            DB::table('fixture_school_records')->get();
        });
    }

    public function test_class_overrides_school_and_missing_override_returns_default(): void
    {
        $definition = $this->settingsFixture();
        $settings = app(SettingsPort::class);
        $tenant = $this->tenant();
        $tenant->runFor(new TenantKey('school', $this->schoolA), function () use ($settings, $definition): void {
            $class = SchoolRecord::query()->create(['school_id' => $this->schoolA]);
            $otherClass = SchoolRecord::query()->create(['school_id' => $this->schoolA]);
            $settings->put(key: $definition->key, level: 'school', scopeId: $this->schoolA, value: 'request');
            $settings->put(key: $definition->key, level: 'class', scopeId: $class->id, value: 'off');
            $this->assertSame('off', $settings->resolve(key: $definition->key, scopeIds: ['class' => $class->id]));
            $this->assertSame('request', $settings->resolve(key: $definition->key, scopeIds: ['class' => $otherClass->id]));
        });
        $tenant->runFor(new TenantKey('school', $this->schoolB), fn () => $this->assertSame('auto', $settings->resolve($definition->key)));
    }

    public function test_scope_filter_and_json_override_do_not_merge(): void
    {
        $definition = $this->settingsFixture(type: 'json', default: ['default' => true]);
        $settings = app(SettingsPort::class);
        $this->tenant()->runFor(new TenantKey('school', $this->schoolA), function () use ($settings, $definition): void {
            $class = SchoolRecord::query()->create(['school_id' => $this->schoolA]);
            $settings->put(key: $definition->key, level: 'school', scopeId: $this->schoolA, value: ['school' => true]);
            $settings->put(key: $definition->key, level: 'class', scopeId: $class->id, value: ['class' => true]);
            $this->assertSame(['class' => true], $settings->resolve(key: $definition->key, scopeIds: ['class' => $class->id]));
            $definition->update(['scope_levels' => ['school']]);
            $this->assertSame(['school' => true], $settings->resolve(key: $definition->key, scopeIds: ['class' => $class->id]));
        });
    }

    public function test_platform_minimum_is_validated_on_write_and_read(): void
    {
        $definition = $this->settingsFixture(constraints: ['min' => 1, 'max' => 500, 'platform_minimum' => 180], type: 'int', default: 180);
        $settings = app(SettingsPort::class);
        $this->tenant()->runFor(new TenantKey('school', $this->schoolA), function () use ($settings, $definition): void {
            $settings->put(key: $definition->key, level: 'school', scopeId: $this->schoolA, value: 200);
            $this->assertSame(200, $settings->resolve($definition->key));
            try {
                $settings->put(key: $definition->key, level: 'school', scopeId: $this->schoolA, value: 30);
                $this->fail('platform floor weakened');
            } catch (ValidationException) {
                $this->assertSame(200, $settings->resolve($definition->key));
            }
            // Инъекция повреждённого источника: read также обязан отвергнуть ослабление.
            $corrupted = DB::connection()->getPdo()->prepare('UPDATE set_values SET value = ?::jsonb WHERE definition_key = ?');
            $corrupted->execute([json_encode(30, JSON_THROW_ON_ERROR), $definition->key]);
            $this->assertGreaterThan(0, $corrupted->rowCount());
            app('cache.store')->flush();
            $this->expectException(ValidationException::class);
            $settings->resolve($definition->key);
        });
    }

    public function test_settings_scope_ids_cannot_cross_school_boundary(): void
    {
        $definition = $this->settingsFixture();
        $classB = $this->tenant()->runFor(new TenantKey('school', $this->schoolB), fn () => SchoolRecord::query()->create(['school_id' => $this->schoolB]));
        $this->tenant()->runFor(new TenantKey('school', $this->schoolA), function () use ($definition, $classB): void {
            $this->expectException(LogicException::class);
            app(SettingsPort::class)->resolve(key: $definition->key, scopeIds: ['class' => $classB->id]);
        });
    }

    public function test_real_commit_invalidates_cache_but_rollback_keeps_committed_value(): void
    {
        $definition = $this->settingsFixture();
        $settings = app(SettingsPort::class);
        $this->tenant()->runFor(new TenantKey('school', $this->schoolA), function () use ($settings, $definition): void {
            $settings->put(key: $definition->key, level: 'school', scopeId: $this->schoolA, value: 'request');
            $this->assertSame('request', $settings->resolve($definition->key));
            DB::beginTransaction();
            $settings->put(key: $definition->key, level: 'school', scopeId: $this->schoolA, value: 'off');
            $this->assertSame('off', $settings->resolve($definition->key));
            DB::rollBack();
            $this->assertSame('request', $settings->resolve($definition->key));
            DB::beginTransaction();
            $settings->put(key: $definition->key, level: 'school', scopeId: $this->schoolA, value: 'off');
            DB::commit();
            $this->assertSame('off', $settings->resolve($definition->key));
            $this->assertSame('off', $settings->resolve($definition->key));
        });
        $this->tenant()->runFor(new TenantKey('school', $this->schoolB), fn () => $this->assertSame('auto', $settings->resolve($definition->key)));
    }

    public function test_cache_key_includes_full_scope_chain_and_ttl_is_finite(): void
    {
        $keys = new SettingsCacheKey;
        $scope = $keys->scope(key: 'fixture', level: 'class', scopeId: 'same-class');
        $this->assertNotSame($keys->value(scopeKey: $scope, scopeIds: ['school' => $this->schoolA], generation: '0'), $keys->value(scopeKey: $scope, scopeIds: ['school' => $this->schoolB], generation: '0'));
        $this->assertSame(60, SettingsCacheKey::TTL);
    }

    private function registerMachine(?callable $action = null): StateMachinePort
    {
        $machine = app(StateMachinePort::class);
        $machine->register(subjectType: 'fixture', modelClass: SchoolRecord::class, edges: [new NamedTransition(
            name: 'fixture.approve', from: ['draft'], to: 'approved',
            guard: fn (array $subject, array $payload): bool => $subject['name'] !== 'invalid',
            policy: fn (?string $actor, array $subject): bool => $actor !== null,
            action: $action === null ? fn (array $subject, array $payload) => null : \Closure::fromCallable($action),
        )]);

        return $machine;
    }

    public function test_fsm_named_edge_orders_guard_policy_action_and_audits(): void
    {
        $called = false;
        $machine = $this->registerMachine(action: function () use (&$called): void {
            $called = true;
        });
        $this->tenant()->runFor(new TenantKey('school', $this->schoolA), function () use ($machine, &$called): void {
            $subject = SchoolRecord::query()->create(['school_id' => $this->schoolA]);
            $actor = $this->actor;
            $this->assertSame('approved', $machine->fire(edge: 'fixture.approve', subjectType: 'fixture', subjectId: $subject->id, actorId: $actor));
            $this->assertTrue($called);
            $this->assertSame('approved', $subject->fresh()->status);
            $this->assertSame('fixture.approve', AuditLog::query()->firstOrFail()->action);
            $this->expectException(LogicException::class);
            $machine->fire(edge: 'fixture.approve', subjectType: 'fixture', subjectId: $subject->id, actorId: $actor);
        });
    }

    public function test_fsm_guard_and_policy_reject_without_side_effects(): void
    {
        $called = false;
        $machine = $this->registerMachine(action: function () use (&$called): void {
            $called = true;
        });
        $this->tenant()->runFor(new TenantKey('school', $this->schoolA), function () use ($machine, &$called): void {
            foreach ([['name' => 'invalid', 'actor' => (string) Str::uuid7()], ['name' => 'valid', 'actor' => null]] as $case) {
                $subject = SchoolRecord::query()->create(['school_id' => $this->schoolA, 'name' => $case['name']]);
                try {
                    $machine->fire(edge: 'fixture.approve', subjectType: 'fixture', subjectId: $subject->id, actorId: $case['actor']);
                    $this->fail('FSM rejection missing');
                } catch (LogicException) {
                    $this->assertSame('draft', $subject->fresh()->status);
                }
            }
            $this->assertFalse($called);
            $this->assertSame(1, AuditLog::query()->where('action', 'fixture.approve.denied')->count());
        });
    }

    public function test_fsm_action_failure_rolls_back_all_database_changes(): void
    {
        $machine = $this->registerMachine(action: function (array $subject): void {
            SchoolRecord::query()->whereKey($subject['id'])->update(['name' => 'changed']);
            throw new LogicException('action failed');
        });
        $this->tenant()->runFor(new TenantKey('school', $this->schoolA), function () use ($machine): void {
            $subject = SchoolRecord::query()->create(['school_id' => $this->schoolA]);
            try {
                $machine->fire(edge: 'fixture.approve', subjectType: 'fixture', subjectId: $subject->id, actorId: $this->actor);
                $this->fail('action failure missing');
            } catch (LogicException) {
                $this->assertSame('fixture', $subject->fresh()->name);
                $this->assertSame('draft', $subject->fresh()->status);
                $this->assertSame(0, AuditLog::query()->count());
            }
        });
    }

    public function test_direct_status_update_is_rejected_even_with_a_tenant_predicate(): void
    {
        $this->registerMachine();
        $this->tenant()->runFor(new TenantKey('school', $this->schoolA), function (): void {
            $subject = SchoolRecord::query()->create(['school_id' => $this->schoolA]);
            $this->expectException(LogicException::class);
            SchoolRecord::query()->whereKey($subject->id)->update(['status' => 'approved']);
        });
    }

    public function test_audit_partition_key_disambiguates_duplicate_ids_and_blocks_instance_writes(): void
    {
        $month = new DateTimeImmutable('first day of this month 12:00:00', new DateTimeZone('UTC'));
        $audit = app(AuditPort::class);
        $this->tenant()->runFor(TenantKey::platform(), function () use ($audit, $month): void {
            $first = $audit->write(new AuditRecord(action: 'fixture.first', createdAt: $month));
            DB::selectOne(query: "SELECT setval(pg_get_serial_sequence('audit_log', 'id'), ?, false)", bindings: [$first->id]);
            $second = $audit->write(new AuditRecord(action: 'fixture.second', createdAt: $month->modify('+1 month')));
            $this->assertSame($first->id, $second->id);
            $this->assertSame('fixture.first', $audit->find($first)->action);
            $this->assertSame('fixture.second', $audit->find($second)->action);
            $row = AuditLog::query()->where('id', $first->id)->where('created_at', $first->createdAt->format('Y-m-d H:i:s.uP'))->firstOrFail();
            foreach ([fn () => $row->update(['action' => 'forbidden']), fn () => $row->delete(), fn () => $row->save(), fn () => AuditLog::query()->find($row->id), fn () => $row->getQueueableId()] as $write) {
                try {
                    $write();
                    $this->fail('forbidden partition addressing accepted');
                } catch (LogicException) {
                    $this->assertTrue(true);
                }
            }
            $this->assertSame('fixture.second', $audit->find($second)->action);
        });
    }

    public function test_sensitive_read_logs_before_returning_pii(): void
    {
        $this->tenant()->runFor(new TenantKey('school', $this->schoolA), function (): void {
            $actor = $this->actor;
            $result = app(AuditPort::class)->sensitiveRead(record: new AuditRecord(action: 'fixture.read', actorId: $actor, actorRole: 'teacher', panel: 'school', schoolId: $this->schoolA, accessKind: 'read', objectType: 'fixture_sensitive'), read: function (): string {
                $this->assertSame(1, AuditLog::query()->where('access_kind', 'read')->count());

                return 'sensitive';
            });
            $this->assertSame('sensitive', $result);
        });
        $this->tenant()->runFor(new TenantKey('school', $this->schoolB), fn () => $this->assertSame(0, AuditLog::query()->count()));
    }

    public function test_joined_school_alias_requires_its_own_tenant_predicate(): void
    {
        foreach ([$this->schoolA, $this->schoolB] as $school) {
            $this->tenant()->runFor(new TenantKey('school', $school), fn () => SchoolRecord::query()->create(['school_id' => $school]));
        }
        $this->tenant()->runFor(new TenantKey('school', $this->schoolA), function (): void {
            $this->expectException(LogicException::class);
            SchoolRecord::query()->join('fixture_school_records as other', 'other.name', '=', 'fixture_school_records.name')->pluck('other.school_id');
        });
    }

    public function test_aliased_status_update_is_rejected(): void
    {
        $this->registerMachine();
        $this->tenant()->runFor(new TenantKey('school', $this->schoolA), function (): void {
            $this->expectException(LogicException::class);
            DB::update('UPDATE fixture_school_records AS subject SET status = ? WHERE subject.school_id = ?', ['approved', $this->schoolA]);
        });
    }

    public function test_settings_bulk_write_is_rejected_without_context(): void
    {
        $this->expectException(LogicException::class);
        SetValue::query()->where('scope_id', $this->schoolB)->update(['value' => '"off"']);
    }

    public function test_privileged_settings_fail_closed_without_actor_policy(): void
    {
        $definition = $this->settingsFixture(constraints: ['editable_by' => ['platform_admin']]);
        $definition->update(['category' => 'privacy']);
        $this->tenant()->runFor(new TenantKey('school', $this->schoolA), function () use ($definition): void {
            $this->expectException(LogicException::class);
            app(SettingsPort::class)->put(key: $definition->key, level: 'school', scopeId: $this->schoolA, value: 'off');
        });
    }

    public function test_sensitive_read_rejects_rollbackable_audit_before_callback(): void
    {
        $called = false;
        $this->tenant()->runFor(new TenantKey('school', $this->schoolA), function () use (&$called): void {
            DB::beginTransaction();
            try {
                app(AuditPort::class)->sensitiveRead(record: new AuditRecord(action: 'fixture.read', actorId: $this->actor, actorRole: 'teacher', panel: 'school', schoolId: $this->schoolA, accessKind: 'read', objectType: 'fixture_sensitive'), read: function () use (&$called): void {
                    $called = true;
                });
                $this->fail('Rollbackable audit accepted');
            } catch (LogicException) {
                $this->assertFalse($called);
            } finally {
                DB::rollBack();
            }
            $this->assertSame(0, AuditLog::query()->count());
        });
    }

    public function test_cache_outage_falls_back_to_database_and_stale_value_expires(): void
    {
        $store = new class extends ArrayStore
        {
            public bool $failReads = false;

            public bool $failWrites = false;

            public function get($key)
            {
                if ($this->failReads) {
                    throw new LogicException('cache down');
                }

                return parent::get($key);
            }

            public function put($key, $value, $seconds)
            {
                if ($this->failWrites) {
                    throw new LogicException('cache down');
                }

                return parent::put($key, $value, $seconds);
            }
        };
        app()->instance(\Illuminate\Contracts\Cache\Repository::class, new Repository($store));
        $definition = $this->settingsFixture();
        $settings = app(SettingsPort::class);
        $this->tenant()->runFor(new TenantKey('school', $this->schoolA), function () use ($definition, $settings, $store): void {
            $settings->put(key: $definition->key, level: 'school', scopeId: $this->schoolA, value: 'request');
            $this->assertSame('request', $settings->resolve($definition->key));
            $store->failWrites = true;
            $settings->put(key: $definition->key, level: 'school', scopeId: $this->schoolA, value: 'off');
            $this->assertSame('request', $settings->resolve($definition->key));
            $this->travel(61)->seconds();
            $this->assertSame('off', $settings->resolve($definition->key));
            $store->failReads = true;
            $this->assertSame('off', $settings->resolve($definition->key));
            $this->travelBack();
        });
    }

    public function test_platform_models_factories_and_registry_round_trip(): void
    {
        $active = SetScopeLevel::query()->where('is_active', true)->pluck('key')->all();
        $this->assertContains('platform', $active);
        $this->assertSame(11, SetScopeLevel::query()->count());
        $this->assertContains('ministry', $active);
        $this->assertContains('club', $active);
        $this->tenant()->runFor(TenantKey::platform(), function (): void {
            $value = SetValue::factory()->create();
            $this->assertSame(['enabled' => false], SetValue::query()->findOrFail($value->id)->value);
            $row = AuditLog::factory()->create();
            $this->assertSame(['fixture' => true], AuditLog::query()->where('id', $row->id)->firstOrFail()->payload);
            $this->assertSame('platform', SetScopeLevel::query()->where('key', 'platform')->firstOrFail()->owner_module);
        });
    }
}
