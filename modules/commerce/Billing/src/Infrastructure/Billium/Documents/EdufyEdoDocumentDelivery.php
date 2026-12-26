<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Billium\Documents;

use Billium\Documents\Contracts\DocumentStorage;
use Billium\Documents\Contracts\TrackableDocumentDelivery;
use Billium\Documents\Data\DocumentDeliveryTransition;
use Billium\Documents\Data\ReadBlobGrantRequest;
use Billium\Documents\Data\RecordDocumentDeliveryAttempt;
use Billium\Documents\Enums\DocumentDeliveryStatus;
use Closure;
use DomainException;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Ramsey\Uuid\Uuid;
use RuntimeException;

final readonly class EdufyEdoDocumentDelivery
{
    /** @param Closure(): WireClient $notifications */
    public function __construct(
        private DocumentStorage $storage,
        private DocumentRenderBindingStore $bindings,
        private TrackableDocumentDelivery $tracker,
        private Closure $notifications,
    ) {}

    public function sendManualPdf(RecordDocumentDeliveryAttempt $attempt, ReadBlobGrantRequest $request): DocumentDeliveryStatus
    {
        DocumentRenderBindingStore::assertOutsideTransaction();
        if ($attempt->channel !== 'manual_pdf' || $attempt->scope->sellerRef !== $request->sellerRef
            || $attempt->scope->environment !== $request->environment) {
            throw new DomainException('Invalid manual document delivery scope');
        }
        $binding = $this->bindings->findBlob($request->sellerRef, $request->environment, $request->blobRef)
            ?? throw new DomainException('Document blob has no delivery binding');
        $this->bindings->assertDeliveryDocument($attempt, $binding->legal_document_ref);
        $status = $this->tracker->recordAttempt($attempt);
        if ($status !== DocumentDeliveryStatus::Queued) {
            return $status;
        }

        // Admission checks the exact revision and scan state before advertising document availability.
        // The URL is audience-bound and ephemeral. Recipients obtain a fresh grant from the billing flow.
        $this->storage->issueReadGrant($request);
        $actor = str_starts_with($request->actorRef, 'actor:') ? substr($request->actorRef, 6) : $request->actorRef;
        $key = (string) Uuid::uuid5(Uuid::NAMESPACE_URL, json_encode([
            $request->sellerRef, $request->environment, $attempt->legalDocumentId, $attempt->attemptKey,
        ], JSON_THROW_ON_ERROR));
        DocumentRenderBindingStore::assertOutsideTransaction();
        $result = ($this->notifications)()->call('notifications.intents.submit', [
            'category' => 'billing',
            'audience_ref' => $binding->legal_document_ref,
            'visibility_revision' => 1,
            'purpose' => 'billing.legal_document.available',
            'purpose_version' => 1,
            'recipient_ids' => [$actor],
            'delivery_key' => $key,
            'sensitive' => true,
        ], new CallContext($key, CallContext::uuid(), [
            'type' => $binding->scope_type, 'owner' => 'notifications', 'id' => $binding->scope_id, 'purpose' => 'intents.submit',
        ]));
        $intent = $result->data['result']['intent_id'] ?? null;
        if (! $result->ok() || ! is_string($intent)) {
            throw new RuntimeException('Notifications did not acknowledge document delivery');
        }

        return $this->tracker->transition(new DocumentDeliveryTransition(
            $attempt->scope, $attempt->legalDocumentId, $attempt->attemptKey, DocumentDeliveryStatus::Sent, $intent,
        ));
    }

    /** Partner drivers submit FNS 5.03 XML with the Billium attempt identity and delegate callbacks to the tracker. */
    public function queuePartner(RecordDocumentDeliveryAttempt $attempt): DocumentDeliveryStatus
    {
        DocumentRenderBindingStore::assertOutsideTransaction();
        if (! in_array($attempt->channel, ['diadoc', 'sbis'], true)) {
            throw new DomainException('Unsupported electronic document delivery channel');
        }

        return $this->tracker->recordAttempt($attempt);
    }

    public function callback(DocumentDeliveryTransition $transition): DocumentDeliveryStatus
    {
        DocumentRenderBindingStore::assertOutsideTransaction();

        return $this->tracker->transition($transition);
    }
}
