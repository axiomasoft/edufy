<?php

declare(strict_types=1);

use Billing\Domain\Models\CreditAccount;
use Billing\Domain\Models\Entitlement;
use Edufy\Tools\Testing\OwnerApplications;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 5).'/tools/testing/OwnerApplications.php';
OwnerApplications::boot('commerce');
$input = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);
if (($input['action'] ?? null) === 'cleanup') {
    $account = CreditAccount::query()->whereKey($input['account'])->where('holder_type', 'SchoolOrg\\Domain\\Models\\School')->where('holder_id', $input['school'])->firstOrFail();
    Entitlement::query()->whereKey($input['id'])->where('account_id', $account->id)->where('feature_code', 'agent:lesson_summary')->delete();
    if ($input['account_created']) {
        $account->delete();
    }
    echo json_encode(['cleaned' => true], JSON_THROW_ON_ERROR);

    return;
}
$account = CreditAccount::query()->firstOrCreate(['holder_type' => 'SchoolOrg\\Domain\\Models\\School', 'holder_id' => $input['school']], ['balance' => '0.0000']);
$grant = Entitlement::query()->updateOrCreate(['account_id' => $account->id, 'feature_code' => 'agent:lesson_summary'], ['enabled' => $input['enabled']]);
echo json_encode(['id' => $grant->id, 'account' => $account->id, 'account_created' => $account->wasRecentlyCreated,
    'login' => DB::selectOne('SELECT session_user AS login')->login], JSON_THROW_ON_ERROR);
