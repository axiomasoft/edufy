<?php

declare(strict_types=1);

namespace App\Runtime;

use Illuminate\Console\Application;
use Symfony\Component\Console\Command\Command;

final class RuntimeConsoleApplication extends Application
{
    protected function getDefaultCommands(): array
    {
        // Even Symfony help/list/completion are explicit manifest commands.
        return [];
    }

    public function resolve($command)
    {
        $class = is_object($command) ? $command::class : $command;
        $runtime = $this->laravel;
        if ($runtime->selection->isBuild() && in_array($class, [CompileConfigCache::class, CompileRouteCache::class, CompileEventCache::class], true)) {
            return parent::resolve($command);
        }
        $matches = array_filter($runtime->composition->records('command', false), static fn (array $record): bool => ($record['class'] ?? $record['target']) === $class);
        if ($matches === []) {
            throw new \RuntimeException('Unlisted command class: '.$class);
        }
        $active = array_filter($matches, $runtime->composition->enabled(...));
        $runtime->compositionTrace->record('commands', ['class' => $class, 'active' => $active !== [], 'record_ids' => array_keys($matches)]);
        if ($active === []) {
            return null;
        }
        foreach ($active as $record) {
            if ($record['disposition'] === 'pending_capability') {
                return parent::addCommand(new UnavailableCommand($record));
            }
        }

        return parent::resolve($command);
    }

    public function addCommand(Command|callable $command): ?Command
    {
        // Default Symfony commands are constructed by the parent before Laravel fields are set.
        if (! isset($this->laravel)) {
            return parent::addCommand($command);
        }
        if (is_callable($command) && ! $command instanceof Command) {
            throw new \RuntimeException('Anonymous command factories are not declared runtime commands.');
        }
        $runtime = $this->laravel;
        $class = $command::class;
        if ($runtime->selection->isBuild() && in_array($class, [CompileConfigCache::class, CompileRouteCache::class, CompileEventCache::class], true)) {
            return parent::addCommand($command);
        }
        $matches = array_filter($runtime->composition->records('command', false), static fn (array $record): bool => ($record['class'] ?? $record['target']) === $class);
        if ($matches === []) {
            throw new \RuntimeException('Unlisted command instance: '.$class);
        }
        if (array_filter($matches, $runtime->composition->enabled(...)) === []) {
            return null;
        }

        return parent::addCommand($command);
    }
}
