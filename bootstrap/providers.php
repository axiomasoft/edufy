<?php

// Kept as a closed compatibility entrypoint; ApplicationBuilder does not scan it.
require_once __DIR__.'/runtime.php';
$receipt = edufy_runtime_preflight(dirname(__DIR__));

$providers = $receipt['composition']['profiles'][$receipt['runtime']]['processes'][$receipt['process']]['providers'];
$records = $receipt['composition']['records'];

return array_values(array_filter($providers, static function (string $provider) use ($records): bool {
    foreach ($records as $record) {
        if ($record['kind'] === 'provider' && $record['target'] === $provider) {
            return ($record['registration_mode'] ?? null) === 'configured';
        }
    }

    throw new RuntimeException('Provider record is required: '.$provider);
}));
