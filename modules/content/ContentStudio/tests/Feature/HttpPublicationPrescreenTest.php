<?php

declare(strict_types=1);

namespace ContentStudio\Tests\Feature;

use Composer\Autoload\ClassLoader;
use ContentStudio\Infrastructure\Clients\Moderation\HttpPublicationPrescreen;
use ContentStudio\Tests\Support\KbOwnerFixture;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Testing\DoubleServer;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;

require_once __DIR__.'/../Support/KbOwnerFixture.php';

/** Real HTTP/schema/service bearer; external owner is explicitly the named wire contract double. */
#[Group('k1-real')]
final class HttpPublicationPrescreenTest extends ServiceTestCase
{
    use KbOwnerFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->connectKbOwner();
    }

    protected function tearDown(): void
    {
        $this->restoreKbOwner();
        parent::tearDown();
    }

    public function test_exact_authenticated_request_replay_metadata_status_and_denied_transport(): void
    {
        $contracts = dirname(__DIR__, 5).'/contracts';
        $autoload = dirname((new \ReflectionClass(ClassLoader::class))->getFileName(), 2).'/autoload.php';
        $server = (new DoubleServer($contracts, 'moderation', 'content', storage_path('kb-wire'), $autoload))->start();
        try {
            $verdict = ['prescreen_id' => (string) Str::uuid7(), 'verdict' => 'allowed', 'status' => 'active',
                'complete' => true, 'current' => true, 'object_revision' => 1, 'policy_version' => 1, 'revision' => 1,
                'held_id' => null, 'reasons' => []];
            $server->plan(['moderation.prescreen.request' => ['scenario' => 'success', 'data' => ['result' => $verdict]],
                'moderation.prescreen.status' => ['scenario' => 'success', 'data' => ['result' => $verdict]]]);
            $catalog = new ContractCatalog($contracts);
            $context = static fn (string $purpose, ?string $school): CallContext => new CallContext(CallContext::uuid(), CallContext::uuid(),
                ['type' => 'platform', 'owner' => 'moderation', 'id' => null, 'purpose' => $purpose]);
            $port = new HttpPublicationPrescreen(new WireClient($catalog, $server->endpoint()), $context);
            $request = ['owner' => 'content', 'object_type' => 'kb_entry', 'object_id' => (string) Str::uuid7(),
                'object_revision' => 1, 'content_hash' => hash('sha256', 'body'), 'snapshot' => ['body' => 'body'],
                'age_band' => 'unknown', 'surface' => 'unknown', 'minor_surface' => true, 'school_id' => null];
            $operation = (string) Str::uuid7();
            self::assertSame($verdict, $port->request($request, $operation));
            self::assertSame($verdict, $port->request($request, $operation));
            self::assertSame($verdict, $port->status($verdict['prescreen_id'], null));
            foreach (['unavailable', 'timeout'] as $scenario) {
                $server->plan(['moderation.prescreen.request' => ['scenario' => $scenario]]);
                $this->unavailable(fn () => $port->request($request, (string) Str::uuid7()));
            }
            $endpoint = $server->endpoint();
            $bad = new HttpPublicationPrescreen(new WireClient($catalog, new OwnerEndpoint('content', 'moderation', $endpoint->baseUrl, str_repeat('x', 40), true)), $context);
            $this->unavailable(fn () => $bad->request($request, (string) Str::uuid7()));
        } finally {
            $server->stop();
        }
    }

    private function unavailable(callable $attempt): void
    {
        try {
            $attempt();
            self::fail('Unavailable/unauthenticated response must fail closed.');
        } catch (CapabilityUnavailable $error) {
            self::assertNotSame('', $error->getMessage());
        }
    }
}
