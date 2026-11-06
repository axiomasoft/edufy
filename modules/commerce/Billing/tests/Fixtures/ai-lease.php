<?php

declare(strict_types=1);

use Billing\Application\Grants\ResetGrants;
use Billing\Application\Reservations\ReservationRejected;
use Billing\Application\Reservations\ReserveCredits;
use Billing\Contracts\CreditLedger;
use Billing\Domain\Models\CreditAccount;
use Billing\Domain\Models\CreditEntry;
use Billing\Domain\Models\Entitlement;
use Billing\Domain\Models\Reservation;
use Billing\Tests\Support\BillingPolicy;
use Edufy\Kernel\Tenancy\BelongsToTenant;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Tools\Testing\OwnerApplications;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require dirname(__DIR__, 5).'/tools/testing/OwnerApplications.php';
OwnerApplications::boot('commerce');
require dirname(__DIR__).'/Support/BillingPolicy.php';

#[Table(name: 'carrier_audit')]
final class LeaseAuditRow extends Model
{
    use BelongsToTenant;
}

#[Table(name: 'carrier_outbox')]
final class LeaseOutboxRow extends Model {}

$input = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);
$result = app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($input): array {
    $login = DB::selectOne('SELECT session_user AS login')->login;
    if ($input['action'] === 'seed') {
        BillingPolicy::forPlatform();
        BillingPolicy::forSchool($input['school']);
        $account = CreditAccount::query()->create(['holder_type' => 'SchoolOrg\\Domain\\Models\\School', 'holder_id' => $input['school'], 'balance' => '0.0000']);
        app(CreditLedger::class)->grant($account->id, '10.0000', '2026-08');
        Entitlement::query()->create(['account_id' => $account->id, 'feature_code' => 'ai_credits', 'enabled' => true, 'value' => '1.0000', 'reset_interval' => 'month']);
        Entitlement::query()->create(['account_id' => $account->id, 'feature_code' => 'agent:lesson_summary', 'enabled' => true]);

        return ['account' => $account->id, 'login' => $login];
    }
    if ($input['action'] === 'lease') {
        Reservation::query()->whereKey($input['reservation'])->update(['lease_until' => $input['until']]);

        return ['login' => $login];
    }
    if ($input['action'] === 'entitlement') {
        Entitlement::query()->where('account_id', $input['account'])->where('feature_code', 'agent:lesson_summary')
            ->update(['enabled' => $input['enabled']]);

        return ['login' => $login];
    }
    if ($input['action'] === 'compete') {
        if (isset($input['barrier'])) {
            touch($input['barrier'].'.'.getmypid());
            $deadline = microtime(true) + 10;
            while (! is_file($input['barrier'])) {
                microtime(true) < $deadline || throw new RuntimeException('Commerce competitor barrier timed out.');
                usleep(10_000);
            }
        }
        try {
            $ledger = app(CreditLedger::class);
            match ($input['kind']) {
                'reserve' => app(ReserveCredits::class)->reserve('ai', (string) Str::uuid7(), str_repeat('a', 64), $input['account'], 20000, 'competing', 300),
                'refund' => $ledger->refund($input['account'], '2.0000', 'payment', (string) Str::uuid7()),
                'debit' => $ledger->consume($input['account'], '2.0000', 'other', (string) Str::uuid7()),
                'reset' => app(ResetGrants::class)->execute('2026-09'),
            };
            $outcome = 'applied';
        } catch (ReservationRejected|LogicException) {
            $outcome = 'denied';
        }

        return ['login' => $login, 'outcome' => $outcome];
    }
    $account = CreditAccount::query()->findOrFail($input['account']);
    $reservation = Reservation::query()->where('account_ref', $account->id)->sole();

    return ['login' => $login, 'balance' => $account->balance, 'state' => $reservation->state, 'reservation' => $reservation->id,
        'until' => $reservation->lease_until->toIso8601String(), 'revision' => $reservation->revision,
        'captures' => CreditEntry::query()->where('account_id', $account->id)->where('reference_type', 'bil_reservation')->count(),
        'expiry' => CreditEntry::query()->where('account_id', $account->id)->where('entry_type', 'expiry')->count(),
        'commands' => DB::table('bil_wire_commands')->count(),
        'command' => isset($input['operation']) ? (array) DB::table('bil_wire_commands')->where('caller_service', 'ai')->where('operation_id', $input['operation'])->first() : null,
        'outbox' => LeaseOutboxRow::query()->count(), 'audit' => LeaseAuditRow::query()->count()];
});
echo json_encode($result, JSON_THROW_ON_ERROR);
