<?php
declare(strict_types=1);
// Standalone syntax experiment only, never an immutable artifact primary.
define('LARAVEL_START', microtime(true));
require_once __DIR__.'/compile-target.php';
source_load_v2_compile();
