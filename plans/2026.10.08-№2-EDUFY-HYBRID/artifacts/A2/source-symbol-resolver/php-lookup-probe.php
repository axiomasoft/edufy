<?php
namespace ProbeGlobal { function foo() { return 'imported'; } const VALUE = 'imported_constant'; }
namespace ProbeShadow { $GLOBALS['probe']['forward_shadow'] = strlen('ab'); function strlen($value) { return 99; } }
namespace ProbeImports { use function ProbeGlobal\foo as alias; use const ProbeGlobal\VALUE as ALIAS; $GLOBALS['probe']['function_import'] = ALIAS.' '.ALIAS; $GLOBALS['probe']['alias_call'] = ALIAS().' '.alias(); }
namespace ProbeAbsent { if (false) { function strlen($value) { return 88; } } $GLOBALS['probe']['conditional_absent_fallback'] = strlen('abc'); }
namespace ProbeMissing { foreach ([static fn() => qualified\strlen('abc'), static fn() => namespace\strlen('abc')] as $index => $call) { try { $call(); } catch (\Error $error) { $GLOBALS['probe']['qualified_missing_'.$index] = $error->getMessage(); } } }
namespace ProbeConst { try { $GLOBALS['probe']['const_before'] = VALUE; } catch (\Error $error) { $GLOBALS['probe']['const_before'] = $error->getMessage(); } const VALUE = 7; $GLOBALS['probe']['const_after'] = VALUE; }
namespace ProbeBody { function read() { return VALUE; } try { read(); } catch (\Error $error) { $GLOBALS['probe']['body_before_const'] = $error->getMessage(); } const VALUE = 8; $GLOBALS['probe']['body_after_const'] = read(); }
namespace ProbeClass { try { new strlen(); } catch (\Error $error) { $GLOBALS['probe']['class_no_fallback'] = $error->getMessage(); } class Holder { const VALUE = 3; } try { VALUE; } catch (\Error $error) { $GLOBALS['probe']['class_const_distinct'] = $error->getMessage(); } }
namespace ProbeDynamic { use function ProbeGlobal\foo as strlen; $call = 'strlen'; $GLOBALS['probe']['dynamic_no_import'] = $call('abc'); }
namespace ProbeCase { const Mixed = 4; $GLOBALS['probe']['constant_namespace_case'] = \probecase\Mixed; try { mixed; } catch (\Error $error) { $GLOBALS['probe']['constant_terminal_case'] = $error->getMessage(); } }
namespace { echo json_encode(['php_version' => PHP_VERSION, 'cases' => $GLOBALS['probe']], JSON_THROW_ON_ERROR)."\n"; }
