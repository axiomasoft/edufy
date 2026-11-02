<?php

declare(strict_types=1);

use Billing\Domain\Models\CreditAccount;
use Billing\Domain\Models\CreditEntry;
use Billing\Domain\Models\Reservation;
use Billing\Tests\Support\BillingPolicy;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Tools\Testing\OwnerApplications;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 5).'/tools/testing/OwnerApplications.php';
OwnerApplications::boot('commerce');
require dirname(__DIR__).'/Support/BillingPolicy.php';
$input = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);
$result = app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($input): array {
    if (in_array($input['action'], ['seed', 'reuse_or_seed'], true)) {
        BillingPolicy::forPlatform();
        $account = $input['action'] === 'reuse_or_seed'
            ? CreditAccount::query()->where('holder_type', 'SchoolOrg\\Domain\\Models\\School')
                ->where('holder_id', $input['school'])->first() : null;
        $account ??= CreditAccount::query()->create(['holder_type' => 'SchoolOrg\\Domain\\Models\\School',
            'holder_id' => $input['school'], 'balance' => '10.0000']);

        return ['account' => $account->id, 'login' => DB::selectOne('SELECT session_user AS login')->login];
    }
    $account = CreditAccount::query()->findOrFail($input['account']);

    return ['balance' => $account->balance, 'reservations' => Reservation::query()->where('account_ref', $account->id)->count(),
        'captures' => CreditEntry::query()->where('account_id', $account->id)->where('reference_type', 'bil_reservation')->count()];
});
echo json_encode($result, JSON_THROW_ON_ERROR);
