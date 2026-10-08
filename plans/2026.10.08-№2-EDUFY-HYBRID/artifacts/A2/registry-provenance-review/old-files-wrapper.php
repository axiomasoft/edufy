<?php
// Compatibility replay of the unchanged legacy registration-only harness.
// Exact moved public declarations are preloaded; no bootstrap/application/DB.
$registryRepository = dirname(__DIR__, 5);
foreach (['AttachmentKind', 'FileVisibility', 'ScanStatus', 'FileData', 'AttachableVisibility'] as $registryMovedContract) {
    require $registryRepository.'/packages/contracts/files/src/'.$registryMovedContract.'.php';
}
if (! in_array('--registration-only', $argv, true)) { throw new LogicException('registration-only CLI flag required'); }
require $registryRepository.'/Modules/Files/tests/a2-composition.php';
