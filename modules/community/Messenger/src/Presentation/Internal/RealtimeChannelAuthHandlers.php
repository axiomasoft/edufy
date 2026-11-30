<?php

declare(strict_types=1);

namespace Messenger\Presentation\Internal;

use Chatom\Actors\Data\ActorRef;
use Chatom\Authorization\Contracts\ChannelAccess;
use Chatom\Channels\Data\ChannelId;
use Chatom\Errors\Exceptions\ChatomException;
use Chatom\Members\Contracts\Members;
use Chatom\Members\Data\FindMember;
use Chatom\Realtime\Contracts\ChannelNamer;
use Chatom\Spaces\Data\SpaceId;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;
use Illuminate\Support\Str;
use Messenger\Application\Realtime\AuthorizeRealtimeChannel;
use Messenger\Domain\Models\ChannelMeta;

final readonly class RealtimeChannelAuthHandlers
{
    public function __construct(
        private AuthorizeRealtimeChannel $channels,
        private ChannelNamer $names,
        private Members $members,
        private ChannelAccess $access,
    ) {}

    public function authorize(OperationRequest $request): HandlerResult
    {
        if ($request->actorCredential === null || $request->actorCredential === '') {
            throw new WireException(ErrorCode::Forbidden);
        }

        try {
            return new HandlerResult(['result' => $this->channels->authorize(
                self::tenant($request),
                $request->payload['tenant_key'],
                $request->actorCredential,
                $request->payload['socket_id'],
                $request->payload['channel_name'],
                fn (string $accountId, ?string $schoolId): bool => $this->canSubscribe(
                    ActorRef::of('account', $accountId), $schoolId, $request->payload['tenant_key'], $request->payload['channel_name'],
                ),
            )]);
        } catch (CapabilityUnavailable) {
            throw new WireException(ErrorCode::Unavailable);
        }
    }

    public static function tenant(OperationRequest $request): TenantKey
    {
        $scope = $request->scope;
        if ($scope['owner'] === 'community' && $scope['type'] === 'school' && is_string($scope['id']) && Str::isUuid($scope['id'])) {
            return new TenantKey('school', strtolower($scope['id']));
        }
        if ($scope['owner'] === 'community' && $scope['type'] === 'platform' && $scope['id'] === null) {
            return TenantKey::platform();
        }

        throw new WireException(ErrorCode::Forbidden);
    }

    private function canSubscribe(ActorRef $actor, ?string $schoolId, string $tenant, string $channel): bool
    {
        if ($channel === 'private-edufy.alerts.'.$tenant.'.'.$actor->id || $channel === 'private-'.$this->names->user($actor)) {
            return true;
        }

        if (preg_match('/\A(private|presence)-(chatom\.tenant\.[^.]+\.chatom\.(?:space\.([^.]+)\.)?channel\.([^.]+))\z/', $channel, $match) !== 1) {
            return false;
        }

        try {
            $space = SpaceId::from($match[3] === '' ? 'default' : $this->decodeSegment($match[3]));
            $channelId = ChannelId::from($this->decodeSegment($match[4]));
            $canonical = $match[1] === 'presence' ? $this->names->presence($space, $channelId->value) : $this->names->channel($space, $channelId->value);
            if ($match[2] !== $canonical) {
                return false;
            }
            // The default space shares storage across schools. The forum is installation-wide unless explicitly scoped.
            if (($space->value === 'default' || $schoolId !== null) && ! ChannelMeta::query()
                ->where('school_id', $schoolId)->where('chatom_channel_ref', $channelId->value)->exists()) {
                return false;
            }

            $member = $this->members->find(new FindMember($channelId, $actor, $space));

            return $member !== null && $member->leftAt === null && $this->access->view($space, $channelId, $actor);
        } catch (ChatomException) {
            return false;
        }
    }

    private function decodeSegment(string $segment): string
    {
        if (! str_starts_with($segment, '~')) {
            return $segment;
        }

        return (string) base64_decode(strtr(substr($segment, 1), '-_', '+/'), true);
    }
}
