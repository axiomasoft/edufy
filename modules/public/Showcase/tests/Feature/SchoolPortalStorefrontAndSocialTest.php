<?php

declare(strict_types=1);

namespace Showcase\Tests\Feature;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\ServiceTestCase;
use Edufy\Tools\Testing\AdmitsFixtureCapabilities;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Psr\Http\Message\RequestInterface;
use Showcase\Application\Ports\Commerce\SchoolStorefrontPort;
use Showcase\Application\Ports\Community\NewsFeed;
use Showcase\Application\Ports\Community\SocialPort;
use Showcase\Domain\Models\Site;
use Showcase\Infrastructure\Clients\Commerce\HttpSchoolStorefrontClient;
use Showcase\Infrastructure\Clients\Community\HttpPublicPosts;

require_once dirname(__DIR__, 5).'/tools/testing/AdmitsFixtureCapabilities.php';

final class SchoolPortalStorefrontAndSocialTest extends ServiceTestCase
{
    use AdmitsFixtureCapabilities;
    use RefreshDatabase;

    private const SCHOOL = '01920000-0000-7000-8000-000000000001';

    private const OTHER_SCHOOL = '01920000-0000-7000-8000-000000000003';

    private const CHANNEL = '01920000-0000-7000-8000-000000000010';

    private ContractCatalog $catalog;

    private bool $enabled = true;

    private bool $commerceUnavailable = false;

    private array $calls = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->admitFixtureCapabilities('public.showcase.private_site_lookup');
        $tenant = app(TenantContext::class);
        $tenant->runFor(new TenantKey('school', self::SCHOOL), fn () => Site::factory()->create([
            'school_id' => self::SCHOOL, 'slug' => 'public-school', 'title' => 'Published School', 'is_published' => true, 'published_at' => now(),
        ]));
        $tenant->runFor(new TenantKey('school', self::OTHER_SCHOOL), fn () => Site::factory()->create([
            'school_id' => self::OTHER_SCHOOL, 'slug' => 'another-school', 'title' => 'Another School', 'is_published' => true, 'published_at' => now(),
        ]));
        $this->catalog = new ContractCatalog(dirname(__DIR__, 5).'/contracts');
        $social = new HttpPublicPosts($this->client('community'), $tenant);
        $this->app->instance(SocialPort::class, $social);
        $this->app->instance(NewsFeed::class, $social);
        $this->app->instance(SchoolStorefrontPort::class, new HttpSchoolStorefrontClient(
            fn (): WireClient => $this->client('commerce'), $tenant,
        ));
    }

    public function test_school_portal_renders_only_its_catalog_and_promoted_public_posts(): void
    {
        $this->get('/showcase/public-school')->assertOk()->assertSee('Published School')
            ->assertSee('Promoted school post')->assertSee('School textbook')->assertDontSee('Another school textbook');
        self::assertSame(['community.public_posts.read', 'community.public_posts.read', 'commerce.entitlements.check_many', 'commerce.storefront.catalog'],
            array_column($this->calls, 0));
        self::assertSame([self::SCHOOL], array_values(array_unique(array_column($this->calls, 1))));
        $this->travel(2)->minutes();
        $this->get('/showcase/public-school')->assertOk()->assertSee('School textbook')->assertDontSee('Another school textbook');
    }

    public function test_disabled_portal_and_commerce_503_both_preserve_the_site_and_news(): void
    {
        $this->enabled = false;
        $disabled = $this->get('/showcase/public-school')->assertOk()->assertSee('Promoted school post');
        $disabled->assertDontSee('school-storefront');
        self::assertNotContains('commerce.storefront.catalog', array_column($this->calls, 0));

        $this->enabled = true;
        $this->commerceUnavailable = true;
        $this->get('/showcase/public-school')->assertOk()->assertSee('Published School')->assertSee('Promoted school post')
            ->assertDontSee('School textbook')->assertSee('data-school-storefront="unavailable"', escape: false);
    }

    private function client(string $owner): WireClient
    {
        return new WireClient($this->catalog, new OwnerEndpoint('public', $owner, 'https://'.$owner.'.test',
            str_repeat('secret', 8), testing: true), http: new Client(['handler' => $this->owner(...)]));
    }

    private function owner(RequestInterface $request): PromiseInterface
    {
        $owner = explode('.', $request->getUri()->getHost())[0];
        $operation = $this->catalog->byPath($owner, $request->getUri()->getPath());
        self::assertNotNull($operation);
        $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $school = $body['scope']['id'];
        $this->calls[] = [$operation->id, $school];
        $payload = $body['payload'];

        if ($owner === 'commerce') {
            self::assertSame('Bearer '.str_repeat('secret', 8), $request->getHeaderLine('Authorization'));
            self::assertNull($body['actor_credential']);
        }
        if ($operation->id === 'commerce.storefront.catalog' && $this->commerceUnavailable) {
            return Create::promiseFor(new Response(503));
        }
        if ($operation->id === 'commerce.entitlements.check_many') {
            self::assertSame('service:public', $payload['actor_ref']);
            self::assertSame('school:'.$school, $payload['beneficiary_ref']);
            self::assertSame(['platform.school_portal'], $payload['feature_keys']);
            self::assertFalse($payload['include_wallets']);
        }
        $result = match ($operation->id) {
            'community.public_posts.read' => ['refs' => ['promoted-post'], 'posts' => $payload['viewer_id'] === null ? [] : [
                ['ref' => 'promoted-post', 'status' => 'published', 'body' => 'Promoted school post'],
            ]],
            'commerce.entitlements.check_many' => [
                'evaluated_at' => now()->toAtomString(), 'wallets' => (object) [],
                'features' => ['platform.school_portal' => [
                    'outcome' => $this->enabled ? 'allow' : 'deny', 'reason' => 'policy', 'evaluated_attributes' => (object) [], 'meter_policy_ref' => null,
                ]],
            ],
            'commerce.storefront.catalog' => ['channel_id' => self::CHANNEL, 'items' => [[
                'id' => self::CHANNEL, 'name' => $school === self::SCHOOL ? 'School textbook' : 'Another school textbook',
                'handle' => 'textbook', 'price_minor' => 7500, 'currency' => 'RUB',
            ]]],
        };

        return Create::promiseFor(new Response(200, [], json_encode([
            'operation_id' => $body['operation_id'], 'status' => 'done', 'revision' => null, 'data' => ['result' => $result],
        ], JSON_THROW_ON_ERROR)));
    }
}
