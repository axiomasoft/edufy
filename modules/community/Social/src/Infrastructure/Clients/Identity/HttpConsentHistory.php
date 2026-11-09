<?php

declare(strict_types=1);

namespace Social\Infrastructure\Clients\Identity;

use Illuminate\Support\Facades\DB;
use Social\Application\Ports\Identity\ConsentHistory;

/**
 * Revocation episodes over identity.consent.read. synchronized() serializes Social's own review decisions per student
 * with a community-side advisory lock: no identity lock crosses the service boundary (D-19).
 */
final readonly class HttpConsentHistory implements ConsentHistory
{
    public function __construct(private IdentityConsents $consents) {}

    public function revocations(string $studentId, string $type, ?string $schoolId): array
    {
        return $this->consents->read($studentId, $type, $schoolId, 'consent_history.revocations')['revocations'];
    }

    public function synchronized(string $studentId, callable $operation): mixed
    {
        return DB::transaction(static function () use ($studentId, $operation): mixed {
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['social.consent_review:'.$studentId]);

            return $operation();
        });
    }
}
