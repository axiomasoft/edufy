<?php

declare(strict_types=1);

namespace Moderation\Tests\Feature;

use Edufy\Testing\CommittedDatabase;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Server\WireKernel;
use Edufy\Wire\Server\WireResponse;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Moderation\Application\Ports\School\SchoolPermissionReader;
use Moderation\Application\Queue\ResolveHeldContent;
use Moderation\Domain\Enums\HeldContentStatus;
use Moderation\Domain\Models\HeldContent;
use Moderation\Presentation\Internal\ModerationQueryScope;
use Moderation\Presentation\Internal\ModerationQueueHandlers;
use Moderation\Tests\Support\ModerationTestSupport;
use Tests\TestCase;

final class ModerationQueueHandlersTest extends TestCase
{
    use CommittedDatabase, ModerationTestSupport;

    private const BEARER = 'moderation-admin-test-caller-credential';

    private bool $schoolGrant = true;

    private bool $platformGrant = true;

    private string $actor;

    private string $schoolId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actor = $this->uuid();
        $this->schoolId = $this->uuid();
        config()->set('moderation.wire.credentials', [[
            'caller' => 'admin', 'sha256' => hash('sha256', self::BEARER),
            'operations' => ['moderation.queue.list', 'moderation.queue.resolve'], 'testing' => true,
        ]]);
        $permissions = $this->mock(SchoolPermissionReader::class);
        $permissions->shouldReceive('roleFor')->with($this->actor, 'app.admin.moderation.manage')
            ->andReturnUsing(fn (): ?string => $this->schoolGrant ? 'director' : null);

        $identity = new WireClient(new ContractCatalog(dirname(base_path(), 2).'/contracts'),
            new OwnerEndpoint('moderation', 'identity', 'https://identity.test', str_repeat('m', 32), testing: true),
            http: new Client(['handler' => function ($request) {
                $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
                if ($request->getUri()->getPath() === '/internal/v1/principals/validate') {
                    self::assertSame('moderation', $body['payload']['audience']);
                    $school = $body['payload']['school_id'] ?? null;
                    $expected = $school === null ? 'platform-moderation' : 'moderation:'.$this->schoolId;
                    if ($body['actor_credential'] !== $expected || ($school !== null && $school !== $this->schoolId)) {
                        return Create::promiseFor(new Response(403));
                    }
                    $result = ['account_id' => $this->actor, 'session_revision' => 1, 'principal_revision' => 1,
                        'expires_at' => '2030-01-01T00:00:00Z'];
                    if ($school !== null) {
                        $result += ['credential_type' => 'school_source', 'school_id' => $school, 'operation' => null];
                    }
                } else {
                    self::assertSame('platform.administer', $body['payload']['permission']);
                    $result = ['allowed' => $this->platformGrant, 'basis' => $this->platformGrant ? 'platform_admin' : null, 'decision_version' => '1'];
                }

                return Create::promiseFor(new Response(200, [], json_encode([
                    'operation_id' => $body['operation_id'], 'status' => 'done', 'revision' => null, 'data' => ['result' => $result],
                ], JSON_THROW_ON_ERROR)));
            }]));
        $this->app->singleton(ModerationQueueHandlers::class, fn () => new ModerationQueueHandlers(
            app(ModerationQueryScope::class), $identity, $permissions, app(ResolveHeldContent::class),
        ));
        $this->app->forgetInstance(WireKernel::class);
    }

    public function test_list_and_resolve_check_the_live_tenant_and_replay_once(): void
    {
        $school = $this->schoolId;
        $foreign = $this->uuid();
        $first = $this->held($school);
        $second = $this->held($school);
        $other = $this->held($foreign);
        $platform = $this->held(null);
        $page = $this->wire('list', $school, ['limit' => 1]);
        self::assertSame(200, $page->status, $page->json());
        $item = $this->wireResult($page)['items'][0];
        self::assertSame($school, $item['school_id']);
        self::assertArrayNotHasKey('body', $item);
        $cursor = $this->wireResult($page)['next_cursor'];
        self::assertSame($item['case_id'], $cursor);
        $next = $this->wire('list', $school, ['limit' => 1, 'cursor' => $cursor]);
        self::assertSame(200, $next->status, $next->json());
        self::assertEqualsCanonicalizing([$first, $second], [$item['case_id'], $this->wireResult($next)['items'][0]['case_id']]);
        self::assertNull($this->wireResult($next)['next_cursor']);
        self::assertSame([$platform], array_column($this->wireResult($this->wire('list', null, []))['items'], 'case_id'));
        self::assertSame(403, $this->wire('list', $school, ['school_id' => $foreign])->status);
        self::assertSame(403, $this->wire('list', $school, [], credential: 'commerce-credential')->status);
        self::assertSame(403, $this->wire('list', $foreign, [], credential: 'moderation:'.$school)->status);

        $resolution = ['case_id' => $other, 'verdict' => 'reject', 'reason' => 'Policy violation'];
        self::assertSame(403, $this->wire('resolve', $school, $resolution)->status);
        $resolution['case_id'] = $first;
        $operation = CallContext::uuid();
        $resolved = $this->wire('resolve', $school, $resolution, $operation);
        self::assertSame(200, $resolved->status, $resolved->json());
        self::assertSame('reject', $this->wireResult($resolved)['verdict']);
        $replay = $this->wire('resolve', $school, $resolution, $operation);
        self::assertSame('true', $replay->headers['Edufy-Idempotent-Replay'] ?? null);
        self::assertEquals(
            json_decode($resolved->json(), true, flags: JSON_THROW_ON_ERROR),
            json_decode($replay->json(), true, flags: JSON_THROW_ON_ERROR),
        );
        self::assertSame(409, $this->wire('resolve', $school, $resolution)->status);
        self::assertSame([$second], array_column($this->wireResult($this->wire('list', $school, []))['items'], 'case_id'));

        $this->schoolGrant = false;
        self::assertSame(403, $this->wire('resolve', $school, $resolution, $operation)->status);
        $this->platformGrant = false;
        self::assertSame(403, $this->wire('list', null, [])->status);
    }

    private function held(?string $school): string
    {
        return $this->inScope($school === null ? 'platform' : 'school', $school, fn () => HeldContent::query()->create([
            'id' => $this->uuid(), 'school_id' => $school, 'surface' => 'community.post', 'content_ref' => $this->uuid(),
            'body' => '', 'original_body' => 'Private pending content', 'request_id' => $this->uuid(),
            'status' => HeldContentStatus::Held, 'minor_surface' => true,
        ])->id);
    }

    private function wire(string $action, ?string $school, array $payload, ?string $operation = null, ?string $credential = null): WireResponse
    {
        $context = new CallContext($operation ?? CallContext::uuid(), CallContext::uuid(),
            ['type' => $school === null ? 'platform' : 'school', 'owner' => 'moderation', 'id' => $school, 'purpose' => 'queue.'.$action],
            actorCredential: $credential ?? ($school === null ? 'platform-moderation' : 'moderation:'.$school));

        return $this->app->make(WireKernel::class)->handle('POST', '/internal/v1/queue/'.$action,
            ['authorization' => 'Bearer '.self::BEARER], json_encode($context->envelope($payload, $action === 'resolve'), JSON_THROW_ON_ERROR));
    }

    private function wireResult(WireResponse $response): array
    {
        return json_decode($response->json(), true, flags: JSON_THROW_ON_ERROR)['data']['result'];
    }
}
