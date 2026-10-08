<?php
return;
if (!function_exists('source_load_guarded')) {
    function source_load_guarded(): string { $GLOBALS['effects']++; return 'guarded-function'; }
}
