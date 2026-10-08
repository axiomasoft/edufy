<?php
return 'early-return';
function source_load_compile(): string {
    $GLOBALS['effects']++;
    return 'compile-function';
}
