<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Chatom;

use AgenTools\Chatom\AssistantProvider;
use AgenTools\Chatom\Contracts\AssistantDirectory;
use Chatom\Channels\Enums\ChannelAction;
use Chatom\ChatomServiceProvider;
use Chatom\Plugins\Plugins;
use Edufy\Runtime\Auth\PrincipalDirectory;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\PrincipalClient;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\WireConfigurationError;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\ServiceProvider;
use Messenger\Application\Ports\Transcript\TranscriptMemberAccess;
use Messenger\Infrastructure\Chatom\Erasure\DatabaseErasureReceiptStore;
use Messenger\Infrastructure\Chatom\Erasure\ErasureReceiptStore;
use Messenger\Infrastructure\Chatom\Erasure\PlatformSubjectErasureAuthorizer;
use Packman\Plugins\Laravel\ExtensionRegistrar;

/** Registers the opt-in Messenger driver bindings. */
final class MessengerChatomServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        self::registerExtension($this->app);
        $this->app->singleton(MessengerChannelCreation::class);
        $this->app->singleton(PrincipalDirectory::class, function (): HttpPrincipalDirectory {
            $url = getenv('COMMUNITY_IDENTITY_URL');
            $secret = getenv('COMMUNITY_IDENTITY_CREDENTIAL');

            if (! is_string($url) || $url === '' || ! is_string($secret) || strlen($secret) < 32) {
                throw new CapabilityUnavailable('identity.principal.validate', 'identity', 'identity_unreachable');
            }

            $wire = new WireClient(
                new ContractCatalog(dirname(base_path(), 2).'/contracts'),
                new OwnerEndpoint('community', 'identity', $url, $secret, $this->app->environment('testing')),
            );

            return new HttpPrincipalDirectory(new PrincipalClient($wire), $wire);
        });
        $this->app->bind(ErasureReceiptStore::class, DatabaseErasureReceiptStore::class);
        $this->app->bind(PlatformSubjectErasureAuthorizer::class, function (): PlatformSubjectErasureAuthorizer {
            $url = getenv('COMMUNITY_PLATFORM_URL');
            $secret = getenv('COMMUNITY_PLATFORM_SUBJECT_ERASURE_CREDENTIAL');
            if (! is_string($url) || $url === '' || ! is_string($secret) || strlen($secret) < 32) {
                return new PlatformSubjectErasureAuthorizer(null);
            }
            try {
                $wire = new WireClient(
                    new ContractCatalog(getenv('EDUFY_WIRE_CONTRACTS') ?: dirname(base_path(), 2).'/contracts'),
                    new OwnerEndpoint('community', 'platform', $url, $secret, $this->app->environment('local', 'testing')),
                );
            } catch (WireConfigurationError) {
                return new PlatformSubjectErasureAuthorizer(null);
            }

            return new PlatformSubjectErasureAuthorizer($wire);
        });
        $this->app->register(ChatomServiceProvider::class);
    }

    public static function registerExtension(Application $app): void
    {
        if (! in_array(MessengerChatomPlugin::class, Plugins::registered($app), true)) {
            ExtensionRegistrar::builtInFor($app, MessengerChatomPlugin::class);
            Plugins::add($app, MessengerChatomPlugin::class);
        }

        $providers = $app->bound(TranscriptMemberAccess::class)
            ? [PrincipalActorProvider::class, ...config('chatom.actors.providers', [])]
            : [PrincipalActorProvider::class];
        if (config('messenger.chatom.enabled') === true && config('messenger.text_journey_enabled') === true) {
            require_once dirname(__DIR__, 3).'/integrations/transcript/src/TranscriptAssistantDirectory.php';
            Config::set('messenger.chatom.text.enabled', true);
            $app->bindIf(AssistantDirectory::class, TranscriptAssistantDirectory::class);
            $providers[] = AssistantProvider::class;
        }

        $member = ['send_message', 'edit_own_message', 'delete_own_message', 'add_reaction'];
        $all = array_column(ChannelAction::cases(), 'value');
        $grants = ['owner' => $all, 'moderator' => $all, 'member' => $member, 'guest' => []];
        Config::set([
            'auth.guards.principal' => ['driver' => 'principal'],
            'auth.principal_audience' => 'community',
            'chatom.route.core_enabled' => false,
            'chatom.route.enabled' => false,
            'chatom.audit' => ['enabled' => true, 'destination' => 'core.database'],
            'chatom.search_projection' => ['destination' => null, 'generation' => 1],
            'chatom.actors.providers' => array_values(array_unique($providers)),
            // Schema compilation only; no Identity model or table is resolved at runtime.
            'chatom.actors.user_model' => Model::class,
            'chatom.tenancy.context' => ChatomTenantContext::class,
            'chatom.channel_types.direct' => ['grants' => $grants],
            'chatom.channel_types.edufy_group' => ['grants' => $grants, 'threads' => true],
            'chatom.channel_types.edufy_announcement' => ['grants' => [...$grants, 'member' => []]],
        ]);
    }
}

/** Loads the extension graph for the Community schema and keeps driver activation explicit. */
final class MessengerChatomPackageServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        MessengerChatomServiceProvider::registerExtension($this->app);
    }
}
