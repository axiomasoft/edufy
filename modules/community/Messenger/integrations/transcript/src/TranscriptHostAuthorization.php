<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Chatom;

use AgenToolsPlatform\Core\Common\ContractViolation;
use AgenToolsPlatform\Core\Common\ErrorCode;
use AgenToolsPlatform\Core\Common\Ref;
use AgenToolsPlatform\Core\Common\SessionId;
use AgenToolsPlatform\Core\Common\TenantId;
use AgenToolsPlatform\Core\Security\HostAuthorization;
use AgenToolsPlatform\Core\Security\HostIdentity;
use Edufy\Kernel\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Messenger\Application\Ports\Ai\TranscriptAuthority;
use Messenger\Contracts\MessengerChannelRef;
use Messenger\Domain\Models\ChannelMeta;
use Throwable;

/** Optional request host port. Construct per channel; never installs a PLAN2 runtime or a job principal. */
final readonly class TranscriptHostAuthorization implements HostAuthorization
{
    public function __construct(private MessengerChannelRef $channel, private TenantContext $tenant,
        private ChatomHostAccess $access, private TranscriptChannelAccess $channels,
        private TranscriptAuthority $authority) {}

    public function authorize(SessionId $session, string $purpose): HostIdentity
    {
        try {
            $scope = $this->tenant->key();

            if (config('messenger.chatom.enabled') !== true || config('messenger.driver') !== 'chatom'
                || DB::transactionLevel() !== 0 || $scope->type !== 'school' || $scope->id === null
                || $session->tenant->value !== 'school-'.$scope->id
                || $session->value !== 'edufy:chatom:channel:'.$this->channel->ref
                || ! in_array($purpose, ['chatom.intake', 'chatom.delivery', 'chatom.display'], true)) {
                throw new ContractViolation(ErrorCode::AccessDenied);
            }
            // The principal guard resolves the current Identity credential on EVERY call.
            $actor = $this->access->actor();
            // local() below checks exact school metadata, provisioning, private roster,
            // native ACL and binding. The actual AiCore preflight then requires current
            // canonical student membership in that same school plus current consent.
            // A second general-channel membership RPC would repeat a weaker check.
            $binding = $this->binding();

            if (! is_array($binding) || ($binding['subject_ref'] ?? null) !== $actor->id
                || ! is_string($binding['assistant_ref'] ?? null)) {
                throw new ContractViolation(ErrorCode::AccessDenied);
            }
            $operation = substr($purpose, strlen('chatom.'));
            $revision = $this->channels->local($this->channel->ref, $actor->id, $binding['assistant_ref'], $operation);
            $facts = $this->authority->current($this->channel->ref, $actor->id, $operation);

            // Remote owner IO may have overlapped a local revoke, roster change or rebind.
            if ($this->access->actor()->id !== $actor->id
                || $this->channels->local($this->channel->ref, $actor->id, $binding['assistant_ref'], $operation) !== $revision) {
                throw new ContractViolation(ErrorCode::StaleContext);
            }
            $current = $this->binding();

            if (! is_array($current)) {
                throw new ContractViolation(ErrorCode::StaleContext);
            }
            ksort($current);
            ksort($binding);

            if ($current !== $binding) {
                throw new ContractViolation(ErrorCode::StaleContext);
            }
            foreach (['version', 'tenant', 'channel_ref', 'subject_ref', 'assistant_ref', 'session_ref'] as $key) {
                if (($binding[$key] ?? null) !== $facts[$key]) {
                    throw new ContractViolation(ErrorCode::StaleContext);
                }
            }

            // PLAN2 TenantId excludes ':'. Keep the existing owning/Chatom key intact,
            // and use one injective school-only encoding at this explicit host port.
            if ($facts['tenant'] !== 'school:'.$scope->id) {
                throw new ContractViolation(ErrorCode::AccessDenied);
            }
            $tenant = new TenantId('school-'.$scope->id);

            return new HostIdentity(tenant: $tenant, actorRef: new Ref($tenant, $actor->id), actingAs: null,
                authorizationRef: new Ref($tenant, $facts['authorization_ref']), policyRevision: $facts['policy_revision'],
                subjectRef: new Ref($tenant, $facts['subject_ref']), consentRef: new Ref($tenant, $facts['consent_ref']));
        } catch (ContractViolation $failure) {
            throw new ContractViolation($failure->errorCode);
        } catch (Throwable) {
            // No credentials, owner diagnostics or private binding enter a public failure.
            throw new ContractViolation(ErrorCode::AccessDenied);
        }
    }

    /**
     * @return array<string, mixed>|null
     *
     * @phpstan-impure
     */
    private function binding(): ?array
    {
        return ChannelMeta::query()->where('chatom_channel_ref', $this->channel->ref)->sole()->agentools_binding;
    }
}
