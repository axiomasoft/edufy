<?php

declare(strict_types=1);

namespace Moderation\Tests\Unit\Clients;

use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Contracts\ContractCatalog;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\DB;
use Moderation\Infrastructure\Clients\Identity\HttpPlatformModerationReader;
use Moderation\Infrastructure\Clients\Identity\IdentityPrincipals;
use PHPUnit\Framework\TestCase;

/** Contract-double cache/IO refusal proof only; no general human-moderator policy qualification. */
final class PlatformModerationObservationTest extends TestCase
{
    public function test_each_platform_observation_is_fresh_and_a_cached_positive_never_permits_sql_io(): void
    {
        $previous = DB::getFacadeRoot();
        $database = new class
        {
            public int $level = 0;

            public function transactionLevel(): int
            {
                return $this->level;
            }
        };
        DB::swap($database);
        $root = dirname(__DIR__, 6);
        $catalog = new ContractCatalog($root.'/contracts');
        try {
            $history = [];
            $answer = static fn (bool $allowed, string $version): \Closure => static function ($request) use ($allowed, $version): Response {
                $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);

                return new Response(200, ['Content-Type' => 'application/json'], json_encode([
                    'operation_id' => $body['operation_id'], 'status' => 'done', 'revision' => null,
                    'data' => ['result' => ['allowed' => $allowed, 'basis' => $allowed ? 'explicit fixture' : null, 'decision_version' => $version]],
                ], JSON_THROW_ON_ERROR));
            };
            $transport = new MockHandler([$answer(true, 'v1:grant'), $answer(true, 'v1:grant'), $answer(false, 'v1:revoked'),
                new Response(503, ['Content-Type' => 'application/json'], '{}')]);
            $stack = HandlerStack::create($transport);
            $stack->push(Middleware::history($history));
            $identity = new IdentityPrincipals(new WireClient($catalog,
                new OwnerEndpoint('moderation', 'identity', 'http://identity.fixture', 'i24-explicit-platform-fixture-credential-0001', true),
                ['connect' => 0.1, 'default' => 1], new Client(['handler' => $stack])));
            $reader = new HttpPlatformModerationReader($identity);
            $actor = '01920000-0000-7000-8000-0000000000b1';
            $operation = 'identity.global_grants.evaluate';
            $payload = ['actor_id' => $actor, 'permission' => 'club_vetting.review', 'panel_id' => null, 'context' => null];
            // Seed the older generic per-request cache as well as observing a current positive.
            self::assertTrue($identity->call($operation, $payload, 'fixture')['allowed']);
            self::assertTrue($reader->canReviewClubVetting($actor));
            self::assertFalse($reader->canReviewClubVetting($actor));
            self::assertCount(3, $history);
            $database->level = 1;
            try {
                $reader->canReviewClubVetting($actor);
                self::fail('Cached authority must not escape a fresh observation or SQL guard');
            } catch (CapabilityUnavailable $error) {
                self::assertSame('prefetch_missing', $error->reason);
            }
            self::assertCount(3, $history);
            $database->level = 0;
            try {
                $reader->canReviewClubVetting($actor);
                self::fail('An outage must not reuse the cached positive');
            } catch (CapabilityUnavailable) {
                self::assertCount(4, $history);
            }
        } finally {
            if ($previous === null) {
                DB::clearResolvedInstance('db');
            } else {
                DB::swap($previous);
            }
        }
    }
}
