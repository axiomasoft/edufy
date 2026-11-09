<?php

declare(strict_types=1);

namespace Clubs\Infrastructure\Vetting;

use Illuminate\Support\Facades\DB;
use LogicException;

/** Единственный межшкольный lookup: applicant-owned ID projection, никаких детей/документов. */
final readonly class ApprovedClubVerificationReader
{
    /** Fixed, locked, ID-only query; the owner's tenant SQL exemption matches exactly this statement. */
    public const string OUTSIDE_CLUB_SQL = 'SELECT v.id, v.club_staff_id, s.user_id, s.club_id, v.status FROM org_club_staff_verifications AS v JOIN org_club_staff AS s ON s.id = v.club_staff_id WHERE s.user_id = ? AND s.club_id <> ? AND v.status = ? ORDER BY v.id LIMIT 1 FOR UPDATE OF v';

    public function forApplicantOutsideClub(string $userId, string $clubId): ?string
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Reuse требует creation-транзакцию и блокировку источника.');
        }
        $source = DB::selectOne(self::OUTSIDE_CLUB_SQL, [$userId, $clubId, 'approved']);

        if ($source === null) {
            return null;
        }
        if (! $source instanceof \stdClass || ! is_string($source->id)) {
            throw new LogicException('Источник должен возвращать UUID-проекцию.');
        }

        return $source->id;
    }
}
