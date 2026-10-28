<?php

declare(strict_types=1);

namespace Edufy\Runtime\Console;

use Edufy\Runtime\Observability\CarrierMetrics;
use Edufy\Runtime\ServiceIdentity;
use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository;

/** Prints the service's transport metrics as one JSON document. Labels carry the service id only, never tenant or account ids. */
final class MetricsCommand extends Command
{
    protected $signature = 'runtime:metrics';

    protected $description = 'Print outbox/inbox metrics of this service as JSON';

    public function handle(ServiceIdentity $service, CarrierMetrics $metrics, Repository $config): int
    {
        $hasSchema = $config->get('runtime.schema') !== null;
        $this->line(json_encode([
            'service' => $service->id,
            'outbox' => $hasSchema ? $metrics->outbox() : null,
            'inbox' => $hasSchema ? $metrics->inbox() : null,
        ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return self::SUCCESS;
    }
}
