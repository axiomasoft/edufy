<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Chatom;

use AgenTools\Chatom\Bridge\BridgeKeys;
use AgenTools\Chatom\Contracts\OwnerDeliveryGate;
use AgenTools\Chatom\Contracts\ResponseAuthority;
use AgenTools\Chatom\Data\DeliveryIntent;
use AgenTools\Chatom\Data\ResponseIdentity;
use AgenToolsPlatform\Core\Common\ContractViolation;
use AgenToolsPlatform\Core\Common\ErrorCode;
use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Data\ChannelId;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Spaces\Data\SpaceId;
use Closure;
use DateTimeImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Runtime\Auth\PrincipalUser;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Messenger\Domain\Models\ChannelMeta;
use Throwable;

/** One destination operation: current remote preflight, then native/owner SQL checks inside Reauthorize. */
final class TranscriptResponseAuthority implements OwnerDeliveryGate, ResponseAuthority
{
    private ?DeliveryIntent $intent = null;

    private ?string $fence = null;

    /** @var (Closure(DeliveryIntent,string):void)|null */
    private ?Closure $commit = null;

    public function __construct(private readonly TranscriptTextFactory $factory, private readonly TenantContext $tenant,
        private readonly TranscriptChannelAccess $channels) {}

    public function assertCurrent(DeliveryIntent $intent, string $fence): void
    {
        if (DB::transactionLevel() > 0) {
            ($this->commit ?? throw new ContractViolation(ErrorCode::AccessDenied))($intent, $fence);
            // A later operation must perform its own preflight, even in a warm process.
            DB::afterCommit(function (): void {
                $this->intent = null;
                $this->fence = null;
                $this->commit = null;
            });

            return;
        }
        $this->intent = null;
        $this->fence = null;
        $this->commit = null;
        $runtime = $this->factory->input($intent->input);
        $context = ($runtime->context)('chatom.delivery');
        $account = $context->identity->actorRef->value;
        $assistant = $intent->response->assistant;
        $channel = $intent->destination->value;
        $scope = $this->tenant->key();
        $binding = $this->binding($channel);
        $revision = $this->channels->local($channel, $account, $assistant, 'delivery');
        $owner = $runtime->owner->prepareCommit($intent, $fence);
        $principal = Auth::guard('principal')->user();
        $credential = request()->header('X-Actor-Credential');
        if (! $principal instanceof PrincipalUser || $principal->getAuthIdentifier() !== $account
            || ! is_string($credential) || $credential === '' || $scope->type !== 'school' || $scope->id === null) {
            throw new ContractViolation(ErrorCode::AccessDenied);
        }
        $credentialHash = hash('sha256', $credential);
        $expires = new DateTimeImmutable($principal->expiresAt);
        $hash = $intent->hash();
        $key = $intent->key();
        $check = function (DeliveryIntent $candidate, string $token) use ($owner, $scope, $account, $assistant, $channel,
            $binding, $revision, $credentialHash, $expires, $hash, $key, $fence): void {
            $current = $this->tenant->key();
            $credential = request()->header('X-Actor-Credential');
            if (config('messenger.driver') !== 'chatom' || config('messenger.chatom.enabled') !== true
                || config('messenger.chatom.text.enabled') !== true || $current->type !== $scope->type || $current->id !== $scope->id
                || ! is_string($credential) || ! hash_equals($credentialHash, hash('sha256', $credential))
                || $expires <= new DateTimeImmutable || $candidate->key() !== $key || $candidate->hash() !== $hash
                || ! hash_equals($fence, $token) || $this->binding($channel) !== $binding
                || $this->channels->local($channel, $account, $assistant, 'delivery') !== $revision) {
                throw new ContractViolation(ErrorCode::StaleContext);
            }
            $owner(); // Current source watermark, immutable export, unpurged payload, live lease and fencing token.
        };
        $check($intent, $fence); // Native checks after ALL owner IO, before crossing into the space transaction.
        $this->intent = $intent;
        $this->fence = $fence;
        $this->commit = $check;
    }

    public function permits(SpaceId $space, ChannelId $channel, ActorRef $actor, ResponseIdentity $response, MessageDocument $content): bool
    {
        try {
            $intent = $this->intent;
            $fence = $this->fence;
            if ($intent === null || $fence === null || $intent->space->value !== $space->value
                || $intent->destination->value !== $channel->value || $actor->type !== 'agentools' || $actor->id !== $response->assistant
                || $response->toArray() !== $intent->response->toArray() || $content->toArray() !== $intent->content->toArray()) {
                return false;
            }
            $this->assertCurrent($intent, $fence);

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    private function binding(string $channel): string
    {
        $binding = ChannelMeta::query()->where('chatom_channel_ref', $channel)->sole()->agentools_binding;
        if (! is_array($binding)) {
            throw new ContractViolation(ErrorCode::AccessDenied);
        }

        return BridgeKeys::encode($binding);
    }
}
