<?php

declare(strict_types=1);

use Clubs\Application\Ports\Identity\ParentRelationshipReader;
use Clubs\Application\Ports\Platform\SettingsPort;
use Clubs\Contracts\ClubMembershipService;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\ServiceWorker;
use Illuminate\Support\Facades\DB;

require getenv('EDUFY_TEST_APP').'/vendor/autoload.php';
ServiceWorker::boot();
config()->set('database.connections.pgsql.username', getenv('EDUFY_TEST_OWNER_RUNTIME'));
config()->set('database.connections.pgsql.password', getenv('EDUFY_TEST_OWNER_PASSWORD'));
DB::purge('pgsql');
if (DB::selectOne('SELECT session_user AS login')->login !== 'academy_runtime') {
    throw new RuntimeException('Membership worker requires the actual academy_runtime LOGIN.');
}
$input = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);
$barrier = function () use ($input): void {
    if (DB::connection()->transactionLevel() !== 0) {
        throw new RuntimeException('Owner observation under membership transaction.');
    }
    touch($input['barrier'].'.'.$input['side']);
    $deadline = microtime(true) + 10;
    while (! is_file($input['barrier'].'.release')) {
        if (microtime(true) > $deadline) {
            throw new RuntimeException('Membership observation barrier timed out.');
        }
        usleep(10_000);
    }
};
// Explicit foreign facts, never an assertion about end-user principal or provider availability.
$settings = Mockery::mock(SettingsPort::class);
$settings->shouldReceive('resolve')->andReturnUsing(function () use ($barrier): bool {
    $barrier();

    return false;
});
app()->instance(SettingsPort::class, $settings);
$parents = Mockery::mock(ParentRelationshipReader::class);
$parents->shouldReceive('childrenAmong')->andReturnUsing(function (string $parent, array $students) use ($barrier, $input): array {
    $barrier();

    return $parent === $input['parent'] && $students === [$input['student']] ? $students : [];
});
app()->instance(ParentRelationshipReader::class, $parents);
$result = app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($input): array {
    try {
        $service = app(ClubMembershipService::class);
        $input['operation'] === 'request'
            ? $service->request($input['club'], $input['student'], $input['parent'])
            : $service->activate($input['member'], $input['leader']);

        return ['result' => 'accepted', 'login' => DB::selectOne('SELECT session_user AS login')->login];
    } catch (LogicException $error) {
        return ['result' => 'denied', 'message' => $error->getMessage()];
    }
});
echo json_encode($result, JSON_THROW_ON_ERROR);
