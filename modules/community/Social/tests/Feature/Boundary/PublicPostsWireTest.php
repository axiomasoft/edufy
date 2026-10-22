<?php

declare(strict_types=1);

namespace Social\Tests\Feature\Boundary;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Server\HandlerRegistry;
use Edufy\Wire\Server\WireKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Social\Contracts\NewsFeed;
use Social\Contracts\SocialPort;
use Social\Domain\Enums\PostMetaKind;
use Social\Domain\Models\PostMeta;
use Social\Infrastructure\Drivers\FakeSocialDriver;
use Social\Infrastructure\PostMetaNewsFeed;
use Social\SocialServiceProvider;

/** community.public_posts.read: real community HTTP/SQL producer, named development Social driver fixture. */
final class PublicPostsWireTest extends ServiceTestCase
{
    private const string BEARER = 'community-public-posts-test-bearer-0001';

    private const string VIEWER = '00000000-0000-4000-8000-000000000000';

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate:fresh')->assertSuccessful();
        OwnerRuntimeFixture::connect();
        config()->set('social.driver', 'fake');
        config()->set('community.wire.credentials', [[
            'caller' => 'public', 'sha256' => hash('sha256', self::BEARER), 'testing' => true,
            'operations' => ['community.public_posts.read'],
        ]]);
        app()->forgetInstance(WireKernel::class);
    }

    protected function tearDown(): void
    {
        try {
            if ($this->app !== null) {
                app(TenantContext::class)->clear();
                OwnerRuntimeFixture::restore();
            }
        } finally {
            parent::tearDown();
        }
    }

    public function test_reads_only_tenant_owned_public_published_posts_through_the_live_social_port(): void
    {
        $previousTenant = TenantKey::platform();
        app(TenantContext::class)->runFor($previousTenant, function () use ($previousTenant): void {
            $school = (string) Str::uuid7();
            $this->seedPost('public-post', $school);
            $this->seedPost('private-post', $school, privacy: 'group');
            $this->seedPost('hidden-post', $school, status: 'hidden');
            $this->seedPost('pending-post', $school, status: 'pending');
            $this->seedPost('foreign-post', (string) Str::uuid7());
            $this->seedPost('platform-post', null);
            $refs = ['public-post', 'private-post', 'hidden-post', 'pending-post', 'foreign-post', 'platform-post', 'missing-post'];
            $snapshot = fn (): array => app(TenantContext::class)->runFor(
                new TenantKey('school', $school),
                fn (): array => PostMeta::query()->where('school_id', $school)->orderBy('id')->get()->toArray(),
            );
            $before = $snapshot();

            $response = $this->read($this->payload($school, $refs, self::VIEWER), $school);

            $response->assertOk()->assertJsonPath('data.result', [
                'refs' => ['public-post'],
                'posts' => [['ref' => 'public-post', 'body' => 'Body public-post', 'status' => 'published']],
            ]);
            $this->assertSame('community_runtime', DB::selectOne('SELECT session_user AS login')->login);
            $expected = app(TenantContext::class)->runFor(new TenantKey('school', $school), fn (): array => app(SocialPort::class)->hydrate(
                app(SocialPort::class)->publicPostRefs(['public-post', 'private-post', 'hidden-post', 'pending-post']), self::VIEWER,
            ));
            $this->assertSame($expected, $response->json('data.result.posts'));
            $this->assertSame($before, $snapshot());
            $this->assertSame(0, app(FakeSocialDriver::class)->publishCallCount);
            $this->assertTrue(app(TenantContext::class)->isPlatform());
            $this->assertSame($previousTenant, app(TenantContext::class)->key());
        });
    }

    public function test_reads_school_news_newest_first_and_excludes_other_kinds_and_tenants(): void
    {
        $this->assertInstanceOf(PostMetaNewsFeed::class, app(NewsFeed::class));
        $school = (string) Str::uuid7();
        $this->seedPost('older-news', $school, kind: PostMetaKind::News, createdAt: '2026-10-01 10:00:00+00');
        $this->seedPost('newer-news', $school, kind: PostMetaKind::News, createdAt: '2026-10-02 10:00:00+00');
        $this->seedPost('ordinary-post', $school);
        $this->seedPost('private-news', $school, kind: PostMetaKind::News, privacy: 'group');
        $this->seedPost('hidden-news', $school, kind: PostMetaKind::News, status: 'hidden');
        $this->seedPost('foreign-news', (string) Str::uuid7(), kind: PostMetaKind::News);
        $this->seedPost('platform-news', null, kind: PostMetaKind::News);

        $this->read($this->payload($school), $school)->assertOk()->assertJsonPath('data.result', [
            'refs' => ['newer-news', 'older-news'], 'posts' => [],
        ]);
        $this->read($this->payload($school, viewer: self::VIEWER), $school)->assertOk()->assertJsonPath('data.result.posts', [
            ['ref' => 'newer-news', 'body' => 'Body newer-news', 'status' => 'published'],
            ['ref' => 'older-news', 'body' => 'Body older-news', 'status' => 'published'],
        ]);
    }

    public function test_bounds_news_selection_and_explicit_batches_at_200(): void
    {
        $school = (string) Str::uuid7();
        $refs = [];
        foreach (range(1, 201) as $number) {
            $ref = 'news-'.str_pad((string) $number, 3, '0', STR_PAD_LEFT);
            $refs[] = $ref;
            $this->seedPost($ref, $school, kind: PostMetaKind::News, createdAt: gmdate('Y-m-d H:i:s', 1790848800 + $number));
        }
        $expected = array_slice(array_reverse($refs), 0, 200);
        $this->read($this->payload($school), $school)->assertOk()->assertJsonPath('data.result.refs', $expected);
        $this->read($this->payload($school, array_slice($refs, 0, 200)), $school)->assertOk()
            ->assertJsonPath('data.result.refs', array_slice($refs, 0, 200));
        $this->read($this->payload($school, $refs), $school)->assertStatus(422)->assertJsonPath('code', 'invalid');
    }

    public function test_platform_requests_only_read_platform_posts(): void
    {
        $school = (string) Str::uuid7();
        $this->seedPost('school-post', $school);
        $this->seedPost('platform-post', null);

        $this->read($this->payload(null, ['school-post', 'platform-post'], self::VIEWER), null)->assertOk()
            ->assertJsonPath('data.result', [
                'refs' => ['platform-post'],
                'posts' => [['ref' => 'platform-post', 'body' => 'Body platform-post', 'status' => 'published']],
            ]);
        $this->read($this->payload(null), null)->assertOk()->assertJsonPath('data.result', ['refs' => [], 'posts' => []]);
    }

    public function test_rechecks_publication_and_keeps_input_order_for_explicit_refs(): void
    {
        $school = (string) Str::uuid7();
        $this->seedPost('first-post', $school);
        $this->seedPost('second-post', $school);
        $payload = $this->payload($school, ['second-post', 'first-post'], self::VIEWER);
        $this->read($payload, $school)->assertOk()->assertJsonPath('data.result.refs', ['second-post', 'first-post']);

        app(FakeSocialDriver::class)->posts['second-post']['status'] = 'hidden';
        $this->read($payload, $school)->assertOk()->assertJsonPath('data.result.refs', ['first-post'])
            ->assertJsonPath('data.result.posts', [['ref' => 'first-post', 'body' => 'Body first-post', 'status' => 'published']]);

        app(FakeSocialDriver::class)->posts['first-post']['privacy'] = ['scope' => 'group'];
        $this->read($payload, $school)->assertOk()->assertJsonPath('data.result', ['refs' => [], 'posts' => []]);
    }

    public function test_refuses_foreign_or_inconsistent_scope_before_reading(): void
    {
        $school = (string) Str::uuid7();
        $other = (string) Str::uuid7();
        $payload = $this->payload($school, ['foreign-post']);

        $this->read($payload, $other)->assertForbidden()->assertJsonPath('code', 'forbidden');
        $this->read($payload, null)->assertForbidden();
        $this->read($this->payload(null), $school)->assertForbidden();
        $this->read($payload, $school, scope: ['owner' => 'school'])->assertForbidden();
        $this->read($payload, $school, scope: ['type' => 'person'])->assertForbidden();
        $this->read($payload, $school, scope: ['purpose' => 'social_port.hydrate'])->assertForbidden();
        $this->read($this->payload(null), null, scope: ['type' => 'school'])->assertForbidden();
        $this->read($this->payload(null), null, scope: ['id' => $school])->assertForbidden();
    }

    public function test_rejects_malformed_and_unexpected_payload_values(): void
    {
        $school = (string) Str::uuid7();
        $valid = $this->payload($school);
        $invalid = [
            [],
            array_diff_key($valid, ['school_id' => true]),
            array_diff_key($valid, ['post_refs' => true]),
            array_diff_key($valid, ['viewer_id' => true]),
            array_replace($valid, ['school_id' => 'not-a-uuid']),
            array_replace($valid, ['viewer_id' => 'not-a-uuid']),
            array_replace($valid, ['post_refs' => 'not-an-array']),
            array_replace($valid, ['post_refs' => [42]]),
            array_replace($valid, ['post_refs' => ['']]),
            array_replace($valid, ['post_refs' => [str_repeat('r', 41)]]),
            array_replace($valid, ['post_refs' => ['ref' => 'object-not-list']]),
            $valid + ['unapproved_field' => true],
        ];
        foreach ($invalid as $payload) {
            $this->read($payload, $school)->assertStatus(422)->assertJsonPath('code', 'invalid');
        }
    }

    public function test_no_bearer_or_unknown_bearer_is_401(): void
    {
        $school = (string) Str::uuid7();
        $this->read($this->payload($school), $school, bearer: null)->assertUnauthorized()->assertJsonPath('code', 'unauthenticated');
        $this->read($this->payload($school), $school, bearer: str_repeat('x', 40))->assertUnauthorized();
    }

    public function test_signed_bearer_without_the_operation_grant_is_403(): void
    {
        $school = (string) Str::uuid7();
        config()->set('community.wire.credentials.0.operations', []);
        $this->read($this->payload($school), $school)->assertForbidden()->assertJsonPath('code', 'forbidden');
    }

    public function test_unconfigured_driver_is_unavailable_and_restores_the_previous_tenant(): void
    {
        $previousTenant = TenantKey::platform();
        app(TenantContext::class)->runFor($previousTenant, function () use ($previousTenant): void {
            $school = (string) Str::uuid7();
            $previous = (string) Str::uuid7();
            $this->seedPost('public-post', $school);
            config()->set('social.driver', '');

            app(TenantContext::class)->runFor(new TenantKey('school', $previous), function () use ($school, $previous): void {
                $this->read($this->payload($school, ['public-post'], self::VIEWER), $school)->assertStatus(503)
                    ->assertJsonPath('code', 'unavailable')->assertJsonPath('outcome', 'not_applied')->assertJsonMissingPath('data');
                $this->assertSame($previous, app(TenantContext::class)->key()->storedId());
            });
            $this->assertTrue(app(TenantContext::class)->isPlatform());
            $this->assertSame($previousTenant, app(TenantContext::class)->key());
        });
    }

    public function test_production_still_refuses_the_fake_social_driver(): void
    {
        $school = (string) Str::uuid7();
        $this->seedPost('public-post', $school);
        app()->instance('env', 'production');
        config()->set('community.wire.credentials.0.testing', false);

        $this->read($this->payload($school, ['public-post'], self::VIEWER), $school)->assertStatus(503)
            ->assertJsonPath('code', 'unavailable')->assertJsonMissingPath('data');
    }

    public function test_refs_only_and_empty_reads_preserve_the_unavailable_driver_policy(): void
    {
        $previousTenant = TenantKey::platform();
        app(TenantContext::class)->runFor($previousTenant, function () use ($previousTenant): void {
            $school = (string) Str::uuid7();
            $this->seedPost('public-post', $school);
            foreach (['', 'unregistered'] as $driver) {
                config()->set('social.driver', $driver);
                $this->read($this->payload($school, ['public-post']), $school)->assertStatus(503)
                    ->assertJsonPath('code', 'unavailable')->assertJsonPath('outcome', 'not_applied')->assertJsonMissingPath('data');
                $this->assertSame($previousTenant, app(TenantContext::class)->key());
                $this->read($this->payload(null), null)->assertStatus(503)
                    ->assertJsonPath('code', 'unavailable')->assertJsonPath('outcome', 'not_applied')->assertJsonMissingPath('data');
                $this->assertTrue(app(TenantContext::class)->isPlatform());
                $this->assertSame($previousTenant, app(TenantContext::class)->key());
            }
        });
    }

    public function test_uses_the_shared_community_handler_registry_and_declared_route(): void
    {
        $handlers = app(SocialServiceProvider::WIRE_HANDLERS);
        $this->assertInstanceOf(HandlerRegistry::class, $handlers);
        $this->assertNotNull($handlers->handler('community.public_posts.read'));
        $this->assertSame($handlers, app(SocialServiceProvider::WIRE_HANDLERS));
        $route = app('router')->getRoutes()->match(Request::create('/internal/v1/public-posts/read', 'POST'));
        $this->assertSame('internal/v1/{resource}/{verb}', $route->uri());
        $this->withToken(self::BEARER)->postJson('/internal/v1/unknown/read', [])->assertNotFound();
    }

    /** @return array{school_id: ?string, post_refs: list<string>, viewer_id: ?string} */
    private function payload(?string $school, array $refs = [], ?string $viewer = null): array
    {
        return ['school_id' => $school, 'post_refs' => $refs, 'viewer_id' => $viewer];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $scope
     */
    private function read(array $payload, ?string $school, ?string $bearer = self::BEARER, array $scope = []): TestResponse
    {
        $client = $bearer === null ? $this->flushHeaders() : $this->withToken($bearer);

        return $client->postJson('/internal/v1/public-posts/read', [
            'operation_id' => (string) Str::uuid7(), 'correlation_id' => (string) Str::uuid7(),
            'causation_id' => null, 'actor_credential' => null, 'reason' => null, 'expected_revision' => null,
            'scope' => array_replace([
                'type' => $school === null ? 'platform' : 'school', 'owner' => 'community', 'id' => $school, 'purpose' => 'public_posts.read',
            ], $scope),
            'payload' => (object) $payload,
        ]);
    }

    private function seedPost(
        string $ref,
        ?string $school,
        PostMetaKind $kind = PostMetaKind::Post,
        string $privacy = 'public',
        string $status = 'published',
        ?string $createdAt = null,
    ): void {
        app(TenantContext::class)->runFor($school === null ? TenantKey::platform() : new TenantKey('school', $school), function () use ($ref, $school, $kind, $createdAt): void {
            PostMeta::factory()->create([
                'sockit_post_ref' => $ref, 'school_id' => $school, 'kind' => $kind,
                ...($createdAt === null ? [] : ['created_at' => $createdAt, 'updated_at' => $createdAt]),
            ]);
        });
        app(FakeSocialDriver::class)->posts[$ref] = [
            'author_id' => self::VIEWER, 'body' => 'Body '.$ref, 'status' => $status,
            'surface' => 'tenant_default', 'privacy' => ['scope' => $privacy],
        ];
    }
}
