<?php

declare(strict_types=1);

namespace Messenger;

use AgenTools\Bot\LoqumVoiceClient;
use AgenTools\Ports\VoicePluginPort;
use Closure;
use Edufy\Kernel\Lifecycle\LifecycleRegistrar;
use Edufy\Kernel\Lifecycle\RetentionReaderRegistrar;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantSqlCarrierPolicies;
use Edufy\Kernel\Tenancy\TenantSqlOwnerExemptions;
use Edufy\Runtime\Auth\PrincipalDirectory;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Runtime\ServiceCatalog;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\PrincipalClient;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Server\HandlerRegistry;
use Illuminate\Broadcasting\Broadcasters\PusherBroadcaster;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Cache\Repository;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Foundation\CachesRoutes;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\ServiceProvider;
use Laravel\Reverb\Servers\Reverb\Console\Commands\RestartServer;
use Laravel\Reverb\Servers\Reverb\Console\Commands\StartServer;
use Messenger\Application\Ports\Identity\AccountFacts;
use Messenger\Application\Ports\Identity\ParentRelationshipReader;
use Messenger\Application\Ports\Identity\StudentAgeReader;
use Messenger\Application\Ports\Moderation\ActiveComplaintReader;
use Messenger\Application\Ports\Moderation\HeldMessageReports;
use Messenger\Application\Ports\Moderation\PrescreenGate;
use Messenger\Application\Ports\Platform\LifecycleSchoolDirectory;
use Messenger\Application\Ports\Platform\SettingsPort;
use Messenger\Application\Ports\Platform\TombstoneRetention;
use Messenger\Application\Ports\School\ClassStudentReader;
use Messenger\Application\Ports\School\ClassTeachingReader;
use Messenger\Application\Ports\School\ClubLeadership;
use Messenger\Application\Ports\School\ClubMembershipReader;
use Messenger\Application\Ports\School\JournalStudentReader;
use Messenger\Application\Ports\School\SchoolClassReader;
use Messenger\Application\Ports\School\SchoolMembershipReader;
use Messenger\Application\Realtime\RealtimeAlertPublisher;
use Messenger\Application\Realtime\SweepRealtimePublishIntents;
use Messenger\Application\Voice\ProjectVoiceTranscriptPlayout;
use Messenger\Contracts\Voice\VoiceTranscriptPlayoutPort;
use Messenger\Contracts\Voice\VoiceTranscriptPlayoutReceipt;
use Messenger\Domain\Models\BridgeEvent;
use Messenger\Domain\Models\ChannelMeta;
use Messenger\Domain\Models\HeldMessage;
use Messenger\Domain\Models\ModerationRecord;
use Messenger\Infrastructure\Clients\Identity\HttpAccountFacts;
use Messenger\Infrastructure\Clients\Identity\HttpParentRelationshipReader;
use Messenger\Infrastructure\Clients\Identity\HttpStudentAgeReader;
use Messenger\Infrastructure\Clients\Identity\IdentityPrincipals;
use Messenger\Infrastructure\Clients\Moderation\HttpActiveComplaintReader;
use Messenger\Infrastructure\Clients\Moderation\HttpHeldMessageReports;
use Messenger\Infrastructure\Clients\Moderation\HttpPrescreenGate;
use Messenger\Infrastructure\Clients\Platform\HttpAcknowledgedLifecycleSchoolDirectory;
use Messenger\Infrastructure\Clients\School\HttpClubReaders;
use Messenger\Infrastructure\Clients\School\HttpSchoolCoreReaders;
use Messenger\Infrastructure\Erasure\MessengerErasureHandler;
use Messenger\Infrastructure\Lifecycle\BridgeEventRetentionPolicy;
use Messenger\Infrastructure\Lifecycle\ChannelMetaRetentionPolicy;
use Messenger\Infrastructure\Lifecycle\HeldMessageRetentionPolicy;
use Messenger\Infrastructure\Lifecycle\MessengerRetentionHoldReader;
use Messenger\Infrastructure\Lifecycle\ModerationRecordRetentionPolicy;
use Messenger\Infrastructure\MessengerServiceBindings;
use Messenger\Infrastructure\Realtime\RedisReverbAlertPublisher;
use Messenger\Infrastructure\Settings\PolicySnapshotSettings;
use Messenger\Infrastructure\Tenancy\MessengerTenantSqlExemption;
use Messenger\Infrastructure\Unavailable\PlatformTombstoneRetention;
use Messenger\Presentation\Http\Middleware\BlockPackageRoutes;
use Messenger\Presentation\Http\VoiceInteractiveAckController;
use Messenger\Presentation\Internal\MessengerVisibilityHandler;
use Messenger\Presentation\Internal\RealtimeAlertHandlers;
use Messenger\Presentation\Internal\RealtimeChannelAuthHandlers;
use RuntimeException;

// Contracts is the only public module surface. Neighbor modules depend on Contracts,
// not this module's Application. Operations are verb+object without an Action suffix; Services stay internal.
final class MessengerServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(Contracts\Bridge\BridgeEventIngestor::class, Infrastructure\Bridge\BridgeInboxAdapter::class);
        $this->app->scoped(Contracts\CommunityEntitlementsPort::class, Infrastructure\Clients\Commerce\HttpCommunityEntitlementsClient::class);
        $this->app->when(Infrastructure\Clients\Commerce\HttpCommunityEntitlementsClient::class)
            ->needs(Closure::class)->give(fn (): Closure => $this->commerceClient(...));
        $this->mergeConfigFrom(dirname(__DIR__).'/config/ai.php', 'messenger.ai');
        $this->app->bind(Application\Ports\Ai\TranscriptAuthority::class, Infrastructure\Clients\Ai\HttpTranscriptAuthority::class);
        $this->mergeConfigFrom(dirname(__DIR__).'/config/files.php', 'messenger.files');
        $this->app->bind(Application\Ports\Files\FileReferenceVisibility::class, Infrastructure\Clients\Files\HttpFileReferenceVisibility::class);
        $this->app->register(Infrastructure\Chatom\TranscriptContentServiceProvider::class);
        $this->mergeConfigFrom(dirname(__DIR__).'/config/lifecycle-school-directory.php', 'messenger.lifecycle_school_directory');
        $this->registerUnavailableAdapters();
        $modulePath = dirname(__DIR__);
        $this->mergeConfigFrom(path: $modulePath.'/config/messenger.php', key: 'messenger');
        $this->mergeConfigFrom(path: $modulePath.'/config/chatom.php', key: 'chatom');

        MessengerServiceBindings::register(app: $this->app);

        if (config('messenger.chatom.enabled') === true) {
            $this->app->register(Infrastructure\Chatom\MessengerChatomServiceProvider::class);
            if (config('messenger.chatom.bridge_enabled') === true) {
                $this->app->register(Infrastructure\Chatom\EdufyChatomBridgeServiceProvider::class);
            }
        }
        $this->registerRealtime();
        $this->registerVoice();
        $this->app->afterResolving('community.wire.handlers', function (HandlerRegistry $handlers): void {
            $handlers->bind('community.visibility.check', fn ($request) => $this->app->make(MessengerVisibilityHandler::class)->check($request));
        });
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            // Reverb reads and writes its process-wide restart signal using the default cache.
            foreach ([StartServer::class, RestartServer::class] as $commandClass) {
                $this->app->bindMethod([$commandClass, 'handle'], static function (StartServer|RestartServer $command): void {
                    $previous = config('cache.default');
                    config(['cache.default' => 'central']);
                    try {
                        $command->handle();
                    } finally {
                        config(['cache.default' => $previous]);
                    }
                });
            }
            Artisan::command('community:realtime:dispatch-alerts', function (): void {
                app(SweepRealtimePublishIntents::class)->sweep();
            });
        }
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->command('community:realtime:dispatch-alerts')->everyMinute()->withoutOverlapping();
        });

        // Review A F1 / owner decision R1: this owner's tenant SQL rules, read by the generic runtime guard.
        $this->app->make(TenantSqlOwnerExemptions::class)->register(new MessengerTenantSqlExemption);
        $this->app->make(TenantSqlCarrierPolicies::class)->nullableSchoolScope(self::class, 'msg_channel_meta', 'msg_moderation_records', 'msg_policies');
        $modulePath = dirname(__DIR__);

        if (is_file($modulePath.'/routes.php')) {
            $this->loadRoutesFrom($modulePath.'/routes.php');
        }

        if ($this->voiceEnabled() && ! ($this->app instanceof CachesRoutes && $this->app->routesAreCached())) {
            $this->app->make(Router::class)
                ->post('/api/v1/messenger/voice/{sessionId}/interactive/ack', VoiceInteractiveAckController::class)
                ->middleware('auth:principal');
        }

        if (is_dir($modulePath.'/database/migrations')) {
            $this->loadMigrationsFrom($modulePath.'/database/migrations');
        }

        $this->app->make(abstract: Router::class)
            ->aliasMiddleware(name: 'messenger.block_chatom_routes', class: BlockPackageRoutes::class);

        $registry = $this->app->make(LifecycleRegistrar::class);
        $this->app->make(RetentionReaderRegistrar::class)->register(id: 'community.messenger.retention_hold', readerClass: MessengerRetentionHoldReader::class, factory: fn () => $this->app->make(MessengerRetentionHoldReader::class));
        $registry->register(model: ChannelMeta::class, policy: ChannelMetaRetentionPolicy::class);
        $registry->register(model: HeldMessage::class, policy: HeldMessageRetentionPolicy::class);
        $registry->register(model: ModerationRecord::class, policy: ModerationRecordRetentionPolicy::class);
        $registry->register(model: BridgeEvent::class, policy: BridgeEventRetentionPolicy::class);
        $registry->registerErasure(
            contour: 'msg_host',
            handler: MessengerErasureHandler::class,
            models: [ChannelMeta::class, HeldMessage::class, ModerationRecord::class, BridgeEvent::class],
        );
    }

    private function voiceEnabled(): bool
    {
        return config('messenger.voice_playout_enabled', env('MESSENGER_VOICE_PLAYOUT_ENABLED', false)) === true;
    }

    private function registerVoice(): void
    {
        $this->app->scoped(ProjectVoiceTranscriptPlayout::class);
        if (! $this->voiceEnabled()) {
            $this->app->bindIf(VoiceTranscriptPlayoutPort::class, Infrastructure\Unavailable\Domain\UnavailableVoiceTranscriptPlayout::class);

            return;
        }

        if (config('auth.guards.principal') === null) {
            config(['auth.guards.principal' => ['driver' => 'principal'], 'auth.principal_audience' => 'community']);
        }
        $this->app->scopedIf(VoicePluginPort::class, static function (): VoicePluginPort {
            if (! class_exists(LoqumVoiceClient::class)) {
                $client = base_path('../../.private/agentools-platform/packages/agentools-bot/src/LoqumVoiceClient.php');
                if (! is_file($client)) {
                    throw new CapabilityUnavailable('community.messenger.voice_transcript_playout', 'community', 'voice_client_unavailable');
                }
                require_once $client;
            }

            $url = config('messenger.loqum.url', env('AICORE_LOQUM_URL'));
            $credential = config('messenger.loqum.credential', env('AICORE_LOQUM_CREDENTIAL'));
            if (! is_string($url) || ! is_string($credential)) {
                throw new CapabilityUnavailable('community.messenger.voice_transcript_playout', 'community', 'voice_configuration_incomplete');
            }

            return new LoqumVoiceClient($url, $credential);
        });
        $this->app->scopedIf(VoiceTranscriptPlayoutPort::class, fn () => self::voicePlayout($this->app->make(Repository::class)));
    }

    /** Serialize updates to the same projection across HTTP requests and workers. */
    private static function voicePlayout(Repository $cache): VoiceTranscriptPlayoutPort
    {
        return new class($cache) implements VoiceTranscriptPlayoutPort
        {
            public function __construct(private readonly Repository $cache) {}

            public function projectVoiceTurnTranscript(
                string $schoolId, string $channelRef, string $sessionId, string $utteranceId, string $turnId,
                string $plannedText, array $displayedCodepointRanges, array $playedMsRanges, ?int $interruptedAtMs,
                int $generationEpoch, int $closureRevision,
            ): VoiceTranscriptPlayoutReceipt {
                $key = $this->key($schoolId, $channelRef, $sessionId, $utteranceId);

                return $this->update($key, static function (?VoiceTranscriptPlayoutReceipt $prior) use (
                    $channelRef, $sessionId, $utteranceId, $turnId, $plannedText, $displayedCodepointRanges,
                    $playedMsRanges, $interruptedAtMs, $generationEpoch, $closureRevision,
                ): VoiceTranscriptPlayoutReceipt {
                    if ($prior?->revoked) {
                        throw new RuntimeException('cannot_project_revoked_voice_utterance');
                    }
                    if ($prior !== null && ($prior->turnId !== $turnId || $prior->generationEpoch !== $generationEpoch
                        || $prior->plannedText !== $plannedText || $prior->closureRevision !== $closureRevision
                        || $prior->status === 'barge_in_cut')) {
                        throw new RuntimeException('voice_projection_conflict');
                    }

                    return new VoiceTranscriptPlayoutReceipt(
                        'projected', $channelRef, $sessionId, $utteranceId, $turnId, $plannedText, null, 'unknown',
                        $displayedCodepointRanges, $playedMsRanges, $interruptedAtMs, $generationEpoch,
                        $closureRevision, replayed: $prior !== null,
                    );
                });
            }

            public function applyBargeInOrRevokeCut(
                string $schoolId, string $channelRef, string $sessionId, string $utteranceId, string $reason,
                ?int $interruptedAtMs, int $expectedClosureRevision,
            ): VoiceTranscriptPlayoutReceipt {
                $key = $this->key($schoolId, $channelRef, $sessionId, $utteranceId);

                return $this->update($key, static function (?VoiceTranscriptPlayoutReceipt $prior) use (
                    $expectedClosureRevision, $interruptedAtMs, $reason,
                ): VoiceTranscriptPlayoutReceipt {
                    if ($prior === null || $prior->revoked || $prior->closureRevision !== $expectedClosureRevision) {
                        throw new RuntimeException('closure_revision_fence_mismatch');
                    }
                    $revoke = $reason !== 'barge_in_interrupted';
                    $cut = $interruptedAtMs ?? $prior->interruptedAtMs;
                    $played = [];
                    foreach ($prior->playedMsRanges as $range) {
                        if ($cut === null || $range['start'] < $cut) {
                            $played[] = ['start' => $range['start'], 'end' => min($cut ?? $range['end'], $range['end'])];
                        }
                    }

                    return new VoiceTranscriptPlayoutReceipt(
                        $revoke ? 'revoked' : 'barge_in_cut', $prior->channelRef, $prior->sessionId, $prior->utteranceId,
                        $prior->turnId, $revoke ? '' : $prior->plannedText, null, 'unknown',
                        $revoke ? [] : $prior->displayedCodepointRanges, $revoke ? [] : $played, $cut,
                        $prior->generationEpoch, $expectedClosureRevision + 1, $revoke, $revoke ? $reason : null,
                    );
                });
            }

            private function key(string ...$parts): string
            {
                return 'messenger:voice:'.hash('sha256', json_encode($parts, JSON_THROW_ON_ERROR));
            }

            /** @param Closure(?VoiceTranscriptPlayoutReceipt): VoiceTranscriptPlayoutReceipt $change */
            private function update(string $key, Closure $change): VoiceTranscriptPlayoutReceipt
            {
                return $this->cache->withoutOverlapping($key.':lock', function () use ($key, $change): VoiceTranscriptPlayoutReceipt {
                    $prior = $this->cache->get($key);
                    if ($prior !== null && ! $prior instanceof VoiceTranscriptPlayoutReceipt) {
                        throw new RuntimeException('invalid_voice_projection');
                    }
                    $receipt = $change($prior);
                    if (! $this->cache->put($key, $receipt, 86400)) {
                        throw new RuntimeException('voice_projection_write_failed');
                    }

                    return $receipt;
                }, 10);
            }
        };
    }

    private function registerRealtime(): void
    {
        $this->app->bind(RealtimeAlertPublisher::class, RedisReverbAlertPublisher::class);
        $this->app->bindIf(PrincipalDirectory::class, function (): PrincipalDirectory {
            $wire = $this->identityClient();

            return new Infrastructure\Chatom\HttpPrincipalDirectory(new PrincipalClient($wire), $wire);
        });

        $grants = config('community.wire.credentials', []);
        foreach ([
            'notifications' => 'community.realtime.publish_alert',
            'student' => 'community.realtime.authorize_channel',
            'admin' => 'community.realtime.authorize_channel',
        ] as $caller => $operation) {
            $hash = config('reverb.wire_callers.'.$caller);
            if (is_string($hash) && $hash !== '') {
                $grants[] = ['caller' => $caller, 'sha256' => $hash, 'operations' => [$operation]];
            }
        }
        config(['community.wire.credentials' => $grants]);

        $this->app->afterResolving('community.wire.handlers', function (HandlerRegistry $handlers): void {
            $handlers->bind('community.realtime.authorize_channel', fn ($request) => $this->app->make(RealtimeChannelAuthHandlers::class)->authorize($request));
            $handlers->bind('community.realtime.publish_alert',
                fn ($request) => $this->app->make(RealtimeAlertHandlers::class)->publish($request),
                static fn ($request): string => 'service:'.$request->caller->service);
        });

        $this->callAfterResolving(BroadcastManager::class, static function (BroadcastManager $manager): void {
            $manager->extend('reverb', fn ($app, array $config) => new class($manager->pusher($config)) extends PusherBroadcaster
            {
                public function broadcast(array $channels, $event, array $payload = []): void
                {
                    $channels = $this->formatChannels($channels);
                    $nativeChannels = array_values(array_filter($channels,
                        static fn (string $channel): bool => preg_match('/\A(?:private-|presence-)(?:chatom\.tenant\.|edufy\.alerts\.)[A-Za-z0-9_:@.~-]+\z/', $channel) === 1
                            && strpbrk($channel, ':~') !== false));
                    $standardChannels = array_values(array_diff($channels, $nativeChannels));
                    if ($standardChannels !== []) {
                        parent::broadcast($standardChannels, $event, $payload);
                    }
                    $socket = $payload['socket'] ?? null;
                    unset($payload['socket']);

                    // Chatom's frozen channel names contain ":" and "~", which the Pusher SDK's trigger() rejects.
                    // Reverb accepts them over the same signed /events API.
                    foreach (array_chunk($nativeChannels, 100) as $batch) {
                        $message = ['name' => $event, 'channels' => $batch, 'data' => json_encode($payload, JSON_THROW_ON_ERROR)];
                        if ($socket !== null) {
                            $message['socket_id'] = $socket;
                        }
                        $this->pusher->post('/events', json_encode($message, JSON_THROW_ON_ERROR));
                    }
                }
            });
        });
    }

    /** Dedicated ACK read credential; no inventory or deletion authority. */
    private function acknowledgedSchoolDirectory(): HttpAcknowledgedLifecycleSchoolDirectory
    {
        $capability = 'community.platform.lifecycle_school_directory.read';
        $url = config('messenger.lifecycle_school_directory.url');
        $parts = is_string($url) ? parse_url($url) : false;
        $credential = config('messenger.lifecycle_school_directory.credential');
        $secret = is_array($credential) ? ($credential['secret'] ?? null) : null;

        if (config('messenger.lifecycle_school_directory.enabled') !== true
            || ! is_string($url) || filter_var($url, FILTER_VALIDATE_URL) === false
            || ! is_array($parts) || ! in_array($parts['scheme'] ?? null, ['http', 'https'], true)
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || preg_match('/[\x00-\x20\x7f]/', $url) !== 0
            || ! is_string($secret) || preg_match('/\A[A-Za-z0-9._~+\/-]{32,}={0,2}\z/', $secret) !== 1
            || $secret === getenv('COMMUNITY_PLATFORM_CREDENTIAL')
            || ($credential['caller'] ?? null) !== 'community' || ($credential['owner'] ?? null) !== 'platform'
            || ($credential['operations'] ?? null) !== ['platform.lifecycle_school_directory.read']) {
            throw new CapabilityUnavailable($capability, 'community', 'ack_directory_configuration_incomplete');
        }
        ServiceCatalog::requireCapability($capability, 'community');

        if ((ServiceCatalog::read('capabilities.json')['capabilities'][$capability]['owner'] ?? null) !== 'community') {
            throw new CapabilityUnavailable($capability, 'community', 'ack_directory_approval_owner_mismatch');
        }

        return new HttpAcknowledgedLifecycleSchoolDirectory($this->app->make(WireClient::class, [
            'catalog' => new ContractCatalog($this->moderationContractsDir()),
            'endpoint' => new OwnerEndpoint('community', 'platform', $url, $secret, testing: $this->app->environment('local', 'testing')),
        ]), static fn (string $purpose): CallContext => new CallContext(CallContext::uuid(), CallContext::uuid(), [
            'type' => 'platform', 'owner' => 'platform', 'id' => null, 'purpose' => $purpose,
        ]));
    }

    private function registerUnavailableAdapters(): void
    {
        $this->app->bind(ClubLeadership::class, fn (): ClubLeadership => $this->schoolClubReaders());
        $this->app->bind(ClubMembershipReader::class, fn (): ClubMembershipReader => $this->schoolClubReaders());
        $this->app->bind(JournalStudentReader::class, fn (): JournalStudentReader => new HttpSchoolCoreReaders($this->schoolClient(), $this->schoolContext()));
        $this->app->bind(ParentRelationshipReader::class, fn (): ParentRelationshipReader => new HttpParentRelationshipReader($this->identityClient(), static fn (string $purpose): CallContext => new CallContext(CallContext::uuid(), CallContext::uuid(), ['type' => 'platform', 'owner' => 'identity', 'id' => null, 'purpose' => $purpose])));
        $this->app->scoped(IdentityPrincipals::class, fn (): IdentityPrincipals => new IdentityPrincipals($this->identityClient()));
        $this->app->bind(SchoolMembershipReader::class, fn (): SchoolMembershipReader => new HttpSchoolCoreReaders($this->schoolClient(), $this->schoolContext()));
        $this->app->bind(StudentAgeReader::class, HttpStudentAgeReader::class);
        $this->app->bind(ClassTeachingReader::class, fn (): ClassTeachingReader => new HttpSchoolCoreReaders($this->schoolClient(), $this->schoolContext()));
        $this->app->bind(ClassStudentReader::class, fn (): ClassStudentReader => new HttpSchoolCoreReaders($this->schoolClient(), $this->schoolContext()));
        $this->app->bind(SchoolClassReader::class, fn (): SchoolClassReader => new HttpSchoolCoreReaders($this->schoolClient(), $this->schoolContext()));
        $this->app->bind(SettingsPort::class, PolicySnapshotSettings::class);
        $this->app->bind(PrescreenGate::class, fn (): PrescreenGate => new HttpPrescreenGate($this->moderationClient(), $this->moderationContext()));
        $this->app->bind(LifecycleSchoolDirectory::class, fn (): LifecycleSchoolDirectory => $this->acknowledgedSchoolDirectory());
        $this->app->bind(ActiveComplaintReader::class, fn (): ActiveComplaintReader => new HttpActiveComplaintReader($this->moderationClient(), $this->moderationContext(), $this->app->make(TenantContext::class)));
        $this->app->bind(TombstoneRetention::class, PlatformTombstoneRetention::class);
        $this->app->bind(AccountFacts::class, HttpAccountFacts::class);
        $this->app->bind(HeldMessageReports::class, fn (): HeldMessageReports => new HttpHeldMessageReports($this->moderationClient(), $this->moderationContext()));
        $this->app->bindIf(Contracts\ChatomDriverQualificationPort::class, Infrastructure\Unavailable\Domain\UnavailableChatomDriverQualification::class);
        $this->app->bindIf(Contracts\AssistantTranscriptBridgePort::class, Infrastructure\Unavailable\Domain\UnavailableAssistantTranscriptBridge::class);
        $this->app->bindIf(Contracts\TextJourneyTranscriptPort::class,
            config('messenger.chatom.enabled') === true && env('MESSENGER_TEXT_JOURNEY_ENABLED', false) === true
                ? Infrastructure\Chatom\DatabaseTextJourneyTranscript::class
                : Infrastructure\Unavailable\Domain\UnavailableTextJourneyTranscript::class);
        $this->app->bindIf(Contracts\TextJourneySafetyMatrixPort::class, Infrastructure\Unavailable\Domain\UnavailableTextJourneySafetyMatrix::class);
        $this->app->scoped(Application\ChatTranscript\QualifyChatomDriver::class, Application\ChatTranscript\QualifyChatomDriver::class);
        $this->app->scoped(Application\ChatTranscript\DeliverAssistantTranscriptReply::class, Application\ChatTranscript\DeliverAssistantTranscriptReply::class);
        $this->app->scoped(Application\ChatTranscript\CoordinateTextJourneyTranscript::class, Application\ChatTranscript\CoordinateTextJourneyTranscript::class);
        $this->app->scoped(Application\ChatTranscript\QualifyTextJourneySafety::class, Application\ChatTranscript\QualifyTextJourneySafety::class);
    }

    private function commerceClient(): ?WireClient
    {
        $url = getenv('COMMUNITY_COMMERCE_URL');
        $secret = getenv('COMMUNITY_COMMERCE_CREDENTIAL');
        if (! is_string($url) || $url === '' || ! is_string($secret) || strlen($secret) < 32) {
            return null;
        }

        return new WireClient(
            new ContractCatalog($this->moderationContractsDir()),
            new OwnerEndpoint('community', 'commerce', $url, $secret, $this->app->environment('local', 'testing')),
        );
    }

    /** School club readers (COMMUNITY_SCHOOL_URL/_CREDENTIAL); an unset endpoint fails closed in production. */
    private function schoolClient(): WireClient
    {
        $secret = getenv('COMMUNITY_SCHOOL_CREDENTIAL');
        $url = getenv('COMMUNITY_SCHOOL_URL');
        $testing = ! $this->app->environment('production');

        if (! is_string($url) || $url === '' || ! is_string($secret) || strlen($secret) < 32) {
            if (! $testing) {
                throw new CapabilityUnavailable('community.school', 'school', 'wire:unavailable:not_applied');
            }
            $url = 'http://127.0.0.1:9';
            $secret = str_repeat('a', 32);
        }

        return new WireClient(new ContractCatalog($this->moderationContractsDir()), new OwnerEndpoint('community', 'school', $url, $secret, $testing));
    }

    private function identityClient(): WireClient
    {
        $secret = getenv('COMMUNITY_IDENTITY_CREDENTIAL');
        $url = getenv('COMMUNITY_IDENTITY_URL');
        $testing = ! $this->app->environment('production');

        if (! is_string($url) || $url === '' || ! is_string($secret) || strlen($secret) < 32) {
            if (! $testing) {
                throw new CapabilityUnavailable('community.identity', 'identity', 'wire:unavailable:not_applied');
            }
            $url = 'http://127.0.0.1:9';
            $secret = str_repeat('a', 32);
        }

        return new WireClient(new ContractCatalog($this->moderationContractsDir()), new OwnerEndpoint('community', 'identity', $url, $secret, $testing));
    }

    /** Explicit school scope supplied by the gate context or club reader. */
    private function schoolContext(): Closure
    {
        return static fn (string $purpose, ?string $schoolId): CallContext => new CallContext(
            operationId: CallContext::uuid(),
            correlationId: CallContext::uuid(),
            scope: ['type' => 'school', 'owner' => 'school', 'id' => $schoolId, 'purpose' => $purpose],
        );
    }

    private function schoolClubReaders(): HttpClubReaders
    {
        return new HttpClubReaders($this->schoolClient(), $this->schoolContext(), $this->app->make(TenantContext::class));
    }

    /** Wire client of the moderation owner (COMMUNITY_MODERATION_URL/_CREDENTIAL); an unset endpoint fails closed. */
    private function moderationClient(): WireClient
    {
        $secret = getenv('COMMUNITY_MODERATION_CREDENTIAL');
        $url = getenv('COMMUNITY_MODERATION_URL');
        $testing = ! $this->app->environment('production');

        if (! is_string($url) || $url === '' || ! is_string($secret) || strlen($secret) < 32) {
            if (! $testing) {
                throw new CapabilityUnavailable('community.moderation', 'moderation', 'wire:unavailable:not_applied');
            }
            $url = 'http://127.0.0.1:9';
            $secret = str_repeat('a', 32);
        }

        return new WireClient(
            new ContractCatalog($this->moderationContractsDir()),
            new OwnerEndpoint('community', 'moderation', $url, $secret, $testing),
        );
    }

    /** @return Closure(string, ?string): CallContext school scope of the object, platform scope without a school */
    private function moderationContext(): Closure
    {
        return static fn (string $purpose, ?string $schoolId): CallContext => new CallContext(
            operationId: CallContext::uuid(),
            correlationId: CallContext::uuid(),
            scope: ['type' => $schoolId === null ? 'platform' : 'school', 'owner' => 'moderation', 'id' => $schoolId, 'purpose' => $purpose],
        );
    }

    private function moderationContractsDir(): string
    {
        $fromEnv = getenv('EDUFY_WIRE_CONTRACTS');

        if (is_string($fromEnv) && is_dir($fromEnv.'/_shared')) {
            return $fromEnv;
        }
        $candidate = dirname(base_path(), 2).'/contracts';

        if (is_dir($candidate.'/_shared')) {
            return $candidate;
        }

        return dirname(__DIR__, 4).'/contracts';
    }
}
