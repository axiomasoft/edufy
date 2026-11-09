<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Chatom;

use Chatom\Channels\Enums\ChannelAction;
use Chatom\ChatomServiceProvider;
use Chatom\Plugins\Plugins;
use Edufy\Runtime\Auth\PrincipalDirectory;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\PrincipalClient;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\ServiceProvider;
use Messenger\Application\Ports\Transcript\TranscriptMemberAccess;

/** Explicit host composition. Register only in a qualified opt-in application/profile. */
final class MessengerChatomServiceProvider extends ServiceProvider
{
    public function register(): void
    {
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
        Plugins::add($this->app, MessengerChatomPlugin::class);
        $member = ['send_message', 'edit_own_message', 'delete_own_message', 'add_reaction'];
        $all = array_column(ChannelAction::cases(), 'value');
        $grants = ['owner' => $all, 'moderator' => $all, 'member' => $member, 'guest' => []];
        Config::set([
            'auth.guards.principal' => ['driver' => 'principal'],
            'auth.principal_audience' => 'community',
            'chatom.route.enabled' => false,
            'chatom.actors.providers' => $this->app->bound(TranscriptMemberAccess::class)
                ? array_values(array_unique([PrincipalActorProvider::class, ...config('chatom.actors.providers', [])]))
                : [PrincipalActorProvider::class],
            // Schema compilation only; no Identity model or table is resolved at runtime.
            'chatom.actors.user_model' => Model::class,
            'chatom.tenancy.context' => ChatomTenantContext::class,
            'chatom.channel_types.direct' => ['grants' => $grants],
            'chatom.channel_types.edufy_group' => ['grants' => $grants, 'threads' => true],
            'chatom.channel_types.edufy_announcement' => ['grants' => [...$grants, 'member' => []]],
        ]);
        $this->app->register(ChatomServiceProvider::class);
    }
}
