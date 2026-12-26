<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Tariffler\Quotas;

use DateTimeImmutable;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\WireException;
use Tariffler\Core\Data\Ref;
use Tariffler\Quotas\Funding\FundingCalendar;
use Tariffler\Quotas\Funding\GrantLedger;
use Tariffler\Quotas\Funding\GrantSchedule;
use Tariffler\Quotas\Funding\MinorUnits;

final readonly class MinistryQuotaDelegationService
{
    public function __construct(private GrantLedger $ledger) {}

    public function fundYear(Ref $ministry, DateTimeImmutable $from, string $monthlyMinor, FundingCalendar $calendar,
        callable $ensurePool, callable $issue): string
    {
        $quantity = MinorUnits::validate($monthlyMinor);
        $pool = $ensurePool($ministry);
        $schedule = new Ref('edufy', 'grant_schedule', $ministry->externalId);
        $end = $from;
        for ($month = 0; $month < 12; $month++) {
            $end = $calendar->period($end)['end'];
        }
        foreach (GrantSchedule::occurrences($schedule, $from, $end, $calendar) as $period) {
            $issue($pool, $period['occurrence_key'], $ministry, $quantity, $period['starts_at'], $period['expires_at'], $schedule, 100);
        }

        return $pool;
    }

    public function requirePublicSchool(Ref $ministry, array $school): void
    {
        if ($school['ownership_kind'] === 'private') {
            throw new WireException(ErrorCode::Invalid, [['pointer' => '/payload/school_id', 'reason' => 'private_school_cannot_receive_ministry_delegation']]);
        }
        if ($school['ministry_id'] !== $ministry->externalId
            || ! in_array($school['billing_mode'], ['ministry_delegated', 'delegated_plus_topup'], true)) {
            throw new WireException(ErrorCode::Forbidden);
        }
    }

    public function transfer(string $donor, string $recipient, Ref $beneficiary, string $quantity,
        DateTimeImmutable $effectiveAt, callable $proof): string
    {
        $input = GrantLedger::transferInput($recipient, $beneficiary, $quantity, $effectiveAt);
        $receipt = $this->ledger->transferGrant($proof(GrantLedger::TRANSFER_GRANT, $donor, 0, $input),
            $recipient, $beneficiary, $quantity, $effectiveAt);
        if ($receipt->resultRef === null) {
            throw new WireException(ErrorCode::Conflict);
        }

        return $receipt->operationKey;
    }
}
