<?php

declare(strict_types=1);

namespace Notifications\Application\Delivery;

use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Server\CallerIdentity;
use Edufy\Wire\Server\OperationRequest;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Notifications\Contracts\RecipientDisclosureAuthorityPort;
use Notifications\Domain\Models\NotificationExternalAuthorization;
use Notifications\Domain\Models\NotificationExternalIntent;

/**
 * Qualifies learning expiry notification submission and delivery (I23 LD7, LD9; S12–S16).
 *
 * Never trusts caller-submitted authorization_allowed=true or bare recipient_ids without LD7 owner proof;
 * re-verifies authority before relay; deduplicates per expiry epoch; reconciles lost replies via provider->status;
 * and keeps mandatory CrisisInbox independent.
 */
final readonly class QualifiedLearningExpiryDelivery
{
    public function __construct(
        private ExternalIntentMachine $machine,
        private RecipientDisclosureAuthorityPort $authority,
    ) {}

    /**
     * Submit a learning expiry notification intent after verifying current LD7 recipient disclosure authority (S12, S14).
     *
     * @param  array<string, mixed>  $payload
     * @return array{intent_id: string, state: string, delivery_key: string}
     */
    public function submitExpiryNotice(
        string $callerService,
        string $operationId,
        string $subjectUserId,
        int $expiryEpoch,
        array $payload,
    ): array {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Learning expiry notification submit must run outside an open SQL transaction.');
        }

        $category = (string) ($payload['category'] ?? 'learning_expiry');
        $purpose = (string) ($payload['purpose'] ?? 'ai.learning_expiry.notice');
        $audienceRef = (string) ($payload['audience_ref'] ?? "expiry:{$subjectUserId}:{$expiryEpoch}");
        $visibilityRevision = (int) ($payload['visibility_revision'] ?? 1);
        /** @var list<string> $recipientIds */
        $recipientIds = array_values(array_map('strval', $payload['recipient_ids'] ?? [$subjectUserId]));
        $deliveryKey = (string) ($payload['delivery_key'] ?? "learning_expiry:{$subjectUserId}:epoch:{$expiryEpoch}");

        // LD7: Never trust submitted authorization_allowed=true without live owner verification!
        $decision = $this->authority->authorizeRecipientDisclosure(
            callerService: $callerService,
            category: $category,
            purpose: $purpose,
            audienceRef: $audienceRef,
            visibilityRevision: $visibilityRevision,
            recipientIds: $recipientIds,
        );

        $authorizedRecipients = array_values(array_intersect($recipientIds, $decision['authorized_recipient_ids'] ?? []));
        $allowed = ($decision['allowed'] ?? false) === true
            && $authorizedRecipients !== []
            && (int) ($decision['current_revision'] ?? -1) === $visibilityRevision;

        if (! $allowed && ($payload['require_authorized_on_submit'] ?? false) === true) {
            throw new AuthorizationException('LEARNING_EXPIRY_RECIPIENT_AUTHORITY_DENIED:'.($decision['reason'] ?? 'denied'));
        }

        $normalizedOpId = Str::isUuid($operationId)
            ? strtolower($operationId)
            : sprintf(
                '%s-%s-4%s-8%s-%s',
                substr($h = hash('sha256', $operationId), 0, 8),
                substr($h, 8, 4),
                substr($h, 13, 3),
                substr($h, 17, 3),
                substr($h, 20, 12),
            );

        $request = new OperationRequest(
            operation: app(ContractCatalog::class)->operation('notifications.intents.submit'),
            caller: new CallerIdentity($callerService, 'active', ['notifications.intents.submit']),
            operationId: $normalizedOpId,
            correlationId: $normalizedOpId,
            causationId: null,
            actorCredential: null,
            scope: ['type' => 'platform', 'owner' => 'notifications', 'id' => null, 'purpose' => $purpose],
            expectedRevision: null,
            reason: null,
            payload: [
                'category' => $category,
                'audience_ref' => $audienceRef,
                'visibility_revision' => $visibilityRevision,
                'purpose' => $purpose,
                'purpose_version' => (int) ($payload['purpose_version'] ?? 1),
                'recipient_ids' => $allowed ? $authorizedRecipients : $recipientIds,
                'delivery_key' => $deliveryKey,
                'sensitive' => true,
                'authorization_allowed' => $allowed,
            ],
        );

        $intentId = $this->machine->submit($request);
        /** @var NotificationExternalIntent $row */
        $row = NotificationExternalIntent::query()->findOrFail($intentId);

        return [
            'intent_id' => $row->id,
            'state' => $row->state,
            'delivery_key' => $row->delivery_key,
        ];
    }

    /**
     * Refresh LD7 authorization state before running ExternalIntentMachine::relay outside SQL locks (S13, S14, S15).
     */
    public function relayQualified(int $limit = 100): int
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Qualified learning expiry relay must run outside an open SQL transaction.');
        }

        $pending = NotificationExternalIntent::query()
            ->whereIn('state', ['pending', 'submitting'])
            ->orderBy('id')
            ->limit(min(max($limit, 1), 100))
            ->get();

        foreach ($pending as $intent) {
            if (! $intent->sensitive) {
                continue;
            }
            $decision = $this->authority->authorizeRecipientDisclosure(
                callerService: $intent->caller_service,
                category: $intent->category,
                purpose: $intent->purpose,
                audienceRef: $intent->authorization_ref,
                visibilityRevision: $intent->visibility_revision,
                recipientIds: $intent->recipient_ids,
            );
            $allowed = ($decision['allowed'] ?? false) === true
                && array_intersect($intent->recipient_ids, $decision['authorized_recipient_ids'] ?? []) !== [];

            NotificationExternalAuthorization::query()->updateOrCreate(
                ['caller_service' => $intent->caller_service, 'authorization_ref' => $intent->authorization_ref],
                ['revision' => (int) ($decision['current_revision'] ?? $intent->visibility_revision), 'allowed' => $allowed],
            );
        }

        return $this->machine->relay($limit);
    }
}
