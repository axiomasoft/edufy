<?php

declare(strict_types=1);
$root = dirname(__DIR__, 5);
$paths = [];
foreach (['SchoolOrg','Contingent','Timetable','Journal','Analytics'] as $module) foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/Modules/'.$module, FilesystemIterator::SKIP_DOTS)) as $file) {
    if ($file->getExtension() === 'php') { $paths[] = $file->getPathname(); }
}
foreach (json_decode(file_get_contents(__DIR__.'/related-school-moves.json'), true, flags: JSON_THROW_ON_ERROR)['moves'] as $move) { $paths[] = $root.'/'.$move['destination']; }
$paths[] = __DIR__.'/probe.php';
sort($paths);
foreach ($paths as $path) {
    $process = proc_open([PHP_BINARY, '-l', $path], [['pipe','r'],['pipe','w'],['pipe','w']], $pipes);
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
    fclose($pipes[1]);fclose($pipes[2]);
    if (proc_close($process) !== 0) { fwrite(STDERR, $output);exit(1); }
}
echo json_encode(['php' => PHP_VERSION, 'status' => 'syntax_passed', 'files' => count($paths)])."\n";
