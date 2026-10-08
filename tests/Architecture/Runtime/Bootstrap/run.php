<?php

declare(strict_types=1);

try {
    $results = [];
    foreach (['preflight.php', 'framework.php', 'cache-bundle.php', 'concurrency.php'] as $script) {
        $pipes = [];
        $process = proc_open([PHP_BINARY, __DIR__.'/'.$script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (! is_resource($process)) {
            throw new RuntimeException('Could not start isolated fixture: '.$script);
        }
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);
        if ($exit !== 0 || $stderr !== '') {
            throw new RuntimeException($script.' failed: '.$stdout.$stderr);
        }
        $results[$script] = json_decode($stdout, true, flags: JSON_THROW_ON_ERROR);
    }
    echo json_encode(['php' => PHP_VERSION, 'fixtures' => $results], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n";
} catch (Throwable $exception) {
    fwrite(STDERR, $exception->getMessage()."\n");
    exit(1);
}
