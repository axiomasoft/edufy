<?php

declare(strict_types=1);

use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Str;
use Notifications\Application\Delivery\ExternalDeliveryProvider;
use Notifications\Application\Delivery\QualifiedLearningExpiryDelivery;
use Notifications\Application\Ports\Identity\ContactDirectory;
use Notifications\Contracts\RecipientDisclosureAuthorityPort;
use Notifications\Domain\Models\NotificationExternalIntent;

uses(ServiceTestCase::class, CommittedDatabase::class);

it('binds fail-closed UnavailableRecipientDisclosureAuthority by default in NotificationsServiceProvider', function (): void {
    expect(fn () => app(QualifiedLearningExpiryDelivery::class)->submitExpiryNotice(
        callerService: 'ai',
        operationId: (string) Str::uuid7(),
        subjectUserId: (string) Str::uuid7(),
        expiryEpoch: 1,
        payload: ['recipient_ids' => ['p1']],
    ))->toThrow(CapabilityUnavailable::class);
});

it('verifies LD7 recipient authority on submit and before relay, deduplicates canonical alias recipients into one provider send, and blocks revoked recipients before relay', function (): void {
    $studentId = (string) Str::uuid7();
    $aliasA = (string) Str::uuid7();
    $aliasB = (string) Str::uuid7();
    $canonicalGuardian = (string) Str::uuid7();

    $authorityAllowed = true;
    $currentRevision = 2;
    $providerSubmits = [];

    app()->instance(RecipientDisclosureAuthorityPort::class, new class($authorityAllowed, $currentRevision, $aliasA, $aliasB) implements RecipientDisclosureAuthorityPort
    {
        public function __construct(
            public bool &$authorityAllowed,
            public int &$currentRevision,
            private readonly string $aliasA,
            private readonly string $aliasB,
        ) {}

        public function authorizeRecipientDisclosure(
            string $callerService,
            string $category,
            string $purpose,
            string $audienceRef,
            int $visibilityRevision,
            array $recipientIds,
        ): array {
            return [
                'allowed' => $this->authorityAllowed,
                'authorized_recipient_ids' => $this->authorityAllowed ? [$this->aliasA, $this->aliasB] : [],
                'current_revision' => $this->currentRevision,
                'reason' => $this->authorityAllowed ? null : 'revoked',
            ];
        }

        public function eraseExternalProviderReceipt(string $providerKey, string $subjectUserId): array
        {
            return ['status' => 'deleted', 'reason' => null];
        }
    });

    app()->instance(ContactDirectory::class, new class($aliasA, $aliasB, $canonicalGuardian) implements ContactDirectory
    {
        public function __construct(
            private readonly string $aliasA,
            private readonly string $aliasB,
            private readonly string $canonicalGuardian,
        ) {}

        public function resolve(array $accountIds, string $purpose): array
        {
            return [
                'contacts' => [
                    ['account_id' => $this->aliasA, 'canonical_account_id' => $this->canonicalGuardian, 'disposition' => 'active', 'revision' => 1],
                    ['account_id' => $this->aliasB, 'canonical_account_id' => $this->canonicalGuardian, 'disposition' => 'active', 'revision' => 1],
                ],
                'refusals' => [],
            ];
        }
    });

    app()->instance(ExternalDeliveryProvider::class, new class($providerSubmits) implements ExternalDeliveryProvider
    {
        /** @param list<array{key: string, canonical: string}> $providerSubmits */
        public function __construct(public array &$providerSubmits) {}

        public function submit(string $providerKey, string $canonicalAccountId): string
        {
            $this->providerSubmits[] = ['key' => $providerKey, 'canonical' => $canonicalAccountId];

            return 'accepted';
        }

        public function status(string $providerKey): string
        {
            return 'accepted';
        }
    });

    $service = app(QualifiedLearningExpiryDelivery::class);

    // 1. Submit expiry notice with two aliases that resolve to one canonical guardian -> exactly 1 provider send!
    $submitted = $service->submitExpiryNotice(
        callerService: 'ai',
        operationId: (string) Str::uuid7(),
        subjectUserId: $studentId,
        expiryEpoch: 1,
        payload: [
            'visibility_revision' => 2,
            'recipient_ids' => [$aliasA, $aliasB],
        ],
    );

    expect($submitted['state'])->toBe('pending');
    $service->relayQualified();

    $row = NotificationExternalIntent::query()->findOrFail($submitted['intent_id']);
    expect($row->state)->toBe('confirmed')
        ->and($providerSubmits)->toHaveCount(1)
        ->and($providerSubmits[0]['canonical'])->toBe($canonicalGuardian);

    // 2. Submit second expiry notice (epoch 2), then revoke authority BEFORE relay -> relayQualified blocks delivery with 0 additional provider sends!
    $submitted2 = $service->submitExpiryNotice(
        callerService: 'ai',
        operationId: (string) Str::uuid7(),
        subjectUserId: $studentId,
        expiryEpoch: 2,
        payload: [
            'visibility_revision' => 2,
            'recipient_ids' => [$aliasA],
        ],
    );

    $authorityAllowed = false;
    $currentRevision = 3;
    $service->relayQualified();

    $row2 = NotificationExternalIntent::query()->findOrFail($submitted2['intent_id']);
    expect($row2->state)->toBe('failed')
        ->and($row2->reason)->toBe('permission')
        ->and($providerSubmits)->toHaveCount(1);
});
