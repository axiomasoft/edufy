<?php

declare(strict_types=1);

use Edufy\Tools\Testing\OwnerApplications;
use Identity\Application\Principals\ExchangeActorCredential;
use Identity\Application\Sessions\IdentitySessionGate;
use Identity\Domain\Models\User;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 5).'/tools/testing/OwnerApplications.php';
OwnerApplications::boot('identity');
$input = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);
$user = User::query()->findOrFail($input['account']);
$session = app(IdentitySessionGate::class)->open($user, bin2hex(random_bytes(20)), 60);
$issued = app(ExchangeActorCredential::class)->execute($session, 'files');
echo json_encode(['login' => DB::selectOne('SELECT session_user AS login')->login] + $issued, JSON_THROW_ON_ERROR);
