<?php
declare(strict_types=1);
putenv('FILES_A2_VENDOR_BASE=/app/vendor');
$argv[] = '--require-foreign-absent';
require '/app/storage/hybrid/contextual-di-runtime-implementation/files-stage-accepted/Modules/Files/tests/a2-composition.php';
