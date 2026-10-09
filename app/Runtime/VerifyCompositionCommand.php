<?php

declare(strict_types=1);

namespace App\Runtime;

use Illuminate\Console\Command;

/** A2 composition observation; business capabilities have separate acceptance. */
final class VerifyCompositionCommand extends Command
{
    protected $signature = 'runtime:composition-check';
    protected $description = 'Observe the selected process composition without business I/O';

    public function handle(): int
    {
        $app = $this->laravel;
        if (! $app instanceof RuntimeApplication) {
            throw new \LogicException('Composition observation needs the selected runtime application.');
        }
        $this->line(json_encode(CompositionObservation::collect($app), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

        return self::SUCCESS;
    }
}
