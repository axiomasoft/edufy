<?php

declare(strict_types=1);

namespace AiCore\Presentation\Console;

use AiCore\Application\Usage\CloseSourceUsageWindow;
use Illuminate\Console\Command;

final class CloseUsageWindowCommand extends Command
{
    protected $signature = 'ai:close-usage-window {window} {generation=1}';

    protected $description = 'Sign and enqueue the completeness proof for a registered producer window';

    public function handle(CloseSourceUsageWindow $close): int
    {
        $payload = $close->close($this->argument('window'), (int) $this->argument('generation'));
        $this->line(json_encode($payload, JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
