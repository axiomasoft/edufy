<?php

declare(strict_types=1);

namespace App\Runtime;

use Illuminate\Foundation\Console\Kernel;
use Symfony\Component\EventDispatcher\EventDispatcher;

final class RuntimeConsoleKernel extends Kernel
{
    protected function shouldDiscoverCommands() { return false; }

    public function call($command, array $parameters = [], $outputBuffer = null)
    {
        $record = is_string($command) ? $this->app->composition->recordFor('command', $command) : null;
        if ($record === null || ! $this->app->composition->enabled($record)) {
            throw new \RuntimeException('Nested command is outside this process composition.');
        }
        $this->app->composition->requireOperation($record);

        return parent::call($command, $parameters, $outputBuffer);
    }

    protected function commands()
    {
        $this->commands = [];
        foreach ($this->app->composition->records('command') as $record) {
            if (isset($record['class'])) {
                $this->commands[] = $record['class'];
            }
        }
        if ($this->app->selection->isBuild()) {
            $this->commands = [...$this->commands, CompileConfigCache::class, CompileRouteCache::class, CompileEventCache::class];
        }
        $this->commands = array_values(array_unique($this->commands));
    }

    protected function getArtisan()
    {
        if ($this->artisan === null) {
            $this->artisan = (new RuntimeConsoleApplication($this->app, $this->events, $this->app->version()))
                ->resolveCommands($this->commands)->setContainerCommandLoader();
            if ($this->symfonyDispatcher instanceof EventDispatcher) {
                $this->artisan->setDispatcher($this->symfonyDispatcher);
                $this->artisan->setSignalsToDispatchEvent();
            }
        }

        return $this->artisan;
    }
}
