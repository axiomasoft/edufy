<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Social\Application\Ports\Identity\AccountFacts;
use Social\Application\Ports\Identity\AgeBand as IdentityAgeBand;
use Social\Application\Ports\Identity\StudentAgeReader;
use Social\Application\Posts\PromotePost;
use Social\Application\Posts\PublishPost;
use Social\Application\Privacy\ScopeProjector;
use Social\Contracts\SocialPort;
use Social\Contracts\SocialSurface;
use Social\Domain\Enums\AgeBand;
use Social\Infrastructure\Drivers\FakeSocialDriver;

require_once __DIR__.'/../support.php';

/**
 * Rows of one Social post event in the community outbox.
 *
 * @return list<array{schema_version: int, actor_type: string, actor_id: string, payload: array<string, mixed>}>
 */
function socialModerationContourEvents(string $schoolId, string $name): array
{
    return app(TenantContext::class)->runFor(new TenantKey('school', $schoolId), function () use ($name): array {
        return DB::table('carrier_outbox')->where('name', $name)->orderBy('id')->get()
            ->map(function (object $row): array {
                $payload = json_decode((string) $row->payload, true, flags: JSON_THROW_ON_ERROR);
                if (! is_array($payload)) {
                    throw new LogicException('Social event payload must be an object.');
                }
                ksort($payload);

                return [
                    'schema_version' => (int) $row->schema_version,
                    'actor_type' => (string) $row->actor_type,
                    'actor_id' => (string) $row->actor_id,
                    'payload' => $payload,
                ];
            })->all();
    });
}

it('refuses draft publication and promotion before the driver and writes no social post event', function (): void {
    socialUseFakeDriver();
    $schoolId = (string) Str::uuid7();
    $authorId = (string) Str::uuid7();
    $sourceRef = (string) Str::uuid7();
    $accounts = Mockery::mock(AccountFacts::class);
    $accounts->shouldReceive('exists')->andReturn(true);
    app()->instance(AccountFacts::class, $accounts);
    $ages = Mockery::mock(StudentAgeReader::class);
    $ages->shouldReceive('ageBand')->andReturn(IdentityAgeBand::Adult);
    app()->instance(StudentAgeReader::class, $ages);

    socialRunForSchool(schoolId: $schoolId, operation: function () use ($schoolId, $authorId, $sourceRef): void {
        expect(fn () => app(PublishPost::class)->handle(
            authorUserId: $authorId,
            surface: SocialSurface::SchoolPublic,
            schoolId: $schoolId,
            body: 'human-reviewed AI draft',
            aiTaskId: (string) Str::uuid7(),
        ))->toThrow(CapabilityUnavailable::class, 'community.application.posts.publishpost.handle');

        expect(fn () => app(PromotePost::class)->handle(
            authorUserId: $authorId,
            sourcePostRef: $sourceRef,
            schoolId: $schoolId,
            body: 'public copy',
        ))->toThrow(CapabilityUnavailable::class, 'community.application.resolvers.actorresolver.assertServiceActorGrant');

        expect(fn () => app(PromotePost::class)->confirm(
            promotionId: (string) Str::uuid7(),
            confirmedBy: $authorId,
        ))->toThrow(CapabilityUnavailable::class, 'community.application.posts.promotepost.confirm');
    });

    expect(app(FakeSocialDriver::class)->publishCallCount)->toBe(0)
        ->and(app(FakeSocialDriver::class)->posts)->toBe([])
        ->and(socialModerationContourEvents($schoolId, 'social.post.published'))->toBe([])
        ->and(socialModerationContourEvents($schoolId, 'social.post.promoted'))->toBe([]);
});

it('refuses a direct publish when the social driver is not configured', function (): void {
    config(['social.driver' => null]);
    $privacy = app(ScopeProjector::class)->project(surface: SocialSurface::ClassCommunity, ageBand: AgeBand::Adult);

    expect(fn () => app(SocialPort::class)->publish(
        authorUserId: (string) Str::uuid7(),
        surface: SocialSurface::ClassCommunity,
        privacy: $privacy,
        body: 'class draft',
    ))->toThrow(LogicException::class, 'Social contour driver is not configured');
    expect(app(FakeSocialDriver::class)->publishCallCount)->toBe(0)
        ->and(app(FakeSocialDriver::class)->posts)->toBe([]);
});
