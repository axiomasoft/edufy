<?php
declare(strict_types=1);

// Standalone topology construction only; no Composer, provider, DB or callbacks.
$root = dirname(__DIR__, 5);
foreach (['packages/kernel/src/Platform/Contracts/NamedTransition.php',
          'packages/kernel/src/Platform/Contracts/NamedCreationTransition.php',
          'Modules/Clubs/src/Domain/Fsm/ClubMembershipMachine.php',
          'Modules/Clubs/src/Domain/Fsm/ClubVettingMachine.php'] as $path) {
    require $root.'/'.$path;
}
$machines = [new Clubs\Domain\Fsm\ClubMembershipMachine(), new Clubs\Domain\Fsm\ClubVettingMachine()];
$result = ['php_version' => PHP_VERSION, 'provider_invoked' => false, 'callbacks_executed' => 0,
           'composer_loaded' => false, 'transitions' => [], 'creations' => []];
foreach ($machines as $machine) {
    foreach ($machine->transitions() as $edge) {
        $result['transitions'][] = ['name' => $edge->name, 'from' => $edge->from, 'to' => $edge->to,
            'callbacks' => array_map(fn ($x) => ['role' => $x, 'closure' => $edge->$x instanceof Closure], ['guard','policy','action'])];
    }
    foreach ($machine instanceof Clubs\Domain\Fsm\ClubVettingMachine ? ['creation','fastTrackCreation'] : ['creation'] as $method) {
        $edge = $machine->$method();
        $result['creations'][] = ['name' => $edge->name, 'from' => $edge->from, 'to' => $edge->to,
            'callbacks' => array_map(fn ($x) => ['role' => $x, 'closure' => $edge->$x instanceof Closure], ['guard','policy','action'])];
    }
}
$result['business_callback_instances'] = 3 * (count($result['transitions']) + count($result['creations']));
$result['included_files'] = get_included_files();
if (count($result['transitions']) !== 18 || count($result['creations']) !== 3 || $result['business_callback_instances'] !== 63) {
    throw new RuntimeException('Academy topology differs from inspected source');
}
echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n";
