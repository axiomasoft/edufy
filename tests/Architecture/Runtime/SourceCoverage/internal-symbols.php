<?php

declare(strict_types=1);

// No Composer or product autoload: only symbols actually internal to this target PHP.
$classes = array_filter(array_merge(get_declared_classes(), get_declared_interfaces(), get_declared_traits()),
    static fn (string $name): bool => (new ReflectionClass($name))->isInternal());
$functions = get_defined_functions()['internal'];
$constants = [];
foreach (get_defined_constants(true) as $extension => $values) {
    if ($extension !== 'user') {
        $constants = array_merge($constants, array_keys($values));
    }
}
$constants = array_values(array_unique(array_merge($constants, ['null', 'true', 'false'])));
sort($classes);
sort($functions);
sort($constants);
echo json_encode(['classes' => array_values($classes), 'functions' => $functions, 'constants' => $constants], JSON_THROW_ON_ERROR)."\n";
