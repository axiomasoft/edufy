<?php
$root = dirname(__DIR__, 5);
$stage = $root.'/storage/hybrid/academy-implementation/probe-tree';
$count = 0;
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($stage, FilesystemIterator::SKIP_DOTS)) as $file) {
    if ($file->getExtension() !== 'php') continue;
    exec('php -l '.escapeshellarg($file->getPathname()).' 2>&1', $output, $code);
    if ($code !== 0) throw new LogicException(implode("\n", $output));
    ++$count; $output = [];
}
echo json_encode(['php'=>PHP_VERSION,'linted'=>$count])."\n";
