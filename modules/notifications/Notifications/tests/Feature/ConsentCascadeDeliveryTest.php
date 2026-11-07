<?php

declare(strict_types=1);

use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Str;
use Notifications\Application\Delivery\ExternalDeliveryProvider;
use Notifications\Application\Delivery\QualifiedNotificationCascadeErasure;
use Notifications\Contracts\RecipientDisclosureAuthorityPort;
use Notifications\Domain\Models\NotificationExternalIntent;

uses(ServiceTestCase::class, CommittedDatabase::class);

it('binds fail-closed UnavailableRecipientDisclosureAuthority by default when erasing confirmed external provider receipts', function (): void {
    $subjectId = (string) Str::uuid7();

    NotificationExternalIntent::query()->create([
        'caller_service' => 'ai',
        'operation_id' => (string) Str::uuid7(),
        'input_hash' => hash('sha256', 'in-1'),
        'delivery_key' => 'dk-1',
        'category' => 'learning_expiry',
        'authorization_ref' => 'expiry:'.$subjectId.':1',
        'visibility_revision' => 1,
        'purpose' => 'ai.learning_expiry.notice',
        'purpose_version' => 1,
        'recipient_ids' => [$subjectId],
        'sensitive' => true,
        'state' => 'confirmed',
        'provider_key' => (string) Str::uuid7(),
    ]);

    expect(fn () => app(QualifiedNotificationCascadeErasure::class)->eraseSubjectCascade($subjectId))
        ->toThrow(CapabilityUnavailable::class);
});

it('cancels pending external intents, reconciles submitting intents via provider status without resend, and reports honest remote provider erasure disposition', function (): void {
    $subjectId = (string) Str::uuid7();
    $providerSubmits = 0;
    $pkSubmittingAccepted = (string) Str::uuid7();
    $pkConfirmedDeleted = (string) Str::uuid7();

    app()->instance(ExternalDeliveryProvider::class, new class($providerSubmits, $pkSubmittingAccepted) implements ExternalDeliveryProvider
    {
        public function __construct(public int &$providerSubmits, private readonly string $pkSubmittingAccepted) {}

        public function submit(string $providerKey, string $canonicalAccountId): string
        {
            $this->providerSubmits++;

            return 'accepted';
        }

        public function status(string $providerKey): string
        {
            return $providerKey === $this->pkSubmittingAccepted ? 'accepted' : 'absent';
        }
    });

    app()->instance(RecipientDisclosureAuthorityPort::class, new class($pkConfirmedDeleted) implements RecipientDisclosureAuthorityPort
    {
        public function __construct(private readonly string $pkConfirmedDeleted) {}

        public function authorizeRecipientDisclosure(
            string $callerService,
            string $category,
            string $purpose,
            string $audienceRef,
            int $visibilityRevision,
            array $recipientIds,
        ): array {
            return ['allowed' => true, 'authorized_recipient_ids' => $recipientIds, 'current_revision' => $visibilityRevision, 'reason' => null];
        }

        public function eraseExternalProviderReceipt(string $providerKey, string $subjectUserId): array
        {
            return ['status' => $providerKey === $this->pkConfirmedDeleted ? 'deleted' : 'retained_lawful', 'reason' => null];
        }
    });

    // 1. Pending intent -> cancelled before send:
    $pending = NotificationExternalIntent::query()->create([
        'caller_service' => 'ai',
        'operation_id' => (string) Str::uuid7(),
        'input_hash' => hash('sha256', 'p-1'),
        'delivery_key' => 'dk-pending',
        'category' => 'learning_expiry',
        'authorization_ref' => 'expiry:'.$subjectId.':1',
        'visibility_revision' => 1,
        'purpose' => 'ai.learning_expiry.notice',
        'purpose_version' => 1,
        'recipient_ids' => [$subjectId],
        'sensitive' => true,
        'state' => 'pending',
    ]);

    // 2. Submitting intent whose provider status is 'accepted' -> reconciled without resend, then erased as 'retained_lawful':
    NotificationExternalIntent::query()->create([
        'caller_service' => 'ai',
        'operation_id' => (string) Str::uuid7(),
        'input_hash' => hash('sha256', 's-1'),
        'delivery_key' => 'dk-submitting',
        'category' => 'learning_expiry',
        'authorization_ref' => 'expiry:'.$subjectId.':2',
        'visibility_revision' => 1,
        'purpose' => 'ai.learning_expiry.notice',
        'purpose_version' => 1,
        'recipient_ids' => [$subjectId],
        'sensitive' => true,
        'state' => 'submitting',
        'provider_key' => $pkSubmittingAccepted,
    ]);

    // 3. Confirmed intent whose provider receipt is deleted:
    $confirmed = NotificationExternalIntent::query()->create([
        'caller_service' => 'ai',
        'operation_id' => (string) Str::uuid7(),
        'input_hash' => hash('sha256', 'c-1'),
        'delivery_key' => 'dk-confirmed',
        'category' => 'learning_expiry',
        'authorization_ref' => 'expiry:'.$subjectId.':3',
        'visibility_revision' => 1,
        'purpose' => 'ai.learning_expiry.notice',
        'purpose_version' => 1,
        'recipient_ids' => [$subjectId],
        'sensitive' => true,
        'state' => 'confirmed',
        'provider_key' => $pkConfirmedDeleted,
    ]);

    $report = app(QualifiedNotificationCascadeErasure::class)->eraseSubjectCascade($subjectId);

    expect($report['external_pending_cancelled'])->toBe(1)
        ->and($report['external_reconciled_without_resend'])->toBe(1)
        ->and($report['external_provider_deleted'])->toBe(1)
        ->and($report['external_retained_lawful'])->toBe(1)
        ->and($report['overall_disposition'])->toBe('retained_lawful')
        ->and($providerSubmits)->toBe(0)
        ->and($pending->refresh()->state)->toBe('failed')
        ->and($pending->recipient_ids)->toBe([])
        ->and($confirmed->refresh()->recipient_ids)->toBe([]);
});
