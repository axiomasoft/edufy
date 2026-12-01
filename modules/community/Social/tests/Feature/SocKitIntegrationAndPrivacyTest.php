<?php

declare(strict_types=1);

namespace Social\Tests\Feature;

use DateTimeImmutable;
use DateTimeZone;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\Auth\PrincipalResolver;
use Edufy\Runtime\Auth\PrincipalUser;
use Edufy\Testing\ServiceTestCase;
use Edufy\Tools\Testing\CanonicalReferenceDouble;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Server\CallerIdentity;
use Edufy\Wire\Server\OperationRequest;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Messenger\Contracts\Bridge\BridgeEventEnvelope;
use Messenger\Contracts\Bridge\BridgeEventIngestor;
use Messenger\Contracts\Bridge\BridgeIngestResult;
use Messenger\Contracts\CommunityEntitlementDecision;
use Messenger\Contracts\CommunityEntitlementsPort;
use Social\Application\Ports\Identity\AccountFacts;
use Social\Application\Ports\Identity\StudentAgeReader;
use Social\Application\Ports\School\SchoolMembershipData;
use Social\Application\Ports\School\SchoolMembershipReader;
use Social\Contracts\SocialGroupRef;
use Social\Contracts\SocialPostRef;
use Social\Domain\Models\PostMeta;
use Social\Domain\Models\PostPromotion;
use Social\Infrastructure\SocKit\EdufySocialActorPolicyReader;
use Social\Infrastructure\SocKit\EdufySocialActorPolicySnapshot;
use Social\Infrastructure\SocKit\EdufySocKitActorResolver;
use Social\Infrastructure\SocKit\EdufySocKitContentSafety;
use Social\Infrastructure\SocKit\EdufySocKitMediaResolver;
use Social\Infrastructure\SocKit\EdufySurfaceKindMap;
use Social\Infrastructure\SocKit\SocKitSocialDriver;
use Social\Infrastructure\SocKit\SocKitToMessengerOutboxConsumer;
use Social\Infrastructure\SocKit\TariffGatedActionAuthorizer;
use Social\Presentation\Internal\PublicPostsHandlers;
use SocKit\Actors\Data\ActorContext;
use SocKit\Actors\Enums\ActorKind;
use SocKit\Actors\Enums\AgeBand;
use SocKit\Actors\Enums\ContextProvenance;
use SocKit\Audience\Contracts\ActionAuthorizer;
use SocKit\Audience\Contracts\SurfaceAudiencePolicy;
use SocKit\Audience\Data\ActionRequest;
use SocKit\Audience\Data\AudienceSpec;
use SocKit\Audience\Data\AudienceSubject;
use SocKit\Audience\Data\AuthorizationDecision;
use SocKit\Errors\Enums\ProblemCode;
use SocKit\Groups\Contracts\MembershipAdministration;
use SocKit\Groups\Contracts\MembershipConsent;
use SocKit\Groups\Data\GroupCommand;
use SocKit\Groups\Data\MembershipActivation;
use SocKit\Groups\Data\MembershipCommand;
use SocKit\Groups\Enums\JoinPolicy;
use SocKit\Groups\Groups;
use SocKit\Operations\Contracts\MutationAuthorityFence;
use SocKit\Operations\Data\CommandEnvelope;
use SocKit\Operations\Data\EventEnvelope;
use SocKit\Operations\Data\MutationRequest;
use SocKit\Operations\Data\OperationHandle;
use SocKit\Operations\Enums\ReplayMode;
use SocKit\Operations\OperationHandles;
use SocKit\Panels\Data\PanelId;
use SocKit\Panels\PanelDefinitions;
use SocKit\Posts\Contracts\ContentSafety;
use SocKit\Posts\Contracts\MediaResolver;
use SocKit\Posts\Data\MediaReference;
use SocKit\Posts\Data\PostCommand;
use SocKit\Posts\Data\SafetyVerdict;
use SocKit\Posts\Enums\SafetyDecision;
use SocKit\Posts\Posts;
use SocKit\Support\CanonicalJson;
use SocKit\Support\Data\ActorRef;
use SocKit\Support\Data\CommandKey;
use SocKit\Support\Data\CommandNamespace;
use SocKit\Support\Data\HostEntityRef;
use SocKit\Support\Data\InstallationRef;
use SocKit\Support\Data\PayloadDigest;
use SocKit\Support\Data\ResourceRef;
use SocKit\Support\Data\Revision;
use SocKit\Support\Data\WireVersion;
use SocKit\Support\Enums\ResourceKind;
use SocKit\Surfaces\Contracts\SurfaceDefinitions;
use SocKit\Surfaces\Data\Incarnation;
use SocKit\Surfaces\Data\SurfaceKindId;
use SocKit\Surfaces\Data\SurfaceRef;
use SocKit\Surfaces\Data\TargetRef;

final class SocKitIntegrationAndPrivacyTest extends ServiceTestCase
{
    private const SCHOOL = '01917b9c-4800-7000-8000-000000000001';

    private const ACCOUNT = '01917b9c-4800-7000-8000-000000000002';

    public function test_native_panel_floors_match_all_six_fields_for_every_surface(): void
    {
        $this->adultSchoolActor();
        $policy = app(SurfaceAudiencePolicy::class);
        $actor = $this->actor();
        foreach (EdufySurfaceKindMap::TO_PRIVACY_FLOOR as $kind => $key) {
            $surface = $this->surface($kind);
            $definition = app(SurfaceDefinitions::class)->get($surface->panel, $surface->kind);
            $expected = config('social.floors.'.$key);
            self::assertSame($expected, json_decode($definition->settings['edufy.privacy_floor'], true, flags: JSON_THROW_ON_ERROR), $kind);

            // SocKit F3 requires the minor default in the native list even on adult-only surfaces.
            if (in_array($kind, ['edufy.school-public', 'edufy.platform-announcements'], true)) {
                self::assertSame('direct', $expected['minor_default_scope']);
                self::assertTrue($policy->contains($actor, $surface, AudienceSpec::public())->isAllowed(), $kind);
                self::assertSame('privacy.scope_denied', $policy->contains($actor, $surface, AudienceSpec::direct($actor->actor))->reason, $kind);
                $expected['allowed_scopes'][] = 'direct';
            }
            $floor = $definition->effectiveFloor;
            self::assertSame($expected, [
                'allowed_scopes' => array_column($floor->allowedScopes, 'value'),
                'default_scope' => $floor->defaultScope->value,
                'max_scope' => $floor->maxScope->value,
                'minor_max_scope' => $floor->minorMaxScope->value,
                'minor_default_scope' => $floor->minorDefaultScope->value,
                'contour_levels' => $floor->contourLevels,
            ], $kind);
        }
    }

    public function test_all_seven_registered_surfaces_enforce_their_school_policy(): void
    {
        $facts = new class implements EdufySocialActorPolicyReader
        {
            public bool $school = true;

            public bool $contour = true;

            public ?string $level = null;

            public ?string $scope = null;

            public array $roles = ['teacher'];

            public function resolve(ActionRequest $request): EdufySocialActorPolicySnapshot
            {
                return new EdufySocialActorPolicySnapshot($this->school, $this->contour, $this->level, $this->scope, $this->roles);
            }
        };
        app()->instance(EdufySocialActorPolicyReader::class, $facts);
        $roles = app(ActionAuthorizer::class);
        self::assertInstanceOf(TariffGatedActionAuthorizer::class, $roles);
        self::assertCount(7, EdufySurfaceKindMap::TO_PRIVACY_FLOOR);
        self::assertEqualsCanonicalizing(array_keys(config('social.floors')), array_values(EdufySurfaceKindMap::TO_PRIVACY_FLOOR));
        foreach (EdufySurfaceKindMap::TO_PRIVACY_FLOOR as $kind => $key) {
            $surface = $this->surface($kind);
            $floor = config('social.floors.'.$key);
            self::assertSame($key, EdufySurfaceKindMap::privacyFloorKey($surface->kind));
            $facts->level = $floor['contour_levels'][0] ?? null;
            foreach (['direct', 'group', 'contour', 'platform', 'public'] as $scope) {
                $facts->scope = $scope;
                self::assertSame(in_array($scope, $floor['allowed_scopes'], true),
                    $roles->decide(new ActionRequest($this->actor(), 'posts.read', $surface))->isAllowed(), "$kind/$scope");
            }
            $facts->scope = null;
            $adultOnly = in_array($key, ['school_public', 'platform_announcements'], true);
            self::assertSame(! $adultOnly, $roles->decide(new ActionRequest($this->actor(AgeBand::Minor), 'posts.read', $surface))->isAllowed());
        }

        $facts->level = 'class';
        $class = $this->surface('edufy.class-community');
        foreach (['posts.read', 'posts.publish', 'reactions.add', 'reactions.remove'] as $action) {
            self::assertTrue($roles->decide(new ActionRequest($this->actor(), $action, $class))->isAllowed(), $action);
        }
        self::assertSame('roles.unknown_action_denied', $roles->decide(new ActionRequest($this->actor(), 'reactions.toggle', $class))->reason);
        $facts->roles = ['student'];
        $minor = $this->actor(AgeBand::Minor);
        self::assertTrue($roles->decide(new ActionRequest($minor, 'posts.publish', $class))->isAllowed());
        foreach (['posts.hold', 'posts.hide', 'groups.create', 'sockit.surfaces.delete'] as $action) {
            self::assertFalse($roles->decide(new ActionRequest($minor, $action, $class))->isAllowed(), $action);
        }
        $facts->level = 'school';
        self::assertFalse($roles->decide(new ActionRequest($minor, 'posts.read', $class))->isAllowed());
        $facts->contour = false;
        self::assertFalse($roles->decide(new ActionRequest($minor, 'posts.read', $this->surface('edufy.school-community')))->isAllowed());
        $facts->school = false;
        self::assertFalse($roles->decide(new ActionRequest($minor, 'posts.read', $this->surface('edufy.club')))->isAllowed());
    }

    public function test_delivery_requires_a_relay_worker_in_the_current_school(): void
    {
        $roles = app(ActionAuthorizer::class);
        app(TenantContext::class)->runFor(new TenantKey('school', self::SCHOOL), function () use ($roles): void {
            $surface = $this->surface('edufy.school-community');
            foreach ([ActorKind::Person, ActorKind::Service, ActorKind::System] as $kind) {
                foreach ([ContextProvenance::Worker, ContextProvenance::Http] as $source) {
                    $actor = $this->actor(kind: $kind, source: $source);
                    self::assertSame($kind !== ActorKind::Person && $source === ContextProvenance::Worker,
                        $roles->decide(new ActionRequest($actor, 'sockit.events.deliver', $surface))->isAllowed());
                }
            }
            $foreign = $this->surface('edufy.school-community', (string) Str::uuid7());
            self::assertFalse($roles->decide(new ActionRequest($this->actor(kind: ActorKind::Service, source: ContextProvenance::Worker),
                'sockit.events.deliver', $foreign))->isAllowed());
        });
    }

    public function test_ai_agents_are_rejected_before_actor_resolution(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('AI agents cannot act as social actors');
        app(EdufySocKitActorResolver::class)->reResolve(new ActorRef('ai_agent', self::ACCOUNT), ContextProvenance::Worker);
    }

    public function test_current_actor_maps_a_verified_teen_to_minor_and_rejects_an_ai_school_role(): void
    {
        $this->authenticate();
        $accounts = $this->createStub(AccountFacts::class);
        $accounts->method('exists')->willReturn(true);
        app()->instance(AccountFacts::class, $accounts);
        $ages = $this->createStub(StudentAgeReader::class);
        $ages->method('ageBand')->willReturn(\Social\Application\Ports\Identity\AgeBand::Teen);
        app()->instance(StudentAgeReader::class, $ages);
        $membership = $this->createStub(SchoolMembershipReader::class);
        $membership->method('inSchool')->willReturn(
            new SchoolMembershipData(true, false, [], []),
            new SchoolMembershipData(false, false, ['ai_agent'], []),
        );
        app()->instance(SchoolMembershipReader::class, $membership);
        app(TenantContext::class)->runFor(new TenantKey('school', self::SCHOOL), function (): void {
            $actors = app(EdufySocKitActorResolver::class);
            self::assertSame(AgeBand::Minor, $actors->current()->ageBand);
            $this->expectException(\InvalidArgumentException::class);
            $this->expectExceptionMessage('AI agents cannot act as social actors');
            $actors->current();
        });
    }

    public function test_media_rechecks_the_school_grant_and_forwards_the_community_actor_credential(): void
    {
        $credential = 'community-principal-test-credential-00001';
        $this->authenticate();
        $handle = $this->handle();
        $media = new MediaReference('files', (string) Str::uuid7());
        $requests = [];
        $wire = $this->wire('files', function (array $envelope) use (&$requests, $media): array {
            $requests[] = $envelope;

            return ['grants' => [['file_id' => $media->id, 'visible' => count($requests) === 1]]];
        });
        $request = Request::create('/');
        $resolver = new EdufySocKitMediaResolver($wire, $request);
        self::assertFalse($resolver->associate($handle, $media)->isAllowed());
        self::assertSame([], $requests);
        $request->headers->set('X-Actor-Credential', $credential);
        self::assertTrue($resolver->associate($handle, $media)->isAllowed());
        self::assertFalse($resolver->associate($handle, $media)->isAllowed());
        self::assertCount(2, $requests);
        foreach ($requests as $envelope) {
            self::assertSame(['type' => 'school', 'owner' => 'files', 'id' => self::SCHOOL, 'purpose' => 'references.visibility'], $envelope['scope']);
            self::assertSame($credential, $envelope['actor_credential']);
            self::assertSame(['actor_id' => self::ACCOUNT, 'file_ids' => [$media->id]], $envelope['payload']);
        }
    }

    public function test_prescreen_uses_the_school_and_content_revision_and_checks_the_verdict(): void
    {
        $requests = [];
        $moderation = $this->wire('moderation', function (array $envelope) use (&$requests): array {
            $requests[] = $envelope;

            return ['prescreen_id' => (string) Str::uuid7(), 'held_id' => null, 'verdict' => 'allowed', 'status' => 'active',
                'complete' => true, 'current' => count($requests) === 1, 'object_revision' => 1, 'policy_version' => 1, 'revision' => 1, 'reasons' => []];
        });
        $safety = new EdufySocKitContentSafety($moderation);
        $handle = $this->handle();
        $post = new PostCommand($handle->surface, 'School news', AudienceSpec::contour('school', $handle->surface->host));
        self::assertSame(SafetyDecision::Allow, $safety->assess($handle, $post)->decision);
        self::assertSame(SafetyDecision::Unknown, $safety->assess($handle, $post)->decision);
        self::assertSame(self::SCHOOL, $requests[0]['payload']['school_id']);
        self::assertSame(hash('sha256', $post->body), $requests[0]['payload']['content_hash']);
    }

    public function test_publication_fails_closed_when_the_surface_privacy_generation_changes_after_capture(): void
    {
        $this->artisan('migrate:fresh')->assertSuccessful();
        $surface = $this->surface('edufy.tenant-default');
        $this->installSurface($surface);
        $this->adultSchoolActor(function (ActionRequest $request) use ($surface): void {
            if ($request->action === 'posts.create') {
                self::assertSame(1, DB::connection('community')->table('soc_surface_instances')->where([
                    'installation' => self::SCHOOL, 'kind' => $surface->kind->value, 'privacy_generation' => 1,
                ])->increment('privacy_generation'));
            }
        });
        $seen = [];
        $screen = $this->wire('moderation', function (array $input) use (&$seen): array {
            $seen[] = 'moderation';

            return ['prescreen_id' => (string) Str::uuid7(), 'held_id' => null, 'verdict' => 'allowed', 'status' => 'active',
                'complete' => true, 'current' => true, 'object_revision' => 1, 'policy_version' => 1, 'revision' => 1, 'reasons' => []];
        });
        $files = $this->wire('files', function (array $input) use (&$seen): array {
            $seen[] = 'files';

            return ['grants' => [['file_id' => $input['payload']['file_ids'][0], 'visible' => true]]];
        });
        $request = Request::create('/');
        $request->headers->set('X-Actor-Credential', 'community-principal-test-credential-00001');
        app()->instance(ContentSafety::class, new EdufySocKitContentSafety($screen));
        app()->instance(MediaResolver::class, new EdufySocKitMediaResolver($files, $request));
        app(TenantContext::class)->runFor(new TenantKey('school', self::SCHOOL), function () use ($surface): void {
            $posts = app(Posts::class);
            $handle = app(OperationHandles::class)->forSurface($surface);
            $post = new PostCommand($surface, 'School news', AudienceSpec::direct($handle->actor->actor), true,
                [new MediaReference('files', (string) Str::uuid7())]);
            $command = $this->command($handle, 'posts.create', $posts->digest($handle, $post));
            $result = $posts->create($handle, $post, $command);
            self::assertFalse($result->isPublished());
            self::assertFalse($result->operation->isSuccess());
            self::assertSame(ProblemCode::AuthorizationUnknown, $result->operation->problem);
        });
        self::assertSame(['moderation', 'files', 'moderation', 'files'], $seen);
        foreach (['soc_posts', 'soc_post_revisions', 'soc_outbox'] as $table) {
            self::assertFalse(DB::connection('community')->table($table)->exists(), $table);
        }
    }

    public function test_all_four_local_rechecks_reject_snapshots_after_privacy_revocation(): void
    {
        $this->artisan('migrate:fresh')->assertSuccessful();
        $this->adultSchoolActor();
        $surface = $this->surface('edufy.tenant-default');
        $this->installSurface($surface);
        app(TenantContext::class)->runFor(new TenantKey('school', self::SCHOOL), function () use ($surface): void {
            $handles = app(OperationHandles::class);
            $handle = $handles->forSurface($surface);
            $target = new TargetRef($surface->host, $surface->incarnation);
            $resolved = $handles->resolveTarget($handle, $target);
            $subject = new AudienceSubject('groups.membership', AudienceSpec::direct($handle->actor->actor), null, $surface, $handle->actor->installation);
            $request = new MutationRequest('groups.add_member', $subject, 'write', AuthorizationDecision::allow('groups.owner'), 'groups.membership.v1', $target);
            $authority = app(MutationAuthorityFence::class);
            $generation = $authority->capture($handle, $request);

            $group = new ResourceRef($surface->panel, ResourceKind::Group, (string) Str::uuid7());
            $member = new ActorRef('account', (string) Str::uuid7());
            $add = new MembershipCommand($group, 'add_member', $member);
            $admin = app(MembershipAdministration::class);
            $adminGeneration = $admin->capture($handle, $add);
            $activation = new MembershipActivation($group, $member, 'add_member');
            $consent = app(MembershipConsent::class);
            $assessed = $consent->assess($handle, $activation);
            self::assertTrue($assessed->decision->isAllowed());

            $db = DB::connection('community');
            $recheck = fn () => [
                $handles->recheckTarget($handle, $resolved)->isAllowed(),
                $authority->recheck($handle, $request, $generation)->isAllowed(),
                $admin->recheck($handle, $add, $adminGeneration)->isAllowed(),
                $consent->recheck($handle, $activation, $assessed)->isAllowed(),
            ];
            self::assertSame([false, false, false, false], $recheck());
            self::assertSame([true, true, true, true], $db->transaction($recheck));
            self::assertSame(1, $db->table('soc_surface_instances')->where('installation', self::SCHOOL)->increment('privacy_generation'));
            self::assertSame([false, false, false, false], $db->transaction($recheck));
        });
    }

    public function test_neither_owner_is_contacted_under_a_sql_transaction(): void
    {
        $unreachable = static function (): never {
            self::fail('HTTP transport ran under a SQL transaction');
        };
        $handle = $this->handle();
        $media = new EdufySocKitMediaResolver($this->wire('files', $unreachable), Request::create('/'));
        $safety = new EdufySocKitContentSafety($this->wire('moderation', $unreachable));
        DB::connection('community')->transaction(function () use ($media, $safety, $handle): void {
            foreach ([fn () => $media->associate($handle, new MediaReference('files', (string) Str::uuid7())),
                fn () => $safety->assess($handle, new PostCommand($handle->surface, 'School news'))] as $call) {
                try {
                    $call();
                    self::fail('Expected transaction refusal');
                } catch (\LogicException $e) {
                    self::assertStringContainsString('transaction-free', $e->getMessage());
                }
            }
        });
    }

    public function test_e2e16_live_publication_delivers_one_uuid7_event_to_messenger(): void
    {
        $this->artisan('migrate:fresh')->assertSuccessful();
        config(['broadcasting.connections.reverb.driver' => 'null']);
        $this->adultSchoolActor();
        $surface = $this->surface('edufy.tenant-default');
        $this->installSurface($surface);
        $checks = 0;
        $moderation = $this->wire('moderation', function (array $input) use (&$checks): array {
            self::assertSame(self::SCHOOL, $input['payload']['school_id']);
            $checks++;

            return ['prescreen_id' => (string) Str::uuid7(), 'held_id' => null, 'verdict' => 'allowed', 'status' => 'active',
                'complete' => true, 'current' => true, 'object_revision' => 1, 'policy_version' => 1, 'revision' => 1, 'reasons' => []];
        });
        app()->instance(ContentSafety::class, new EdufySocKitContentSafety($moderation));
        app(TenantContext::class)->runFor(new TenantKey('school', self::SCHOOL), function () use ($surface, &$checks): void {
            $handle = app(OperationHandles::class)->forSurface($surface);
            $posts = app(Posts::class);
            $post = new PostCommand($surface, 'School news', AudienceSpec::direct($handle->actor->actor), true);
            $command = $this->command($handle, 'posts.create', $posts->digest($handle, $post));
            $result = $posts->create($handle, $post, $command);
            self::assertGreaterThan(0, $checks);
            self::assertTrue($result->isPublished(), $result->operation->problem?->value ?? 'Missing published post');
            $meta = PostMeta::factory()->create(['school_id' => self::SCHOOL, 'sockit_post_ref' => $result->operation->resource->id]);
            self::assertTrue(DB::connection('community')->table('soc_posts')->where('id', $meta->sockit_post_ref)
                ->where('publication_state', 'published')->exists());
            $this->artisan('sockit:relay', ['--panel' => 'edufy.social', '--once' => true])->assertSuccessful();
            $delivered = DB::table('msg_bridge_events')->where('subject_public_id', $meta->id)->where('event', 'posts.published');
            $row = $delivered->sole();
            self::assertSame('delivered', $row->status);
            self::assertTrue(Str::isUuid($row->event_id, 7));
            $source = DB::connection('community')->table('soc_outbox')->where('event_id', $row->event_id)->sole();
            self::assertSame('posts.published', EventEnvelope::fromWire(json_decode($source->envelope, true, flags: JSON_THROW_ON_ERROR))->eventType);
            $this->artisan('sockit:relay', ['--panel' => 'edufy.social', '--once' => true])->assertSuccessful();
            self::assertSame([$row->event_id], $delivered->pluck('event_id')->all());
        });
    }

    public function test_post_edit_hide_and_restore_advance_the_persisted_revision(): void
    {
        $this->artisan('migrate:fresh')->assertSuccessful();
        $this->adultSchoolActor(roles: ['moderator']);
        $safety = $this->createStub(ContentSafety::class);
        $safety->method('assess')->willReturn(new SafetyVerdict(SafetyDecision::Allow, 'moderation.allowed'));
        app()->instance(ContentSafety::class, $safety);
        $surface = $this->surface('edufy.tenant-default');
        $this->installSurface($surface);
        app(TenantContext::class)->runFor(new TenantKey('school', self::SCHOOL), function () use ($surface): void {
            $id = $this->seedPost($surface);
            $handle = app(OperationHandles::class)->forSurface($surface);
            $posts = app(Posts::class);
            $post = new PostCommand($surface, 'Updated news', AudienceSpec::direct($handle->actor->actor), true,
                resource: new ResourceRef($surface->panel, ResourceKind::Post, $id));
            $revision = new Revision(1);
            $command = $this->command($handle, 'posts.edit', $posts->digest($handle, $post, $revision), $revision);
            self::assertTrue($posts->edit($handle, $post, $command)->isPublished());

            $driver = app(SocKitSocialDriver::class);
            $ref = new SocialPostRef($id);
            $driver->hide($ref);
            $driver->restore($ref);
            $revisions = DB::connection('community')->table('soc_post_revisions')->where('post_id', $id)->orderBy('revision');
            self::assertSame(['create', 'edit', 'hide', 'restore'], $revisions->pluck('action')->all());
            self::assertSame(['visible', 'visible', 'hidden', 'visible'], $revisions->pluck('visibility')->all());
        });
    }

    public function test_group_join_leave_and_admin_activation_use_the_local_membership_fences(): void
    {
        $entitlements = $this->createStub(CommunityEntitlementsPort::class);
        $entitlements->method('checkMany')->willReturn([
            CommunityEntitlementDecision::SOCIAL => new CommunityEntitlementDecision('allow', 'covered', ['clubs_enabled' => true]),
        ]);
        app()->instance(CommunityEntitlementsPort::class, $entitlements);

        $this->artisan('migrate:fresh')->assertSuccessful();
        $this->adultSchoolActor();
        $surface = $this->surface('edufy.tenant-default');
        $this->installSurface($surface);
        app(TenantContext::class)->runFor(new TenantKey('school', self::SCHOOL), function () use ($surface): void {
            $handle = app(OperationHandles::class)->forSurface($surface);
            $groups = app(Groups::class);
            $create = new GroupCommand(JoinPolicy::Auto, 'School news');
            $created = $groups->create($handle, $create, $this->command($handle, 'groups.create', $groups->digest($handle, $create)));
            self::assertTrue($created->isSuccess(), $created->problem?->value ?? '');
            $ref = new SocialGroupRef($created->resource->id);
            $driver = app(SocKitSocialDriver::class);
            $members = DB::connection('community')->table('soc_group_members')->where('group_id', $ref->ref);
            $driver->joinGroup($ref, self::ACCOUNT);
            self::assertSame('active', $members->sole()->state);
            $driver->leaveGroup($ref, self::ACCOUNT);
            self::assertSame('left', $members->sole()->state);

            $subject = new ActorRef('account', (string) Str::uuid7());
            $add = new MembershipCommand($created->resource, 'add_member', $subject);
            $revision = $groups->read($handle, $created->resource)->revision;
            $command = $this->command($handle, 'groups.add_member', $groups->digest($handle, $add, $revision), $revision);
            $added = $groups->addMember($handle, $add, $command);
            self::assertTrue($added->isSuccess(), $added->problem?->value ?? '');
            self::assertSame('active', $members->where('actor_ref', $subject->toWire())->sole()->state);
        });
    }

    public function test_published_event_reaches_the_messenger_inbox_and_replays_with_both_id_widths(): void
    {
        $this->artisan('migrate:fresh')->assertSuccessful();
        config(['broadcasting.connections.reverb.driver' => 'null']);
        app(TenantContext::class)->runFor(new TenantKey('school', self::SCHOOL), function (): void {
            $subject = (string) Str::uuid7();
            $at = new DateTimeImmutable('now', new DateTimeZone('UTC'));
            $legacy = new BridgeEventEnvelope((string) Str::ulid(), 'posts.published', $subject, $at, 'group');
            $bridge = app(BridgeEventIngestor::class);
            self::assertSame(BridgeIngestResult::Delivered, $bridge->ingest($legacy));
            self::assertSame(BridgeIngestResult::Delivered, $bridge->ingest($legacy));
            $consumer = app(SocKitToMessengerOutboxConsumer::class);
            foreach (['edufy.school-community' => 'delivered', 'edufy.school-public' => 'skipped'] as $kind => $status) {
                $surface = $this->surface($kind);
                $this->installSurface($surface);
                $ref = $this->seedPost($surface);
                PostMeta::factory()->create(['school_id' => self::SCHOOL, 'sockit_post_ref' => $ref]);
                $event = new EventEnvelope((string) Str::uuid7(), new InstallationRef(self::SCHOOL), $surface->panel, '1', $surface,
                    new Revision(1), new Revision(1), 'posts.published', $at, ['post' => new ResourceRef($surface->panel, ResourceKind::Post, $ref)],
                    $status === 'delivered' ? AudienceSpec::contour('school', $surface->host) : AudienceSpec::public(),
                    target: new TargetRef($surface->host, $surface->incarnation), version: new WireVersion(1, 1), targetPrivacyRevision: new Revision(1));
                self::assertTrue($consumer->consume($event, ReplayMode::ProjectionOnly)->isSuccess());
                $rows = DB::table('msg_bridge_events')->where('event_id', $event->eventId);
                self::assertFalse($rows->exists());
                DB::connection('community')->table('soc_outbox')->insert([
                    'id' => (string) Str::uuid7(), 'installation' => self::SCHOOL, 'panel' => $surface->panel->value,
                    'kind' => $kind, 'host_key' => self::SCHOOL, 'host_type' => 'school', 'incarnation' => 1,
                    'event_id' => $event->eventId, 'source_generation' => '1', 'digest' => $event->digest->value,
                    'envelope' => CanonicalJson::encode($event->toWire()), 'deliveries' => json_encode(['edufy.messenger' => [
                        'status' => 'pending', 'token' => '', 'until' => 0, 'next_at' => 0, 'attempts' => 0, 'problem' => null, 'reason' => 'outbox.pending',
                    ]], JSON_THROW_ON_ERROR),
                ]);
                $this->artisan('sockit:relay', ['--panel' => 'edufy.social', '--once' => true])->assertSuccessful();
                self::assertSame($status, $rows->value('status'));
                self::assertTrue($consumer->consume($event, ReplayMode::Delivery)->isSuccess());
                self::assertSame([$status], $rows->pluck('status')->all());
            }
            self::assertSame(1, DB::table('msg_bridge_events')->where('event_id', $legacy->eventId)->count());
        });
    }

    public function test_public_reads_intersect_school_and_current_promotions_before_hydration(): void
    {
        $this->artisan('migrate:fresh')->assertSuccessful();
        CanonicalReferenceDouble::accept();
        $this->beforeApplicationDestroyed(CanonicalReferenceDouble::restoreReal(...));
        config()->set('social.driver', 'sockit');
        $surface = $this->surface('edufy.school-public');
        $this->installSurface($surface);
        $foreign = (string) Str::uuid7();
        $refs = app(TenantContext::class)->runFor(new TenantKey('school', self::SCHOOL), function () use ($surface, $foreign): array {
            $visible = $this->seedPost($surface);
            $hidden = $this->seedPost($surface, visibility: 'hidden');
            $withdrawn = $this->seedPost($surface);
            foreach ([$visible, $hidden, $withdrawn] as $ref) {
                PostMeta::factory()->create(['school_id' => self::SCHOOL, 'sockit_post_ref' => $ref]);
            }
            foreach ([$visible, $hidden] as $ref) {
                PostPromotion::query()->create(['school_id' => self::SCHOOL, 'author_user_id' => self::ACCOUNT, 'source_post_ref' => $ref,
                    'sockit_post_ref' => $ref, 'confirmed_by' => self::ACCOUNT, 'confirmed_at' => now()]);
            }

            return [$visible, $hidden, $withdrawn, $foreign];
        });
        $otherSchool = (string) Str::uuid7();
        app(TenantContext::class)->runFor(new TenantKey('school', $otherSchool),
            fn () => PostMeta::factory()->create(['school_id' => $otherSchool, 'sockit_post_ref' => $foreign]));
        $operation = (new ContractCatalog(dirname(base_path(), 2).'/contracts'))->operation('community.public_posts.read');
        $read = fn (array $ids, ?string $viewer) => app(PublicPostsHandlers::class)->read(new OperationRequest(
            $operation, new CallerIdentity('public', 'test', [$operation->id]), (string) Str::uuid7(), (string) Str::uuid7(), null, null,
            ['type' => 'school', 'owner' => 'community', 'id' => self::SCHOOL, 'purpose' => 'public_posts.read'], null, null,
            ['school_id' => self::SCHOOL, 'post_refs' => $ids, 'viewer_id' => $viewer],
        ))->data['result'];
        self::assertSame(['refs' => [$refs[0]], 'posts' => []], $read($refs, null));
        // Hydration would require an authenticated principal. Every excluded ref must be discarded before that point.
        self::assertSame(['refs' => [], 'posts' => []], $read(array_slice($refs, 1), self::ACCOUNT));
        $this->adultSchoolActor();
        $allowed = true;
        $lookups = 0;
        $wire = $this->wire('files', function (array $envelope) use (&$allowed, &$lookups): array {
            $lookups++;

            return ['grants' => [['file_id' => $envelope['payload']['file_ids'][0], 'visible' => $allowed]]];
        });
        $http = Request::create('/');
        $http->headers->set('X-Actor-Credential', 'community-principal-test-credential-00001');
        app()->instance(MediaResolver::class, new EdufySocKitMediaResolver($wire, $http));
        self::assertSame([['ref' => $refs[0], 'body' => 'School news', 'status' => 'published']], $read($refs, self::ACCOUNT)['posts']);
        $allowed = false;
        self::assertSame([], $read($refs, self::ACCOUNT)['posts']);
        self::assertSame(2, $lookups);
        $allowed = true;
        DB::connection('community')->table('soc_posts')->where('id', $refs[0])->update([
            'audience' => CanonicalJson::encode(AudienceSpec::direct(new ActorRef('account', self::ACCOUNT))->toWire()),
        ]);
        app(TenantContext::class)->runFor(new TenantKey('school', self::SCHOOL), function () use ($refs): void {
            self::assertSame([], app(SocKitSocialDriver::class)->hydrate([$refs[0]], self::ACCOUNT));
        });
        self::assertSame(2, $lookups);
    }

    public function test_erase_physically_removes_content_and_media_from_every_revision(): void
    {
        $this->artisan('migrate:fresh')->assertSuccessful();
        $surface = $this->surface('edufy.school-community');
        $this->installSurface($surface);
        $subjectPost = $this->seedPost($surface);
        $otherPost = $this->seedPost($surface, author: (string) Str::uuid7());
        app(TenantContext::class)->runFor(new TenantKey('school', self::SCHOOL), function () use ($subjectPost, $otherPost): void {
            $driver = app(SocKitSocialDriver::class);
            self::assertSame(['posts' => 1], $driver->erase(self::ACCOUNT)->counts);
            self::assertSame(['posts' => 0], $driver->erase(self::ACCOUNT)->counts);
            foreach (['soc_posts' => 'id', 'soc_post_revisions' => 'post_id'] as $table => $key) {
                $row = DB::connection('community')->table($table)->where($key, $subjectPost)->firstOrFail();
                self::assertNull($row->body);
                self::assertSame([], json_decode($row->media_refs, true, flags: JSON_THROW_ON_ERROR));
                self::assertSame('School news', DB::connection('community')->table($table)->where($key, $otherPost)->value('body'));
            }
        });
    }

    private function adultSchoolActor(?callable $onPolicyRead = null, array $roles = ['teacher']): void
    {
        $this->authenticate();
        $account = $this->createStub(AccountFacts::class);
        $account->method('exists')->willReturn(true);
        app()->instance(AccountFacts::class, $account);
        $age = $this->createStub(StudentAgeReader::class);
        $age->method('ageBand')->willReturn(\Social\Application\Ports\Identity\AgeBand::Adult);
        app()->instance(StudentAgeReader::class, $age);
        $members = $this->createStub(SchoolMembershipReader::class);
        $members->method('inSchool')->willReturn(new SchoolMembershipData(false, false, ['teacher'], []));
        app()->instance(SchoolMembershipReader::class, $members);
        $facts = $this->createStub(EdufySocialActorPolicyReader::class);
        $facts->method('resolve')->willReturnCallback(static function (ActionRequest $request) use ($onPolicyRead, $roles): EdufySocialActorPolicySnapshot {
            if ($onPolicyRead !== null) {
                $onPolicyRead($request);
            }

            return new EdufySocialActorPolicySnapshot(true, true, 'school', null, $roles);
        });
        app()->instance(EdufySocialActorPolicyReader::class, $facts);
    }

    private function command(OperationHandle $handle, string $action, PayloadDigest $digest, ?Revision $revision = null): CommandEnvelope
    {
        return new CommandEnvelope(new CommandKey((string) Str::uuid7()),
            new CommandNamespace($handle->actor->installation, $handle->surface->panel, 'edufy.social', $action), $digest, $revision);
    }

    private function installSurface(SurfaceRef $surface): void
    {
        DB::connection('community')->table('soc_surface_instances')->insert([
            'id' => (string) Str::uuid7(), 'panel' => $surface->panel->value, 'kind' => $surface->kind->value, 'host_type' => 'school',
            'installation' => $surface->host->value, 'host_key' => $surface->host->value, 'incarnation' => 1, 'lifecycle' => 'live',
            'revision' => 1, 'privacy_generation' => 1, 'source_generation' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function seedPost(SurfaceRef $surface, string $visibility = 'visible', string $author = self::ACCOUNT): string
    {
        $db = DB::connection('community');
        $id = (string) Str::uuid7();
        $audience = $surface->kind->value === 'edufy.school-public' ? AudienceSpec::public() : AudienceSpec::contour('school', $surface->host);
        $ref = new ActorRef('account', $author);
        $content = ['body' => 'School news', 'body_format' => 'plain', 'privacy_revision' => 1, 'created_at' => now(),
            'publication_state' => 'published', 'visibility' => $visibility, 'revision' => 1, 'audience' => CanonicalJson::encode($audience->toWire()),
            'media_refs' => json_encode([['owner' => 'files', 'id' => (string) Str::uuid7()]], JSON_THROW_ON_ERROR)];
        $db->table('soc_posts')->insert($content + [
            'id' => $id, 'panel' => $surface->panel->value, 'surface_kind' => $surface->kind->value,
            'surface_digest' => hash('sha256', CanonicalJson::encode($surface->toWire())), 'surface_incarnation' => 1,
            'installation' => $surface->host->value, 'host_type' => 'school', 'host_key' => $surface->host->value,
            'content_state' => 'retained', 'safety_generation' => 1, 'consent_generation' => 1,
            'author_ref' => $ref->toWire(), 'updated_at' => now(), 'published_at' => now(),
        ]);
        $db->table('soc_post_revisions')->insert($content + [
            'id' => (string) Str::uuid7(), 'post_id' => $id, 'actor_ref' => $ref->toWire(), 'action' => 'create',
        ]);

        return $id;
    }

    private function authenticate(): void
    {
        $principal = new PrincipalUser(self::ACCOUNT, 'community', 1, 1, now()->addHour()->toAtomString(),
            ['type' => 'audience', 'owner' => 'community', 'id' => null, 'purpose' => 'principal']);
        $resolver = $this->createStub(PrincipalResolver::class);
        $resolver->method('resolve')->willReturn($principal);
        app()->instance(PrincipalResolver::class, $resolver);
        Auth::forgetGuards();
    }

    private function surface(string $kind, string $school = self::SCHOOL): SurfaceRef
    {
        return new SurfaceRef(new PanelId('edufy.social'), new SurfaceKindId($kind), new HostEntityRef('school', $school), new Incarnation(1));
    }

    private function actor(AgeBand $age = AgeBand::Adult, ActorKind $kind = ActorKind::Person, ContextProvenance $source = ContextProvenance::Http): ActorContext
    {
        $ref = $kind === ActorKind::Person ? new ActorRef('account', self::ACCOUNT) : new ActorRef($kind->value, 'community.relay');

        return new ActorContext($ref, $kind, new InstallationRef(self::SCHOOL), $age, $source);
    }

    private function handle(): OperationHandle
    {
        $surface = $this->surface('edufy.school-community');

        return new OperationHandle($surface, $this->actor(), app(PanelDefinitions::class)->get($surface->panel),
            app(SurfaceDefinitions::class)->get($surface->panel, $surface->kind));
    }

    private function wire(string $owner, callable $result): WireClient
    {
        $catalog = new ContractCatalog(dirname(base_path(), 2).'/contracts');
        $operation = $catalog->operation($owner === 'files' ? 'files.references.visibility' : 'moderation.prescreen.request');
        $http = new Client(['handler' => static function ($request) use ($result, $operation) {
            $envelope = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
            $body = ['operation_id' => $envelope['operation_id'], 'status' => 'done', 'revision' => null,
                'data' => ['result' => $result($envelope)]];

            return Create::promiseFor(new Response($operation->successStatus, [], json_encode($body, JSON_THROW_ON_ERROR)));
        }]);

        return new WireClient($catalog, new OwnerEndpoint('community', $owner, 'http://owner.test', str_repeat('t', 32), true), http: $http);
    }
}
