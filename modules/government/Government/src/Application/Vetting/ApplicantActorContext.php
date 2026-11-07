<?php

declare(strict_types=1);

namespace Government\Application\Vetting;

use InvalidArgumentException;

/**
 * Validated applicant actor context from the Identity/azguard authentication boundary (H01 / M1-M3).
 */
final readonly class ApplicantActorContext
{
    public function __construct(
        public string $userId,
        public string $sessionId,
        public string $credentialJti,
        public int $credentialExpiresAt,
        public int $observedAt,
        public bool $isReviewerOnly = false,
    ) {
        foreach ([$this->userId, $this->sessionId, $this->credentialJti] as $id) {
            if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $id) !== 1) {
                throw new InvalidArgumentException('Invalid applicant principal context.');
            }
        }
        if ($this->credentialExpiresAt <= 0 || $this->observedAt <= 0 || $this->credentialExpiresAt <= $this->observedAt) {
            throw new InvalidArgumentException('Expired applicant principal context.');
        }
    }
}
