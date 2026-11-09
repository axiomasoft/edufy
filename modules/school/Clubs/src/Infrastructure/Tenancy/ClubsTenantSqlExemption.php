<?php

declare(strict_types=1);

namespace Clubs\Infrastructure\Tenancy;

use Clubs\Infrastructure\Vetting\ApprovedClubVerificationReader;
use Edufy\Kernel\Tenancy\OwnerFrameSqlExemption;
use Illuminate\Database\Connection;

/** Read-only operational detectors of this owner inspect all schools to return violating rows (not a tenant-filtered boolean); no write capability is delegated. Former inline prefix of the platform tenant SQL guard (review A F1). */
final class ClubsTenantSqlExemption extends OwnerFrameSqlExemption
{
    protected function selectFramePrefixes(): array
    {
        return [
            'Clubs\\Domain\\Detectors\\',
            'Clubs\\Infrastructure\\Detectors\\',
        ];
    }

    /**
     * FSM-20 / D246: the reader may reuse only its own applicant's approved verification from a different club with
     * its fixed, locked, ID-only query; no general cross-school model access is granted.
     */
    public function bypassesSchoolCarrier(string $sql, array $bindings, string $table, array $frames, Connection $connection): bool
    {
        if (! in_array($table, ['org_club_staff_verifications', 'org_club_staff'], true)
            || $sql !== ApprovedClubVerificationReader::OUTSIDE_CLUB_SQL
            || count($bindings) !== 3 || $bindings[2] !== 'approved') {
            return false;
        }
        foreach ($frames as $frame) {
            if (($frame['class'] ?? '') === ApprovedClubVerificationReader::class && ($frame['function'] ?? '') === 'forApplicantOutsideClub') {
                return true;
            }
        }

        return false;
    }
}
