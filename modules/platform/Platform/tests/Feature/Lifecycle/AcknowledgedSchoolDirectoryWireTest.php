<?php

declare(strict_types=1);

namespace Platform\Tests\Feature\Lifecycle;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Server\CredentialStore;
use Edufy\Wire\Server\WireKernel;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Platform\Application\Erasure\SubmitErasureRequest;
use Platform\Application\Lifecycle\LifecycleCoordinator;
use Platform\Contracts\LifecycleSchoolDirectory;
use Platform\Domain\Models\LifecycleCommand;
use Platform\Infrastructure\Lifecycle\LocalLifecycleSchoolDirectory;

final class AcknowledgedSchoolDirectoryWireTest extends ServiceTestCase
{
    use CommittedDatabase;

    private const BEARER = 'acknowledged-school-directory-test-secret';

    private const OPERATION = 'platform.lifecycle_school_directory.read';

    protected function connectionsToTransact(): array
    {
        return [];
    }

    protected function setUp(): void
    {
        parent::setUp();
        config(['platform.wire.credentials' => [[
            'caller' => 'notifications', 'sha256' => hash('sha256', self::BEARER),
            'operations' => [self::OPERATION], 'testing' => true,
        ]], 'platform.wire.lifecycle_school_directory_machine_grants' => ['notifications' => ['school']],
            'platform.wire.tenant_directory_machine_grants' => [],
            'platform.wire.tenant_owners' => []]);
    }

    public function test_pages_complete_ack_preserving_order_duplicates_and_request_local_version(): void
    {
        $a = (string) Str::uuid();
        $b = (string) Str::uuid();
        $ack = $this->acknowledge([$b, $a, $b]);
        $seen = [];
        $offset = 0;
        foreach ([$b, $a, $b] as $index => $id) {
            $page = $this->wire([
                'acknowledgement_id' => $index === 0 ? null : strtoupper($ack), 'offset' => $offset, 'limit' => 1,
            ])->assertOk()->assertJsonPath('data.result', [
                'acknowledgement_id' => $ack, 'version' => 1, 'total' => 3,
                'school_ids' => [$id], 'next_offset' => $index === 2 ? null : $index + 1,
            ])->json('data.result');
            $seen = [...$seen, ...$page['school_ids']];
            $offset = $page['next_offset'];
        }
        $this->assertNull($offset);
        $this->assertSame([$b, $a, $b], $seen);
        $this->assertInstanceOf(LocalLifecycleSchoolDirectory::class, app(LifecycleSchoolDirectory::class));
        $this->assertSame($seen, iterator_to_array(app(LifecycleSchoolDirectory::class)->schoolIds()));
    }

    public function test_maximum_page_size_keeps_the_tail_and_total(): void
    {
        $id = (string) Str::uuid();
        $ack = $this->acknowledge(array_fill(0, 1001, $id));
        $first = $this->wire(['acknowledgement_id' => null, 'offset' => 0, 'limit' => 1000])->assertOk();
        $first->assertJsonCount(1000, 'data.result.school_ids')->assertJsonPath('data.result.total', 1001)
            ->assertJsonPath('data.result.next_offset', 1000);
        $this->wire(['acknowledgement_id' => $ack, 'offset' => 1000, 'limit' => 1000])->assertOk()
            ->assertJsonPath('data.result.school_ids', [$id])->assertJsonPath('data.result.next_offset', null)
            ->assertJsonPath('data.result.total', 1001);
    }

    public function test_missing_empty_and_noncurrent_ack_never_become_successful_empty_lists(): void
    {
        $this->wire()->assertStatus(503)->assertJsonPath('code', 'unavailable')->assertJsonMissingPath('data.result');
        $this->acknowledge([]);
        $this->wire()->assertStatus(503)->assertJsonPath('code', 'unavailable');
        $ack = $this->acknowledge([(string) Str::uuid()]);
        DB::table('lifecycle_directory_entries')->where('id', $ack)->update(['current' => false]);
        $this->wire()->assertStatus(503)->assertJsonPath('code', 'unavailable');
    }

    public function test_same_version_replacement_invalidates_continuation_including_when_ids_match(): void
    {
        $ids = [(string) Str::uuid(), (string) Str::uuid()];
        $old = $this->acknowledge($ids);
        $this->wire()->assertOk()->assertJsonPath('data.result.next_offset', 1);
        $new = $this->acknowledge($ids);
        $this->assertNotSame($old, $new);
        $this->wire(['acknowledgement_id' => $old, 'offset' => 1, 'limit' => 1])
            ->assertStatus(503)->assertJsonPath('code', 'unavailable')->assertJsonMissingPath('data.result');
        $this->wire()->assertOk()->assertJsonPath('data.result.acknowledgement_id', $new)
            ->assertJsonPath('data.result.version', 1);
    }

    public function test_malformed_tail_is_rejected_before_exposing_the_first_page(): void
    {
        $id = (string) Str::uuid();
        $ack = $this->acknowledge([$id]);
        foreach ([[$id, null], [$id, ''], [$id, 42], ['school' => $id], 'invalid', null, []] as $ids) {
            DB::table('lifecycle_directory_entries')->where('id', $ack)->update([
                'entry_ids' => json_encode($ids, JSON_THROW_ON_ERROR),
            ]);
            $this->wire()->assertStatus(503)->assertJsonPath('code', 'unavailable')->assertJsonMissingPath('data.result');
        }
    }

    public function test_ambiguous_current_ack_is_unavailable(): void
    {
        $this->acknowledge([(string) Str::uuid()]);
        $this->acknowledge([(string) Str::uuid()]);
        DB::table('lifecycle_directory_entries')->update(['current' => true]);
        $this->wire()->assertStatus(503)->assertJsonPath('code', 'unavailable');
        $this->expectException(CapabilityUnavailable::class);
        iterator_to_array(app(LifecycleSchoolDirectory::class)->schoolIds());
    }

    public function test_prepared_consumers_need_only_their_explicit_ack_grant(): void
    {
        $school = (string) Str::uuid();
        $this->acknowledge([$school]);
        foreach (['notifications', 'school'] as $caller) {
            config(['platform.wire.credentials.0.caller' => $caller,
                'platform.wire.lifecycle_school_directory_machine_grants' => [$caller => ['school']]]);
            $this->wire()->assertOk()->assertJsonPath('data.result.school_ids', [$school]);
        }
        $this->assertSame([], config('platform.wire.tenant_directory_machine_grants'));
        $this->assertSame([], config('platform.wire.tenant_owners'));
    }

    public function test_missing_or_unknown_bearer_is_unauthorized(): void
    {
        $this->wire(bearer: null)->assertUnauthorized();
        $this->wire(bearer: 'unknown-acknowledged-school-directory-secret')->assertUnauthorized();
    }

    public function test_ack_grant_does_not_replace_operation_permission(): void
    {
        config(['platform.wire.credentials.0.operations' => ['platform.tenants.read']]);
        $this->wire()->assertForbidden();
    }

    public function test_missing_foreign_or_malformed_ack_grants_are_forbidden(): void
    {
        foreach ([[], ['school' => ['school']], ['notifications' => ['ministry']],
            ['notifications' => 'school'], ['notifications' => true],
            ['notifications' => ['school' => true]], ['notifications' => ['*']], ['*' => ['school']]] as $grants) {
            config(['platform.wire.lifecycle_school_directory_machine_grants' => $grants]);
            $this->wire()->assertForbidden();
        }
    }

    public function test_live_inventory_grants_do_not_authorize_ack_reads(): void
    {
        config(['platform.wire.lifecycle_school_directory_machine_grants' => [],
            'platform.wire.tenant_directory_machine_grants' => ['notifications' => ['school']]]);
        $this->wire()->assertForbidden();
    }

    public function test_ack_grants_do_not_authorize_live_inventory(): void
    {
        config(['platform.wire.credentials.0.operations' => [self::OPERATION, 'platform.tenants.read']]);
        $this->wire(['scope_type' => 'school', 'after_id' => null, 'limit' => 1],
            scope: ['purpose' => 'tenants.read'], path: '/internal/v1/tenants/read')->assertForbidden();
    }

    public function test_wrong_scope_or_actor_is_forbidden(): void
    {
        foreach ([['type' => 'school', 'id' => (string) Str::uuid()], ['owner' => 'school'],
            ['id' => (string) Str::uuid()], ['purpose' => 'tenants.read']] as $scope) {
            $this->wire(scope: $scope)->assertForbidden();
        }
        $this->wire(actor: 'opaque-actor-credential')->assertForbidden();
    }

    public function test_schema_refuses_unbounded_invalid_and_unpinned_page_requests(): void
    {
        foreach ([0, -1, 1001, 1.5] as $limit) {
            $this->wire(['acknowledgement_id' => null, 'offset' => 0, 'limit' => $limit])->assertUnprocessable();
        }
        foreach ([-1, 1.5, 2147483648] as $offset) {
            $this->wire(['acknowledgement_id' => (string) Str::uuid(), 'offset' => $offset, 'limit' => 1])->assertUnprocessable();
        }
        $this->wire(['acknowledgement_id' => null, 'offset' => 1, 'limit' => 1])->assertUnprocessable();
        $this->wire(['acknowledgement_id' => 'invalid', 'offset' => 0, 'limit' => 1])->assertUnprocessable();
        $this->wire(['offset' => 0, 'limit' => 1])->assertUnprocessable();
        $this->wire(['acknowledgement_id' => null, 'offset' => 0, 'limit' => 1, 'scope_type' => 'school'])->assertUnprocessable();
    }

    public function test_out_of_range_or_unknown_ack_cursor_never_returns_empty_success(): void
    {
        $ack = $this->acknowledge([(string) Str::uuid()]);
        foreach ([1, 2] as $offset) {
            $this->wire(['acknowledgement_id' => $ack, 'offset' => $offset, 'limit' => 1])
                ->assertStatus(503)->assertJsonPath('code', 'unavailable');
        }
        $this->wire(['acknowledgement_id' => (string) Str::uuid(), 'offset' => 0, 'limit' => 1])
            ->assertStatus(503)->assertJsonPath('code', 'unavailable');
    }

    public function test_environment_hashes_wire_all_consumers_with_only_ack_read_authority(): void
    {
        $repository = Env::getRepository();
        $callers = ['ai', 'school', 'government', 'notifications', 'community'];
        foreach ($callers as $caller) {
            $name = 'PLATFORM_'.strtoupper($caller).'_ACK_DIRECTORY_CREDENTIAL_SHA256';
            $saved = $repository->get($name);
            $this->beforeApplicationDestroyed(static function () use ($repository, $name, $saved): void {
                $saved === null ? $repository->clear($name) : $repository->set($name, $saved);
            });
            $repository->clear($name);
        }
        $configuration = require dirname(__DIR__, 3).'/config/wire.php';
        $this->assertSame([], $configuration['credentials']);
        $this->assertSame([], $configuration['lifecycle_school_directory_machine_grants']);
        foreach ($callers as $caller) {
            $repository->set('PLATFORM_'.strtoupper($caller).'_ACK_DIRECTORY_CREDENTIAL_SHA256', hash('sha256', str_repeat($caller, 16)));
        }
        $configuration = require dirname(__DIR__, 3).'/config/wire.php';
        config(['platform.wire.credentials' => $configuration['credentials'],
            'platform.wire.lifecycle_school_directory_machine_grants' => $configuration['lifecycle_school_directory_machine_grants']]);
        $id = (string) Str::uuid();
        $this->acknowledge([$id]);
        foreach ($callers as $caller) {
            $this->wire(bearer: str_repeat($caller, 16))->assertOk()->assertJsonPath('data.result.school_ids', [$id]);
            $this->wire(['scope_type' => 'school', 'after_id' => null, 'limit' => 1],
                scope: ['purpose' => 'tenants.read'], bearer: str_repeat($caller, 16), path: '/internal/v1/tenants/read')->assertForbidden();
        }
        $repository->set('PLATFORM_AI_ACK_DIRECTORY_CREDENTIAL_SHA256', 'invalid');
        $configuration = require dirname(__DIR__, 3).'/config/wire.php';
        $this->assertArrayNotHasKey('ai', $configuration['lifecycle_school_directory_machine_grants']);
        $this->assertCount(4, $configuration['credentials']);
        $this->wire(path: '/internal/v1/lifecycle-school-directory/school-ids')->assertNotFound();
    }

    public function test_oversized_owner_ack_is_unavailable_before_exposing_any_school(): void
    {
        $ack = $this->acknowledge([(string) Str::uuid()]);
        DB::table('lifecycle_directory_entries')->where('id', $ack)->update([
            'entry_ids' => json_encode(array_fill(0, 100001, (string) Str::uuid()), JSON_THROW_ON_ERROR),
        ]);
        $this->wire()->assertStatus(503)->assertJsonMissingPath('data.result');
    }

    private function acknowledge(array $ids): string
    {
        app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($ids): void {
            $request = app(SubmitErasureRequest::class)->execute(subjectUserId: (string) Str::uuid(), requestedBy: (string) Str::uuid());
            $command = LifecycleCommand::query()->where('request_id', $request->id)->where('owner', 'school')->sole();
            app(LifecycleCoordinator::class)->acknowledge(owner: 'school', commandId: $command->id, version: 1, disposition: 'retained', entryIds: $ids);
        });

        return DB::table('lifecycle_directory_entries')->where('current', true)->value('id');
    }

    private function wire(?array $payload = null, array $scope = [], ?string $actor = null, ?string $bearer = self::BEARER,
        string $path = '/internal/v1/lifecycle-school-directory/read'): TestResponse
    {
        app()->forgetInstance(WireKernel::class);
        app()->forgetInstance(CredentialStore::class);
        foreach (app('router')->getRoutes() as $route) {
            $route->flushController();
        }
        $body = [
            'operation_id' => (string) Str::uuid(), 'correlation_id' => (string) Str::uuid(), 'causation_id' => null,
            'actor_credential' => $actor, 'reason' => null,
            'scope' => array_replace(['type' => 'platform', 'owner' => 'platform', 'id' => null, 'purpose' => 'lifecycle_school_directory.read'], $scope),
            'payload' => $payload ?? ['acknowledgement_id' => null, 'offset' => 0, 'limit' => 1],
        ];
        $client = $bearer === null ? $this->flushHeaders() : $this->withToken($bearer);

        return $client->postJson($path, $body);
    }
}
