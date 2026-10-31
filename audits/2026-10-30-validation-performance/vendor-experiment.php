<?php

declare(strict_types=1);

// Microbenchmark of preparation algorithms only. Invoke with heavy + suite-install locks held.
require dirname(__DIR__, 2).'/tools/bin/lib/suite-vendor.php';

$root = dirname(__DIR__, 2);
$samples = [];
$noUnexpectedRebuild = static fn (): int => 97;
for ($round = 0; $round < 3; $round++) {
    foreach ($round % 2 === 0 ? ['rsync', 'php'] : ['php', 'rsync'] as $algorithm) {
        $started = hrtime(true);
        $services = [];
        foreach (['commerce', 'identity', 'platform'] as $service) {
            $syncStarted = hrtime(true);
            $sync = $algorithm === 'rsync'
                ? vendorSync($root, $service, $noUnexpectedRebuild)
                : \EdufyTools\suiteVendorSync($root, $service, $noUnexpectedRebuild);
            $syncSeconds = (hrtime(true) - $syncStarted) / 1e9;
            $checkStarted = hrtime(true);
            $check = vendorCheck($root, $service); // Unchanged canonical checksum comparator on every variant.
            $services[] = ['service' => $service, 'sync_exit' => $sync, 'check_exit' => $check,
                'sync_s' => $syncSeconds, 'check_s' => (hrtime(true) - $checkStarted) / 1e9];
            if ($sync !== 0 || $check !== 0) {
                fwrite(STDERR, "vendor experiment: unexpected setup/autoload/drift, stop\n");
                exit(1);
            }
        }
        $sample = ['round' => $round, 'algorithm' => $algorithm, 'elapsed_s' => (hrtime(true) - $started) / 1e9,
            'services' => $services, 'outcome' => 'completed'];
        $samples[] = $sample;
        echo json_encode($sample, JSON_THROW_ON_ERROR)."\n";
    }
}
