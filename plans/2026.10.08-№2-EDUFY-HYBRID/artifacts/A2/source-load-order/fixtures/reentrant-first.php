<?php
$GLOBALS['reentrant_observation'] = [
    'loader_returned' => LoadOrderLoader::getLoader() instanceof stdClass,
    'first_marked_before_require' => $GLOBALS['__composer_autoload_files']['first'] === true,
    'later_target_exists' => function_exists('source_load_compile'),
];
