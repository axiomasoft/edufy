<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Chatom;

use Chatom\Actors\Data\ActorRef;
use Chatom\Authorization\Contracts\Authorizer;
use Chatom\Authorization\Contracts\ChannelAccess;
use Chatom\Channels\Contracts\Channels;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Data\FindChannel;
use Chatom\Channels\Enums\ChannelAction;
use Chatom\Members\Contracts\Members;
use Chatom\Members\Data\ListMembers;
use Chatom\Spaces\Data\SpaceId;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\Auth\PrincipalDirectory;
use Edufy\Runtime\CapabilityUnavailable;
use Illuminate\Auth\Access\AuthorizationException;
use Messenger\Application\Ports\Transcript\ChannelAuthorization;
use Messenger\Contracts\ChannelKind;
use Messenger\Domain\Models\ChannelMeta;

/** Channel facts only. AiCore owns consent/assistant authority; PLAN2 owns runtime/session state. */
final readonly class TranscriptChannelAccess implements ChannelAuthorization
{
    public function __construct(private TenantContext $tenant) {}

    public function current(string $channel, string $account, string $assistant, string $purpose): int
    {
        $principals = app(PrincipalDirectory::class);

        if (! $principals instanceof HttpPrincipalDirectory) {
            throw new CapabilityUnavailable('community.chatom.transcript', 'identity', 'owning_principals_required');
        }
        $principals->assertWritableAccount($account);

        return $this->local($channel, $account, $assistant, $purpose);
    }

    /** Rechecks local facts after remote preflight, including under the owning metadata lock. */
    public function local(string $channel, string $account, string $assistant, string $purpose): int
    {
        $scope = $this->tenant->key();
        $meta = ChannelMeta::query()->where('chatom_channel_ref', $channel)->first();

        if ($scope->type !== 'school' || $scope->id === null || $meta === null || $meta->kind !== ChannelKind::Group
            || $meta->provisioned_by !== $account || ! in_array($purpose, ['bind', 'intake', 'delivery', 'display'], true)) {
            throw new AuthorizationException('MESSENGER_TRANSCRIPT_CHANNEL_UNAVAILABLE');
        }
        TenantKey::assertColumn($this->tenant, $meta->school_id);
        $binding = $meta->agentools_binding;

        if ($purpose !== 'bind' && (! is_array($binding) || ($binding['version'] ?? null) !== 1
            || ($binding['tenant'] ?? null) !== 'school:'.$scope->id || ($binding['channel_ref'] ?? null) !== $channel
            || ($binding['subject_ref'] ?? null) !== $account || ($binding['assistant_ref'] ?? null) !== $assistant
            || ($binding['session_ref'] ?? null) !== 'edufy:chatom:channel:'.$channel)) {
            throw new AuthorizationException('MESSENGER_TRANSCRIPT_BINDING_REQUIRED');
        }
        $space = SpaceId::from('default');
        $id = ChannelId::from($channel);
        $viewer = ActorRef::of(type: 'account', id: $account);

        if (! app(ChannelAccess::class)->view(space: $space, channel: $id, actor: $viewer)) {
            throw new AuthorizationException('MESSENGER_TRANSCRIPT_CHANNEL_UNAVAILABLE');
        }

        if ($purpose !== 'display') {
            app(Authorizer::class)->authorize(actor: $viewer,
                action: $purpose === 'bind' ? ChannelAction::AddMembers : ChannelAction::SendMessage,
                channel: $id, space: $space);
        }
        $snapshot = app(Channels::class)->find(new FindChannel(channel: $id, space: $space));

        if ($purpose !== 'display' && ($snapshot->frozen || $snapshot->archivedAt !== null || $snapshot->lockedAt !== null)) {
            throw new AuthorizationException('MESSENGER_TRANSCRIPT_CHANNEL_UNAVAILABLE');
        }
        $members = app(Members::class)->list(new ListMembers(channel: $id, space: $space, limit: 3));
        $human = 0;
        $agents = 0;

        if ($members->hasMore() || count($members->items) > 2) {
            throw new AuthorizationException('MESSENGER_TRANSCRIPT_PRIVATE_CHANNEL_REQUIRED');
        }
        foreach ($members->items as $member) {
            if ($member->actor->equals($viewer)) {
                $human++;
            } elseif ($member->actor->type === 'agentools' && $member->actor->id === $assistant) {
                $agents++;
            } else {
                throw new AuthorizationException('MESSENGER_TRANSCRIPT_PRIVATE_CHANNEL_REQUIRED');
            }
        }

        if ($human !== 1 || $agents > 1) {
            throw new AuthorizationException('MESSENGER_TRANSCRIPT_PRIVATE_CHANNEL_REQUIRED');
        }

        return $snapshot->revision;
    }
}
