<?php

declare(strict_types=1);

namespace Social\Tests\Feature;

use Chatom\Actors\Data\ActorRef as ChatomActor;
use Chatom\Channels\Contracts\Channels;
use Chatom\Channels\Data\CreateChannel;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Data\EditMessage;
use Chatom\Messages\Data\MessageHistory;
use Chatom\Messages\Data\SendMessage;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Realtime\Contracts\ChannelNamer;
use Chatom\Spaces\Data\SpaceId;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\Auth\PrincipalDirectory;
use Edufy\Runtime\Auth\PrincipalResolver;
use Edufy\Runtime\Auth\PrincipalUser;
use Edufy\Testing\ServiceTestCase;
use Edufy\Tools\Testing\OwnerApplications;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Server\WireKernel;
use Edufy\Wire\Server\WireResponse;
use Edufy\Wire\Testing\DoubleServer;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Messenger\Application\Ports\School\SchoolMembershipData as RealtimeSchoolMembership;
use Messenger\Application\Ports\School\SchoolMembershipReader as RealtimeSchoolMembershipReader;
use Messenger\Contracts\Bridge\BridgeEventEnvelope;
use Messenger\Contracts\Bridge\BridgeEventIngestor;
use Messenger\Contracts\Bridge\BridgeIngestResult;
use Messenger\Contracts\CommunityEntitlementDecision;
use Messenger\Contracts\CommunityEntitlementsPort;
use Messenger\Infrastructure\Chatom\MessengerChatomServiceProvider;
use Messenger\Infrastructure\Clients\Commerce\HttpCommunityEntitlementsClient;
use Messenger\Tests\Feature\ReverbRealtimeFixture;
use Social\Application\Ports\Identity\AccountFacts;
use Social\Application\Ports\Identity\StudentAgeReader;
use Social\Application\Ports\School\SchoolMembershipData;
use Social\Application\Ports\School\SchoolMembershipReader;
use Social\Contracts\SocialPostRef;
use Social\Domain\Models\PostMeta;
use Social\Infrastructure\Forum\SocKitChatomForumDiscussionBridge;
use Social\Infrastructure\SocKit\EdufySocialActorPolicyReader;
use Social\Infrastructure\SocKit\EdufySocialActorPolicySnapshot;
use Social\Infrastructure\SocKit\EdufySocKitContentSafety;
use Social\Infrastructure\SocKit\EdufySurfaceKindMap;
use Social\Infrastructure\SocKit\SocKitSocialDriver;
use Social\Infrastructure\SocKit\TariffGatedActionAuthorizer;
use SocKit\Actors\Data\ActorContext;
use SocKit\Actors\Enums\ActorKind;
use SocKit\Actors\Enums\AgeBand;
use SocKit\Actors\Enums\ContextProvenance;
use SocKit\Audience\Contracts\ActionAuthorizer;
use SocKit\Audience\Data\ActionRequest;
use SocKit\Audience\Data\AudienceSpec;
use SocKit\Errors\Enums\ProblemCode;
use SocKit\Groups\Data\GroupCommand;
use SocKit\Groups\Enums\JoinPolicy;
use SocKit\Groups\Groups;
use SocKit\Operations\Data\CommandEnvelope;
use SocKit\Operations\Data\OperationHandle;
use SocKit\Operations\OperationHandles;
use SocKit\Panels\Data\PanelId;
use SocKit\Posts\Contracts\ContentSafety;
use SocKit\Posts\Data\PostCommand;
use SocKit\Posts\Enums\PublicationState;
use SocKit\Posts\Posts;
use SocKit\Support\Data\ActorRef;
use SocKit\Support\Data\CommandKey;
use SocKit\Support\Data\CommandNamespace;
use SocKit\Support\Data\HostEntityRef;
use SocKit\Support\Data\InstallationRef;
use SocKit\Support\Data\PayloadDigest;
use SocKit\Support\Data\ResourceRef;
use SocKit\Support\Data\Revision;
use SocKit\Surfaces\Data\Incarnation;
use SocKit\Surfaces\Data\SurfaceKindId;
use SocKit\Surfaces\Data\SurfaceRef;

final class TariffGatedCommunityAndForumTest extends ServiceTestCase
{
    private const SCHOOL = '01917b9c-4800-7000-8000-000000000001';

    private const ACCOUNT = '01917b9c-4800-7000-8000-000000000002';

    private const FOREIGN_SCHOOL = '01917b9c-4800-7000-8000-000000000003';

    private const CRISIS_PARENT = '01917b9c-4800-7000-8000-000000000004';

    private const CRISIS_DIRECTOR = '01917b9c-4800-7000-8000-000000000005';

    private int $commerceCalls = 0;

    private int $moderationCalls = 0;

    private bool $commerceUp = true;

    private bool $paid = true;

    private bool $pollsEnabled = true;

    private int $maxRoster = 2;

    private bool $moderationAllows = true;

    private bool $revokeContourDuringPrescreen = false;

    private string $requestedScope = '';

    private bool $inContour = true;

    protected function setUp(): void
    {
        parent::setUp();

        config(['cache.stores.redis' => ['driver' => 'array'], 'cache.default' => 'central', 'broadcasting.default' => 'null']);
        $commerce = $this->wire('commerce', function (array $request): ?array {
            $this->commerceCalls++;
            self::assertSame('entitlements.check_many', $request['scope']['purpose']);
            self::assertSame('commerce-actor', $request['actor_credential']);
            self::assertFalse($request['payload']['include_wallets']);
            if (! $this->commerceUp) {
                return null;
            }

            return [
                'evaluated_at' => now()->toAtomString(),
                'features' => [
                    'community.social' => $this->feature(['clubs_enabled' => $this->paid, 'showcase_promote_enabled' => $this->paid]),
                    'community.messenger' => $this->feature(['voice_enabled' => $this->paid, 'polls_enabled' => $this->pollsEnabled, 'max_roster' => $this->maxRoster]),
                ],
                'wallets' => (object) [],
            ];
        });
        $this->app->when(HttpCommunityEntitlementsClient::class)->needs(\Closure::class)->give(fn () => static fn () => $commerce);
        $this->app['request']->headers->set('X-Commerce-Actor-Credential', 'commerce-actor');

        $policy = $this->createStub(EdufySocialActorPolicyReader::class);
        $policy->method('resolve')->willReturnCallback(fn (ActionRequest $r) => new EdufySocialActorPolicySnapshot(
            $r->surface->host->value === self::SCHOOL, $this->inContour,
            $r->surface->kind->value === 'edufy.class-community' ? 'class' : 'school',
            $this->requestedScope === '' ? null : $this->requestedScope,
            $r->actor->isMinorForPolicy() ? ['student'] : ['school_admin'],
        ));
        $this->app->instance(EdufySocialActorPolicyReader::class, $policy);
    }

    public function test_production_binding_and_tariff_cannot_override_any_of_the_seven_privacy_floors(): void
    {
        $authorizer = app(ActionAuthorizer::class);
        self::assertInstanceOf(TariffGatedActionAuthorizer::class, $authorizer);
        self::assertInstanceOf(HttpCommunityEntitlementsClient::class, app(CommunityEntitlementsPort::class));

        foreach (EdufySurfaceKindMap::TO_PRIVACY_FLOOR as $kind => $key) {
            $this->requestedScope = 'public';
            $surface = $this->surface($kind);
            self::assertSame($key, EdufySurfaceKindMap::privacyFloorKey($surface->kind));
            self::assertSame('privacy.minor_max_scope_exceeded',
                $authorizer->decide(new ActionRequest($this->actor(AgeBand::Unknown), 'posts.read', $surface))->reason, $kind);
            $this->requestedScope = config('social.floors.'.$key.'.minor_max_scope');
            self::assertSame(! in_array($key, ['school_public', 'platform_announcements'], true),
                $authorizer->decide(new ActionRequest($this->actor(AgeBand::Unknown), 'posts.read', $surface))->isAllowed(), $kind);
        }
        $this->requestedScope = '';
        $class = $this->surface('edufy.class-community');
        self::assertTrue($authorizer->decide(new ActionRequest($this->actor(), 'posts.read', $class))->isAllowed());
        $this->inContour = false;
        self::assertFalse($authorizer->decide(new ActionRequest($this->actor(), 'posts.read', $class))->isAllowed());
        self::assertFalse($authorizer->decide(new ActionRequest($this->actor(), 'posts.read', $this->surface('edufy.school-community', self::FOREIGN_SCHOOL)))->isAllowed());

        $public = $this->surface('edufy.school-public');
        self::assertFalse($authorizer->decide(new ActionRequest($this->actor(AgeBand::Unknown), 'posts.create', $public))->isAllowed());
        self::assertSame(0, $this->commerceCalls);
        foreach (['groups.create', 'groups.policy', 'posts.create', 'posts.edit', 'posts.publish'] as $action) {
            self::assertTrue($authorizer->decide(new ActionRequest($this->actor(), $action, $public))->isAllowed(), $action);
        }
        self::assertSame(1, $this->commerceCalls);
        $this->paid = false;
        Cache::store('redis')->clear();
        foreach (['groups.create', 'groups.policy', 'posts.create', 'posts.edit', 'posts.publish'] as $action) {
            self::assertSame('tariff.entitlement_required', $authorizer->decide(new ActionRequest($this->actor(), $action, $public))->reason, $action);
        }
        foreach (['posts.promote', 'reactions.toggle'] as $action) {
            self::assertFalse($authorizer->decide(new ActionRequest($this->actor(), $action, $public))->isAllowed(), $action);
        }
        self::assertSame(2, $this->commerceCalls);
    }

    public function test_commerce_outage_blocks_native_groups_and_paid_chat_while_read_moderation_and_plain_text_work(): void
    {
        $this->database();
        $surface = $this->installSurface();
        app(TenantContext::class)->runFor(new TenantKey('school', self::SCHOOL), function () use ($surface): void {
            $handle = app(OperationHandles::class)->forSurface($surface);
            $groups = app(Groups::class);
            $create = new GroupCommand(JoinPolicy::Auto, 'Study group');
            $group = $groups->create($handle, $create, $this->command($handle, 'groups.create', $groups->digest($handle, $create)));
            self::assertTrue($group->isSuccess(), $group->problem?->value ?? 'Group creation failed');
            $post = $this->publish($handle);
            [$actor, $channel, $space] = $this->chat();

            $before = $this->commerceCalls;
            $inside = DB::connection('community')->transaction(fn () => app(CommunityEntitlementsPort::class)->checkMany(
                self::SCHOOL, self::ACCOUNT, 'school:'.self::SCHOOL, $surface->kind->value, 'school_lesson',
            ));
            self::assertSame('tariff.commerce_unavailable', $inside[CommunityEntitlementDecision::SOCIAL]->denialReason());
            self::assertSame($before, $this->commerceCalls);

            $this->commerceUp = false;
            Cache::store('redis')->clear();
            $unavailable = app(ActionAuthorizer::class);
            self::assertSame('tariff.commerce_unavailable', $unavailable->decide(new ActionRequest($this->actor(), 'groups.create', $surface))->reason);
            self::assertFalse($groups->create($handle, $create, $this->command($handle, 'groups.create', $groups->digest($handle, $create)))->isSuccess());
            $policy = new GroupCommand(JoinPolicy::Approval, resource: $group->resource);
            self::assertFalse($groups->setJoinPolicy($handle, $policy,
                $this->command($handle, 'groups.policy', $groups->digest($handle, $policy, $group->revision), $group->revision))->isSuccess());
            $calls = $this->commerceCalls;
            self::assertSame('privacy.unknown_surface', $unavailable->decide(new ActionRequest($this->actor(), 'posts.create', $this->surface('edufy.unknown')))->reason);
            self::assertSame($calls, $this->commerceCalls);

            $messages = app(Messages::class);
            try {
                $messages->send(new SendMessage($channel, $actor, $this->voiceDocument(), $space));
                self::fail('Voice was accepted during a Commerce outage.');
            } catch (MessageRejectedException $error) {
                self::assertSame('edufy.messenger.tariff.commerce_unavailable', $error->reason()->code());
            }
            self::assertSame($calls + 1, $this->commerceCalls);
            $plain = $messages->send(SendMessage::text($channel, $actor, 'Plain text survives', $space))->message;
            self::assertSame($calls + 1, $this->commerceCalls);
            foreach ([$this->pollDocument(), $this->voiceDocument()] as $document) {
                try {
                    $messages->edit(new EditMessage($plain->id, $actor, $document, $plain->revision, $space));
                    self::fail('Chatom accepted a paid edit during a Commerce outage.');
                } catch (MessageRejectedException $error) {
                    self::assertSame('edufy.messenger.tariff.commerce_unavailable', $error->reason()->code());
                }
            }
            self::assertSame($calls + 3, $this->commerceCalls);
            $calls = $this->commerceCalls;
            $edited = $messages->edit(new EditMessage($plain->id, $actor, MessageDocument::fromPlainText('Plain text edits survive'), $plain->revision, $space));
            self::assertSame($plain->revision + 1, $edited->revision);

            $worker = new ActorContext(new ActorRef('service', 'community.relay'), ActorKind::Service,
                new InstallationRef(self::SCHOOL), AgeBand::Adult, ContextProvenance::Worker);
            self::assertTrue($unavailable->decide(new ActionRequest($worker, 'sockit.events.deliver', $surface))->isAllowed());
            self::assertSame('roles.worker_delivery_required', $unavailable->decide(new ActionRequest($this->actor(), 'sockit.events.deliver', $surface))->reason);
            self::assertSame('School news', app(Posts::class)->read($handle, $post)->body);
            app(SocKitSocialDriver::class)->hide(new SocialPostRef($post->id));

            self::assertSame(['Plain text edits survive'],
                array_map(static fn ($message) => $message->body, $messages->history(new MessageHistory($channel, $space))->items));
            self::assertSame($calls, $this->commerceCalls);
        });
    }

    public function test_paid_chat_sends_and_edits_use_poll_entitlement_and_live_roster_size(): void
    {
        $this->database();
        app(TenantContext::class)->runFor(new TenantKey('school', self::SCHOOL), function (): void {
            $actor = ChatomActor::of('account', self::ACCOUNT);
            $space = SpaceId::from('default');
            $channel = app(Channels::class)->create(new CreateChannel(
                'edufy_group', $actor, $space, members: [ChatomActor::of('account', CallContext::uuid())],
            ))->id;
            $poll = $this->pollDocument();
            $messages = app(Messages::class);
            $plain = $messages->send(SendMessage::text($channel, $actor, 'A free send', $space))->message;
            $edit = new EditMessage($plain->id, $actor, $poll, $plain->revision, $space);

            $this->pollsEnabled = false;
            try {
                $messages->send(new SendMessage($channel, $actor, $poll, $space));
                self::fail('Chatom accepted a poll without poll rights.');
            } catch (MessageRejectedException $error) {
                self::assertSame('edufy.messenger.tariff.entitlement_required', $error->reason()->code());
            }
            try {
                $messages->edit($edit);
                self::fail('Chatom added a poll without poll rights.');
            } catch (MessageRejectedException $error) {
                self::assertSame('edufy.messenger.tariff.entitlement_required', $error->reason()->code());
            }
            $this->pollsEnabled = true;
            $this->maxRoster = 1;
            Cache::store('redis')->clear();
            try {
                $messages->send(new SendMessage($channel, $actor, $this->voiceDocument(), $space));
                self::fail('Chatom accepted a paid send above the roster ceiling.');
            } catch (MessageRejectedException $error) {
                self::assertSame('edufy.messenger.tariff.entitlement_required', $error->reason()->code());
            }
            try {
                $messages->edit($edit);
                self::fail('Chatom accepted a paid edit above the roster ceiling.');
            } catch (MessageRejectedException $error) {
                self::assertSame('edufy.messenger.tariff.entitlement_required', $error->reason()->code());
            }
            $free = $messages->send(SendMessage::text($channel, $actor, 'A free send above the ceiling', $space));
            self::assertSame('A free send above the ceiling', $free->message->body);
            self::assertSame(2, $this->commerceCalls);

            $this->maxRoster = 2;
            Cache::store('redis')->clear();
            $withPoll = $messages->edit($edit);
            self::assertSame('chatom.poll', $withPoll->content->extensionNodes()[0]['ext']);
            $this->commerceUp = false;
            Cache::store('redis')->clear();
            $text = MessageDocument::fromPlainText('Vote for a study time');
            $withText = $messages->edit(new EditMessage($withPoll->id, $actor, $text, $withPoll->revision, $space));
            self::assertSame('Vote for a study time', $withText->body);
            self::assertSame([], $withText->content->extensionNodes());
            self::assertSame(3, $this->commerceCalls);
        });
    }

    public function test_crisis_reaches_parent_inbox_and_ai_records_receipt_during_commerce_outage(): void
    {
        $this->commerceUp = false;
        $root = dirname(base_path(), 2);
        require_once $root.'/tools/testing/OwnerApplications.php';
        $owners = new OwnerApplications;
        $catalog = new ContractCatalog($root.'/contracts');
        $commerceDir = storage_path('app/testing/crisis-commerce');
        $commerce = new DoubleServer($catalog->contractsDir, 'commerce', 'ai', $commerceDir, base_path('vendor/autoload.php'));
        $aiFixture = 'modules/ai/AiCore/tests/Fixtures/crisis-inbox.php';
        $notificationsFixture = 'modules/notifications/Notifications/tests/Fixtures/crisis-inbox.php';

        try {
            $owners->run('identity', 'modules/identity/Identity/tests/Fixtures/crisis-inbox.php', [
                'action' => 'parents', 'student' => self::ACCOUNT, 'parents' => [self::CRISIS_PARENT],
            ]);
            $owners->run('school', 'modules/school/Contingent/tests/Fixtures/crisis-inbox.php', [
                'school' => self::SCHOOL, 'student' => self::ACCOUNT, 'director' => self::CRISIS_DIRECTOR,
            ]);
            $contactsSecret = bin2hex(random_bytes(24));
            $guardianshipSecret = bin2hex(random_bytes(24));
            $audienceSecret = bin2hex(random_bytes(24));
            $grant = static fn (string $caller, string $secret, string $operation): array => [
                'caller' => $caller, 'sha256' => hash('sha256', $secret), 'operations' => [$operation], 'testing' => true,
            ];
            $identity = $owners->serve('identity', [
                $grant('notifications', $contactsSecret, 'identity.contacts.resolve'),
                $grant('school', $guardianshipSecret, 'identity.guardianship.read'),
            ]);
            $school = $owners->serve('school', [
                $grant('notifications', $audienceSecret, 'school.audience.resolve'),
            ], ['SCHOOL_IDENTITY_URL' => $identity, 'SCHOOL_IDENTITY_CREDENTIAL' => $guardianshipSecret]);
            $notificationsEnv = [
                'NOTIFICATIONS_IDENTITY_URL' => $identity, 'NOTIFICATIONS_IDENTITY_CREDENTIAL' => $contactsSecret,
                'NOTIFICATIONS_SCHOOL_URL' => $school, 'NOTIFICATIONS_SCHOOL_CREDENTIAL' => $audienceSecret,
            ];
            $owners->run('notifications', $notificationsFixture, [
                'action' => 'configure', 'school' => self::SCHOOL, 'parents' => [self::CRISIS_PARENT],
            ], $notificationsEnv);

            $commerce->start()->plan(array_fill_keys(array_keys($catalog->operations('commerce')), ['scenario' => 'unavailable']));
            $endpoint = $commerce->endpoint();
            $operation = $catalog->operation('commerce.entitlements.check');
            $probe = (new Client)->request($operation->method, $endpoint->baseUrl.$operation->path, [
                'headers' => ['Authorization' => $endpoint->authorization()],
                'json' => $operation->examples['request'], 'http_errors' => false, 'timeout' => 2,
            ]);
            self::assertSame(503, $probe->getStatusCode());
            $countConnections = static fn (): int => substr_count((string) file_get_contents($commerceDir.'/server.log'), ' Accepted');
            $before = $countConnections();
            $commerceEnv = static fn (string $owner): array => [
                $owner.'_COMMERCE_URL' => $endpoint->baseUrl,
                $owner.'_COMMERCE_CREDENTIAL' => substr($endpoint->authorization(), strlen('Bearer ')),
            ];

            $report = $owners->run('ai', $aiFixture, ['action' => 'report', 'school' => self::SCHOOL, 'student' => self::ACCOUNT], $commerceEnv('AI'));
            self::assertGreaterThanOrEqual(1, $report['published']);
            self::assertNotNull($report['source_event_id']);
            self::assertNull($report['receipt_event_id']);
            self::assertFalse($report['parent_notified']);
            $delivery = $owners->run('notifications', $notificationsFixture, ['action' => 'deliver', 'school' => self::SCHOOL],
                $notificationsEnv + $commerceEnv('NOTIFICATIONS'));
            self::assertGreaterThanOrEqual(1, $delivery['received']);
            self::assertGreaterThanOrEqual(1, $delivery['published']);
            self::assertSame(['delivered' => 1, 'unresolved' => 0], $delivery['delivery']);
            self::assertSame([self::CRISIS_PARENT], $delivery['parents']);

            $receipt = $owners->run('ai', $aiFixture, [
                'action' => 'receive', 'school' => self::SCHOOL, 'crisis' => $report['crisis'],
            ], $commerceEnv('AI'));
            self::assertSame(1, $receipt['processed']);
            self::assertSame($report['source_event_id'], $receipt['source_event_id']);
            self::assertNotNull($receipt['receipt_event_id']);
            self::assertTrue($receipt['parent_notified']);
            self::assertSame($before, $countConnections());
            self::assertSame(0, $this->commerceCalls);
        } finally {
            $commerce->stop();
            $owners->stop();
        }
    }

    public function test_native_edit_cannot_publish_school_public_draft_after_entitlement_lapses(): void
    {
        $this->database();
        $surface = $this->installSurface('edufy.school-public');
        app(TenantContext::class)->runFor(new TenantKey('school', self::SCHOOL), function () use ($surface): void {
            $handle = app(OperationHandles::class)->forSurface($surface);
            $posts = app(Posts::class);
            $draftCommand = new PostCommand($surface, 'School showcase', AudienceSpec::public());
            $draft = $posts->create($handle, $draftCommand, $this->command($handle, 'posts.create', $posts->digest($handle, $draftCommand)));
            self::assertTrue($draft->operation->isSuccess(), $draft->operation->problem?->value ?? '');
            self::assertSame(PublicationState::Pending, $draft->publication);
            $ref = $draft->operation->resource;
            $revision = $draft->operation->revision;
            $publish = new PostCommand($surface, 'School showcase', AudienceSpec::public(), publish: true, resource: $ref);
            $digest = $posts->digest($handle, $publish, $revision);

            $this->paid = false;
            Cache::store('redis')->clear();
            $denied = $posts->edit($handle, $publish, $this->command($handle, 'posts.edit', $digest, $revision));
            self::assertSame(ProblemCode::AuthorizationDenied, $denied->operation->problem);
            $stored = DB::connection('community')->table('soc_posts')->where('id', $ref->id)->sole();
            self::assertSame('pending', $stored->publication_state);
            self::assertSame($revision->value, $stored->revision);
            self::assertSame(2, $this->commerceCalls);

            $this->paid = true;
            Cache::store('redis')->clear();
            $published = $posts->edit($handle, $publish, $this->command($handle, 'posts.edit', $digest, $revision));
            self::assertTrue($published->isPublished(), $published->operation->problem?->value ?? '');
            self::assertSame(3, $this->commerceCalls);
        });
    }

    public function test_forum_comment_and_history_are_denied_as_soon_as_parent_is_hidden(): void
    {
        $this->database();
        $surface = $this->installSurface();
        app(TenantContext::class)->runFor(new TenantKey('school', self::SCHOOL), function () use ($surface): void {
            $handle = app(OperationHandles::class)->forSurface($surface);
            $post = $this->publish($handle);
            $forum = app(SocKitChatomForumDiscussionBridge::class);
            self::assertSame([], $forum->read($handle, $post)->items);
            self::assertSame(0, DB::table('chatom_forum_topics')->count());

            $comment = $forum->comment($handle, $post, 'A visible comment', 'comment-one');
            self::assertSame($comment->value, $forum->comment($handle, $post, 'A visible comment', 'comment-one')->value);
            self::assertSame($comment->value, $forum->read($handle, $post)->items[0]->id->value);
            self::assertSame(1, DB::table('chatom_forum_topics')->count());

            $this->moderationAllows = false;
            try {
                $forum->comment($handle, $post, 'Rejected comment');
                self::fail('Forum accepted a rejected comment.');
            } catch (AuthorizationException $error) {
                self::assertSame('forum.comment_prescreen_denied', $error->getMessage());
            }
            app(SocKitSocialDriver::class)->hide(new SocialPostRef($post->id));
            $checks = $this->moderationCalls;
            foreach ([$forum->read(...), fn ($h, $p) => $forum->comment($h, $p, 'After revocation')] as $request) {
                try {
                    $request($handle, $post);
                    self::fail('Forum permitted access after visibility was revoked.');
                } catch (AuthorizationException $error) {
                    self::assertSame('forum.parent_not_visible', $error->getMessage());
                }
            }
            self::assertSame($checks, $this->moderationCalls);
            self::assertSame(0, $this->commerceCalls);
        });
    }

    public function test_real_reverb_receives_native_chatom_and_committed_sockit_publication(): void
    {
        $this->database();
        $surface = $this->installSurface();
        require_once dirname(__DIR__, 3).'/Messenger/tests/Feature/ReverbRealtimeAndChannelAuthTest.php';
        $fixture = new ReverbRealtimeFixture(base_path());

        $principals = $this->createStub(PrincipalDirectory::class);
        $principals->method('validate')->willReturnCallback(static fn (string $credential, string $audience) => $credential !== 'allowed' ? null : [
            'account_id' => self::ACCOUNT, 'audience' => $audience, 'expires_at' => now()->addMinute()->toAtomString(),
        ]);
        $this->app->instance(PrincipalDirectory::class, $principals);
        $membership = $this->createStub(RealtimeSchoolMembershipReader::class);
        $membership->method('inSchool')->willReturnCallback(static fn (string $actor, string $school) => new RealtimeSchoolMembership(
            false, false, $school === self::SCHOOL ? ['teacher'] : [], [],
        ));
        $this->app->instance(RealtimeSchoolMembershipReader::class, $membership);
        $secret = bin2hex(random_bytes(24));
        config(['community.wire.credentials' => [[
            'caller' => 'student', 'sha256' => hash('sha256', $secret), 'testing' => true, 'operations' => ['community.realtime.authorize_channel'],
        ]]]);

        try {
            $fixture->configure($fixture->start());
            $tenant = app(TenantContext::class);
            $platform = TenantKey::platform();
            $school = new TenantKey('school', self::SCHOOL);
            $foreign = new TenantKey('school', self::FOREIGN_SCHOOL);
            $actor = ChatomActor::of('account', self::ACCOUNT);
            $space = SpaceId::from('forum');
            $channel = $tenant->runFor($platform, function () use ($actor, $space) {
                $channel = app(Channels::class)->create(new CreateChannel('forum_topic', $actor, $space))->id;
                $this->artisan('chatom:relay', ['--expect-tenant' => 'platform:installation'])->assertSuccessful();

                return $channel;
            });
            $names = app(ChannelNamer::class);
            $chat = $tenant->runFor($platform, fn () => 'private-'.$names->channel($space, $channel->value));
            $feed = $tenant->runFor($school, fn () => 'private-'.$names->user($actor));
            $peer = $fixture->connect();
            foreach ([[$chat, $platform], [$feed, $school]] as [$name, $scope]) {
                self::assertSame(403, $this->authorize($secret, $peer->id, $name, $foreign)->status);
                self::assertSame(403, $this->authorize($secret, $peer->id, $name, $scope, 'denied')->status);
                $response = $this->authorize($secret, $peer->id, $name, $scope);
                self::assertSame(200, $response->status, json_encode($response->body));
                $auth = $response->body['data']->result;
                self::assertSame($fixture->signature($peer->id.':'.$name), $auth['auth']);
                $peer->subscribe($name, $auth);
            }

            config(['broadcasting.default' => 'reverb']);
            $message = $tenant->runFor($platform, function () use ($channel, $actor, $space) {
                $message = app(Messages::class)->send(SendMessage::text($channel, $actor, 'Chatom via Reverb', $space));
                $this->artisan('chatom:relay', ['--expect-tenant' => 'platform:installation'])->assertSuccessful();

                return $message;
            });
            self::assertSame($message->message->id->value, $peer->expect('chatom.message.created', $chat)['data']['id']);

            $tenant->runFor($school, function () use ($surface, $peer, $feed): void {
                $post = $this->publish(app(OperationHandles::class)->forSurface($surface));
                PostMeta::factory()->create(['school_id' => self::SCHOOL, 'sockit_post_ref' => $post->id]);
                $this->artisan('sockit:relay', ['--panel' => 'edufy.social', '--once' => true])->assertSuccessful();
                $event = DB::table('msg_bridge_events')->where('event', 'posts.published')->sole();
                self::assertSame('delivered', $event->status);
                self::assertSame($event->event_id, $peer->expect('posts.published', $feed)['event_id']);
                self::assertSame(0, $this->commerceCalls);
            });
        } finally {
            $fixture->stop();
        }
    }

    public function test_forum_comment_is_denied_when_viewer_membership_is_revoked_during_prescreening(): void
    {
        $this->database();
        $surface = $this->installSurface();
        app(TenantContext::class)->runFor(new TenantKey('school', self::SCHOOL), function () use ($surface): void {
            $handle = app(OperationHandles::class)->forSurface($surface);
            $post = $this->publish($handle);
            $forum = app(SocKitChatomForumDiscussionBridge::class);
            $checks = $this->moderationCalls;
            $this->revokeContourDuringPrescreen = true;

            try {
                $forum->comment($handle, $post, 'Comment while access changes');
                self::fail('Forum accepted a comment after viewer membership was revoked.');
            } catch (AuthorizationException $error) {
                self::assertSame('forum.parent_not_visible', $error->getMessage());
            }

            self::assertFalse($this->inContour);
            self::assertSame($checks + 1, $this->moderationCalls);
            self::assertSame(0, DB::table('chatom_forum_topics')->count());
            self::assertSame(0, $this->commerceCalls);
        });
    }

    public function test_reverb_waits_for_bridge_metadata_and_suppresses_failed_ingestion(): void
    {
        $this->database();
        $surface = $this->installSurface();
        $broadcasts = $this->createMock(BroadcastManager::class);
        $broadcasts->expects(self::never())->method('connection');
        $this->app->instance(BroadcastManager::class, $broadcasts);
        $bridge = $this->createMock(BridgeEventIngestor::class);
        $this->app->instance(BridgeEventIngestor::class, $bridge);

        app(TenantContext::class)->runFor(new TenantKey('school', self::SCHOOL), function () use ($surface, $bridge): void {
            $handle = app(OperationHandles::class)->forSurface($surface);
            $outbox = DB::connection('community')->table('soc_outbox');
            $this->publish($handle);
            $pending = $outbox->sole()->event_id;

            $this->artisan('sockit:relay', ['--panel' => 'edufy.social', '--once' => true])->assertExitCode(1);
            $delivery = (clone $outbox)->where('event_id', $pending)->sole()->deliveries;
            $state = json_decode($delivery, true, flags: JSON_THROW_ON_ERROR)['edufy.messenger'];
            self::assertSame('retry', $state['status']);
            self::assertSame('bridge.metadata_pending', $state['reason']);

            $post = $this->publish($handle);
            $meta = PostMeta::factory()->create(['school_id' => self::SCHOOL, 'sockit_post_ref' => $post->id]);
            $failed = (clone $outbox)->where('event_id', '<>', $pending)->sole()->event_id;
            $bridge->expects(self::once())->method('ingest')->with(self::callback(
                static fn (BridgeEventEnvelope $event) => $event->eventId === $failed && $event->subjectPublicId === $meta->id,
            ))->willReturn(BridgeIngestResult::Failed);

            $this->artisan('sockit:relay', ['--panel' => 'edufy.social', '--once' => true])->assertExitCode(1);
            $delivery = (clone $outbox)->where('event_id', $failed)->sole()->deliveries;
            $state = json_decode($delivery, true, flags: JSON_THROW_ON_ERROR)['edufy.messenger'];
            self::assertSame('quarantine', $state['status']);
            self::assertSame('bridge.conflict', $state['reason']);
        });
    }

    public function test_cache_isolated_by_tenant_actor_beneficiary_surface_and_context(): void
    {
        $port = app(CommunityEntitlementsPort::class);
        $key = [self::SCHOOL, self::ACCOUNT, 'school:'.self::SCHOOL, 'edufy.club', 'school_lesson'];
        $evaluate = static fn (array $identity): bool => $port->checkMany(...$identity)[CommunityEntitlementDecision::SOCIAL]->allows('clubs_enabled');
        self::assertTrue($evaluate($key));
        $this->paid = false;
        foreach ([self::FOREIGN_SCHOOL, CallContext::uuid(), 'student:'.CallContext::uuid(), 'edufy.subject', 'home_homework'] as $index => $dimension) {
            self::assertFalse($evaluate(array_replace($key, [$index => $dimension])), 'cache dimension '.$index);
        }
        self::assertTrue($evaluate($key));
        self::assertSame(6, $this->commerceCalls);
        $this->travel(31)->seconds();
        self::assertFalse($evaluate($key));
        self::assertSame(7, $this->commerceCalls);
    }

    private function database(): void
    {
        config(['messenger.chatom.enabled' => true]);
        $this->app->register(MessengerChatomServiceProvider::class);
        $this->artisan('migrate:fresh')->assertSuccessful();
        $principal = new PrincipalUser(self::ACCOUNT, 'community', 1, 1, now()->addMinute()->toAtomString(),
            ['type' => 'audience', 'owner' => 'community', 'id' => null, 'purpose' => 'principal']);
        $resolver = $this->createStub(PrincipalResolver::class);
        $resolver->method('resolve')->willReturn($principal);
        $this->app->instance(PrincipalResolver::class, $resolver);
        Auth::forgetGuards();
        $accounts = $this->createStub(AccountFacts::class);
        $accounts->method('exists')->willReturn(true);
        $this->app->instance(AccountFacts::class, $accounts);
        $ages = $this->createStub(StudentAgeReader::class);
        $ages->method('ageBand')->willReturn(\Social\Application\Ports\Identity\AgeBand::Adult);
        $this->app->instance(StudentAgeReader::class, $ages);
        $members = $this->createStub(SchoolMembershipReader::class);
        $members->method('inSchool')->willReturn(new SchoolMembershipData(false, false, ['admin'], []));
        $this->app->instance(SchoolMembershipReader::class, $members);
        $moderation = $this->wire('moderation', function (array $input): array {
            $this->moderationCalls++;
            self::assertSame(self::SCHOOL, $input['payload']['school_id']);
            if ($this->revokeContourDuringPrescreen) {
                $this->inContour = false;
            }

            return ['prescreen_id' => (string) Str::uuid7(), 'held_id' => null,
                'verdict' => $this->moderationAllows ? 'allowed' : 'rejected', 'status' => 'active',
                'complete' => true, 'current' => true, 'object_revision' => 1, 'policy_version' => 1, 'revision' => 1, 'reasons' => []];
        });
        $this->app->instance(ContentSafety::class, new EdufySocKitContentSafety($moderation));
    }

    private function feature(array $attributes): array
    {
        return ['outcome' => 'allow', 'reason' => 'covered', 'evaluated_attributes' => $attributes, 'meter_policy_ref' => null];
    }

    private function wire(string $owner, callable $result): WireClient
    {
        $catalog = new ContractCatalog(dirname(base_path(), 2).'/contracts');
        $http = new Client(['handler' => static function ($request) use ($result) {
            foreach (DB::getConnections() as $connection) {
                self::assertSame(0, $connection->transactionLevel());
            }
            $envelope = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
            $data = $result($envelope);

            return Create::promiseFor($data === null ? new Response(503) : new Response(200, [], json_encode([
                'operation_id' => $envelope['operation_id'], 'status' => 'done', 'revision' => null, 'data' => ['result' => $data],
            ], JSON_THROW_ON_ERROR)));
        }]);

        return new WireClient($catalog, new OwnerEndpoint('community', $owner, 'http://owner.test', str_repeat('t', 32), true), http: $http);
    }

    private function actor(AgeBand $age = AgeBand::Adult): ActorContext
    {
        return new ActorContext(new ActorRef('account', self::ACCOUNT), ActorKind::Person, new InstallationRef(self::SCHOOL), $age, ContextProvenance::Http);
    }

    private function surface(string $kind, string $school = self::SCHOOL): SurfaceRef
    {
        return new SurfaceRef(new PanelId('edufy.social'), new SurfaceKindId($kind), new HostEntityRef('school', $school), new Incarnation(1));
    }

    private function installSurface(string $kind = 'edufy.tenant-default'): SurfaceRef
    {
        $surface = $this->surface($kind);
        DB::connection('community')->table('soc_surface_instances')->insert([
            'id' => (string) Str::uuid7(), 'panel' => $surface->panel->value, 'kind' => $surface->kind->value, 'host_type' => 'school',
            'installation' => self::SCHOOL, 'host_key' => self::SCHOOL, 'incarnation' => 1, 'lifecycle' => 'live',
            'revision' => 1, 'privacy_generation' => 1, 'source_generation' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $surface;
    }

    private function publish(OperationHandle $handle): ResourceRef
    {
        $posts = app(Posts::class);
        $post = new PostCommand($handle->surface, 'School news', AudienceSpec::direct($handle->actor->actor), true);
        $result = $posts->create($handle, $post, $this->command($handle, 'posts.create', $posts->digest($handle, $post)));
        self::assertTrue($result->isPublished(), $result->operation->problem?->value ?? 'Missing published post');

        return $result->operation->resource;
    }

    private function chat(): array
    {
        $actor = ChatomActor::of('account', self::ACCOUNT);
        $space = SpaceId::from('default');
        $channel = app(Channels::class)->create(new CreateChannel('edufy_group', $actor, $space))->id;

        return [$actor, $channel, $space];
    }

    private function voiceDocument(): MessageDocument
    {
        return new MessageDocument(1, [[
            'type' => 'extension',
            'attrs' => ['ext' => 'chatom.voice-message', 'instanceId' => 'voice-note', 'version' => 1,
                'fallbackText' => 'Voice message', 'data' => ['attachmentIndex' => 0]],
        ]]);
    }

    private function pollDocument(): MessageDocument
    {
        return new MessageDocument(1, [[
            'type' => 'extension',
            'attrs' => [
                'ext' => 'chatom.poll', 'instanceId' => 'study-time', 'version' => 1, 'fallbackText' => 'Study time poll',
                'data' => ['question' => 'When should we study?', 'options' => [
                    ['id' => 'morning', 'label' => 'Morning'],
                    ['id' => 'afternoon', 'label' => 'Afternoon'],
                ]],
            ],
        ]]);
    }

    private function command(OperationHandle $handle, string $action, PayloadDigest $digest, ?Revision $revision = null): CommandEnvelope
    {
        return new CommandEnvelope(new CommandKey((string) Str::uuid7()),
            new CommandNamespace($handle->actor->installation, $handle->surface->panel, 'edufy.social', $action), $digest, $revision);
    }

    private function authorize(string $secret, string $socket, string $channel, TenantKey $scope, string $credential = 'allowed'): WireResponse
    {
        $context = new CallContext(CallContext::uuid(), CallContext::uuid(),
            ['type' => $scope->type, 'owner' => 'community', 'id' => $scope->id, 'purpose' => 'realtime.authorize_channel'], actorCredential: $credential);
        $tenant = $scope->type.':'.($scope->id ?? 'installation');

        return app(WireKernel::class)->handle('POST', '/internal/v1/realtime/authorize-channel', ['authorization' => 'Bearer '.$secret],
            json_encode($context->envelope(['tenant_key' => $tenant, 'socket_id' => $socket, 'channel_name' => $channel], false), JSON_THROW_ON_ERROR));
    }
}
