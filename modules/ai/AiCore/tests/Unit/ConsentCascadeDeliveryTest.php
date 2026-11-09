<?php

declare(strict_types=1);

use AiCore\Application\Lifecycle\ConsentCascadeDelivery;
use AiCore\Infrastructure\Unavailable\Domain\UnavailableConsentCascadeAuthority;
use AiCore\Infrastructure\Unavailable\Domain\UnavailableContentTopicTombstone;
use AiCore\Tests\Support\SyntheticP04DomainWitnesses;
use Edufy\Runtime\CapabilityUnavailable;

it('fails closed on default Unavailable LD4 and LD5 consent cascade and topic tombstone adapters', function (): void {
    expect(fn () => (new UnavailableConsentCascadeAuthority)->verifyConsentCeilingAndHolds('s1', 'sch-1', 1))
        ->toThrow(CapabilityUnavailable::class);
    expect(fn () => (new UnavailableContentTopicTombstone)->verifyTopicDeletionTombstone('topic-1', 1))
        ->toThrow(CapabilityUnavailable::class);
});

it('skips delayed consent revocation when a newer regrant revision exists and requires human tombstone review when not under hold', function (): void {
    $witness = new SyntheticP04DomainWitnesses;
    $cascade = new ConsentCascadeDelivery($witness, $witness);

    $studentId = '0195f000-0000-7000-8000-000000000001';
    $schoolId = '0195f000-0000-7000-8000-000000000010';
    $key = "{$studentId}|{$schoolId}";

    // S05: Delayed revocation (rev 2) arriving after a newer regrant (rev 3) is skipped without erasing.
    $witness->consentCeilings[$key] = [
        'effective_state' => 'regranted_newer',
        'current_consent_revision' => 3,
        'under_legal_hold' => false,
        'human_tombstone_reviewed' => false,
    ];
    $skipped = $cascade->applyConsentRevocationCascade($studentId, $schoolId, 2);
    expect($skipped['disposition'])->toBe('skipped_regranted_newer')
        ->and($skipped['knowledge_rows_affected'])->toBe(0);

    // S06: Revocation without human tombstone review (when not under legal hold) fails closed.
    $witness->consentCeilings[$key] = [
        'effective_state' => 'revoked',
        'current_consent_revision' => 4,
        'under_legal_hold' => false,
        'human_tombstone_reviewed' => false,
    ];
    expect(fn () => $cascade->applyConsentRevocationCascade($studentId, $schoolId, 4))
        ->toThrow(DomainException::class, 'AI_CONSENT_CASCADE_REQUIRES_HUMAN_TOMBSTONE_REVIEW');
});
