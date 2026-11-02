<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Chatom;

use AgenTools\Chatom\Bridge\BridgeKeys;
use AgenTools\Chatom\Data\IncomingInput;
use AgenTools\Chatom\Data\ResponseIdentity;
use AgenTools\Chatom\Data\SourceInvalidation;
use AgenTools\Chatom\Lifecycle\SourceLifecycle;
use AgenTools\Chatom\Platform\PostgresDeliveryOwner;
use AgenTools\Chatom\Platform\PostgresInbox;
use AgenTools\Chatom\SourceAccess;
use AgenToolsPlatform\Chatom\ByteTokenCounter;
use AgenToolsPlatform\Chatom\NativeHistory;
use AgenToolsPlatform\Chatom\OwnerReferenceProducer;
use AgenToolsPlatform\Chatom\TextComposition;
use AgenToolsPlatform\Chatom\TextContextAuthority;
use AgenToolsPlatform\Chatom\TextPayloadLineage;
use AgenToolsPlatform\Chatom\TextProfile;
use AgenToolsPlatform\Chatom\TextResponsePublisher;
use AgenToolsPlatform\Chatom\TranscriptBinding;
use AgenToolsPlatform\Core\Actions\ActionView;
use AgenToolsPlatform\Core\Common\CanonicalHasher;
use AgenToolsPlatform\Core\Common\CanonicalJson;
use AgenToolsPlatform\Core\Common\ContractViolation;
use AgenToolsPlatform\Core\Common\ErrorCode;
use AgenToolsPlatform\Core\Common\InstanceId;
use AgenToolsPlatform\Core\Common\Ref;
use AgenToolsPlatform\Core\Common\SessionId;
use AgenToolsPlatform\Core\Common\TenantId;
use AgenToolsPlatform\Core\Common\UtcInstant;
use AgenToolsPlatform\Core\Context\ReadContextCompiler;
use AgenToolsPlatform\Core\Models\Capability;
use AgenToolsPlatform\Core\Runtime\InvocationGuard;
use AgenToolsPlatform\Core\Runtime\InvocationPlan;
use AgenToolsPlatform\Core\Runtime\ProposalDispatcher;
use AgenToolsPlatform\Core\Runtime\SavedProposal;
use AgenToolsPlatform\Core\Security\Correlation;
use AgenToolsPlatform\Core\Security\ExecutionContext;
use AgenToolsPlatform\Postgres\Claims\ClaimPolicy;
use AgenToolsPlatform\Postgres\Context\SnapshotRepository;
use AgenToolsPlatform\Postgres\Delivery\DeliveryRepository;
use AgenToolsPlatform\Postgres\Inbox\IntakeRepository;
use AgenToolsPlatform\Postgres\Inbox\SourceAdmission;
use AgenToolsPlatform\Postgres\Models\InvocationRepository;
use AgenToolsPlatform\Postgres\Payloads\DerivedPayloadRepository;
use AgenToolsPlatform\Postgres\Payloads\FileEncryptedPayloadStore;
use AgenToolsPlatform\Postgres\Payloads\InvocationPayloadStore;
use AgenToolsPlatform\Postgres\Payloads\PayloadDescriptor;
use AgenToolsPlatform\Postgres\Payloads\PayloadPolicy;
use AgenToolsPlatform\Postgres\Payloads\PayloadRepository;
use AgenToolsPlatform\Postgres\Runtime\Connection;
use AgenToolsPlatform\Postgres\Runtime\RepositoryContext;
use AgenToolsPlatform\Postgres\Runtime\SessionRepository;
use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Data\ChannelId;
use Chatom\Messages\Contracts\MessageSnapshotReader;
use Chatom\Messages\Contracts\ViewerMessageReader;
use Chatom\Spaces\Data\SpaceId;
use Closure;
use Edufy\Kernel\Tenancy\TenantContext;
use Messenger\Application\Ports\Moderation\PrescreenGate;
use Messenger\Contracts\MessengerChannelRef;
use Messenger\Domain\Models\ChannelMeta;

/** Actual current owners + one optional P10 runtime; no global activation, principal snapshot or second loop. */
final readonly class TranscriptTextFactory
{
    public function __construct(private TranscriptTextSettings $settings, private TenantContext $tenant, private CanonicalJson $json) {}

    public function channel(MessengerChannelRef $channel, ?SourceInvalidation $closing = null): TranscriptTextRuntime
    {
        $scope = $this->tenant->key();

        if (config('messenger.chatom.text.enabled') !== true || $scope->type !== 'school' || $scope->id === null) {
            throw new ContractViolation(ErrorCode::AccessDenied);
        }
        $binding = ChannelMeta::query()->where('chatom_channel_ref', $channel->ref)->sole()->agentools_binding;

        if (! is_array($binding) || ! is_string($binding['assistant_ref'] ?? null)) {
            throw new ContractViolation(ErrorCode::AccessDenied);
        }
        $tenant = new TenantId('school-'.$scope->id);
        $session = new SessionId($tenant, 'edufy:chatom:channel:'.$channel->ref);
        $host = app()->makeWith(TranscriptHostAuthorization::class, ['channel' => $channel]);
        $context = static fn (string $purpose): ExecutionContext => ExecutionContext::fromHost($host, $session, $purpose,
            new Correlation('edufy:chatom:text', $channel->ref));
        $context('chatom.intake');
        $hasher = new CanonicalHasher($this->json);
        $version = $this->settings->profileVersion.'+technical-retention.v1'.($this->settings->citeInputSource ? '+input-source-citation.v1' : '');

        if ($this->settings->ownerReferences instanceof OwnerReferenceProducer) {
            $version .= '+'.$this->settings->ownerReferences->pin();
        }
        $profile = new TextProfile(new InstanceId($tenant, $binding['assistant_ref']), $version,
            $this->settings->policy, $this->settings->system, $this->settings->deployment,
            $this->settings->credential, $this->settings->target, $hasher);
        $expiry = new UtcInstant(gmdate('Y-m-d\TH:i:s\Z', time() + $this->settings->retentionSeconds));
        $history = new NativeHistory(resolve(ViewerMessageReader::class), resolve(MessageSnapshotReader::class), $host, $hasher,
            static fn (ExecutionContext $c): TranscriptBinding => new TranscriptBinding(new Ref($tenant, $session->value),
                SpaceId::from('default'), ChannelId::from($channel->ref), ActorRef::of('account', $c->identity->actorRef->value),
                $binding['assistant_ref'], 'school:'.$scope->id), $expiry);
        $db = new Connection($this->settings->pdo, $this->settings->schema);
        $authority = new TextContextAuthority($db, $host, $history, $profile, $hasher);
        $environment = new RepositoryContext($db, $hasher, $host, $authority);
        $sourceAccess = new TranscriptPayloadSources($db, $history, $channel, resolve(SourceAccess::class), resolve(MessageSnapshotReader::class));
        $source = static function (ExecutionContext $c, Ref $ref, string $operation) use ($sourceAccess, $channel, $closing): void {
            if ($operation === 'close' && $closing instanceof SourceInvalidation && $closing->source->channel === $channel->ref
                && $closing->origin->value === 'default' && $closing->space->value === 'default') {
                $mapping = new SchoolTranscriptTenantMapping(resolve(TenantContext::class));

                if ($mapping->matches($closing->tenant, $c)
                    && $ref->value === 'chatom:source:'.BridgeKeys::hash(['space' => $closing->space->value,
                        'source' => $closing->source->toArray()])) {
                    // A deleted/hidden source cannot pass a viewer read. Its actual native no-reopen tombstone
                    // and the current private-channel owner authorize closure only, never disclosure or publish.
                    $state = resolve(SourceLifecycle::class);
                    $native = $state->rows($closing->origin)->where('source_key',
                        $state->sourceKey($closing->tenant, $closing->space, $closing->source))->first();

                    if ($native !== null && $native->closed === true && is_int($native->watermark)
                        && $native->watermark >= $closing->watermark) {
                        return;
                    }

                    throw new ContractViolation(ErrorCode::StaleContext);
                }
            }

            $sourceAccess->source($c, $ref);
        };
        $deliveries = new DeliveryRepository($environment, $source);
        $store = new FileEncryptedPayloadStore($this->settings->payloadRoot, $this->settings->keyProvider);
        $policy = new class($context, $sourceAccess) implements PayloadPolicy
        {
            /** @param Closure(string):ExecutionContext $context */
            public function __construct(private Closure $context, private TranscriptPayloadSources $sources) {}

            public function authorize(ExecutionContext $c, PayloadDescriptor $payload, string $operation): Ref
            {
                $current = ($this->context)($c->purpose);

                if ($payload->purpose !== $c->purpose || ! in_array($operation, ['register', 'status', 'dereference'], true)
                    || ($payload->classification !== 'private-invocation' || $c->purpose !== 'chatom.intake') && ($payload->classification !== 'visible-response' || $c->purpose !== 'chatom.delivery')) {
                    throw new ContractViolation(ErrorCode::AccessDenied);
                }

                if ($operation === 'dereference') {
                    $this->sources->payload($c, $payload->ref);
                }

                return $current->identity->authorizationRef;
            }
        };
        $payloads = new PayloadRepository($environment, $policy, $store);
        $lineage = new TextPayloadLineage($environment, new DerivedPayloadRepository($environment, $payloads, $source),
            $deliveries, $history, SpaceId::from('default'), ChannelId::from($channel->ref));
        $raw = new InvocationPayloadStore($environment, $payloads, $store, $this->settings->keyRef,
            'private-invocation', $this->settings->retentionSeconds, $lineage->registered(...));
        $exports = new InvocationPayloadStore($environment, $payloads, $store, $this->settings->keyRef,
            'visible-response', $this->settings->retentionSeconds, $lineage->registered(...));
        $mapping = new SchoolTranscriptTenantMapping($this->tenant);
        $owner = new PostgresDeliveryOwner($deliveries, $payloads, $store, new SessionRepository($environment), $hasher,
            static fn (ResponseIdentity $response): ExecutionContext => $context('chatom.delivery'), $mapping);
        $publisher = new TextResponsePublisher($raw, $exports, $hasher, $context,
            static function (ExecutionContext $c, Ref $response, string $text) use ($scope, $channel, $binding): void {
                $answer = resolve(PrescreenGate::class)->screen(['subject_type' => 'message',
                    'request_id' => HeldMessageIdentity::request($scope->id, $channel->ref, $binding['assistant_ref'], $response->value, $text),
                    'school_id' => $scope->id, 'body' => $text, 'surface' => 'school_messenger', 'minor_surface' => true]);

                if ($answer['state'] !== 'published' || ($answer['published_body'] ?? $text) !== $text) {
                    throw new ContractViolation(ErrorCode::PolicyConflict);
                }
            }, $lineage, citationHistory: $this->settings->citeInputSource ? $history : null,
            ownerReferences: $this->settings->ownerReferences);
        $journal = new InvocationRepository($environment, $publisher);
        $budget = new TranscriptCommerceBudget($this->settings->commerce, $journal, $context,
            $this->settings->priceMinor, $this->settings->leaseSeconds);
        $guard = new class($context, $authority, $profile) implements InvocationGuard
        {
            public function __construct(private Closure $context, private TextContextAuthority $authority, private TextProfile $profile) {}

            public function now(): UtcInstant
            {
                return new UtcInstant(gmdate('Y-m-d\TH:i:s\Z'));
            }

            public function assertCurrent(ExecutionContext $c, InvocationPlan $plan): void
            {
                ($this->context)($c->purpose);
                $this->authority->current($c, $plan->snapshot->ref);

                if (config('messenger.chatom.text.enabled') !== true || ! $this->profile->deployment->supports(Capability::Text, $this->now())) {
                    throw new ContractViolation(ErrorCode::DeploymentUnavailable);
                }
            }
        };
        $actions = new class implements ProposalDispatcher
        {
            public function submit(ExecutionContext $context, SavedProposal $proposal): ActionView
            {
                throw new ContractViolation(ErrorCode::PolicyConflict);
            }

            public function status(ExecutionContext $context, SavedProposal $proposal): ActionView
            {
                throw new ContractViolation(ErrorCode::PolicyConflict);
            }
        };
        $text = new TextComposition($environment, $context, $profile, $history, new ReadContextCompiler($authority, $hasher),
            new SnapshotRepository($environment, $authority), new ByteTokenCounter($profile->deployment->ref, $profile->system.$profile->policy), $raw, $exports,
            $journal, $this->settings->model, $budget, $guard, $actions, $deliveries, $owner, $expiry,
            new ClaimPolicy(leaseMilliseconds: $this->settings->leaseSeconds * 1000), $lineage);
        $inbox = new PostgresInbox(new IntakeRepository($environment, new SourceAdmission), $hasher, $text->prepare(...), $mapping);

        return new TranscriptTextRuntime($text, $inbox, $owner, $deliveries, $context);
    }

    public function input(IncomingInput $input): TranscriptTextRuntime
    {
        $channel = new MessengerChannelRef($input->source->channelId());
        $runtime = $this->channel($channel);
        $mapping = new SchoolTranscriptTenantMapping($this->tenant);

        if (! $mapping->matches($input->tenant, ($runtime->context)('chatom.intake'))
            || $input->origin->value !== 'default' || $input->space->value !== 'default') {
            throw new ContractViolation(ErrorCode::AccessDenied);
        }

        return $runtime;
    }
}
