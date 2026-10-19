<?php

declare(strict_types=1);

namespace SourceGateFixture;

use AbsentOwner\MissingService;
use Illuminate\Console\Command;

final class ConsoleCommand extends Command
{
    protected $signature = 'source:pending';

    public function __construct()
    {
        $GLOBALS['source_gate_effects']['constructor']++;
        parent::__construct();
    }

    public function handle(): void
    {
        $GLOBALS['source_gate_effects']['callback']++;
        new MissingService;
    }

    public function __serialize(): array
    {
        $GLOBALS['source_gate_effects']['serialize']++;

        return [];
    }

    public function __unserialize(array $data): void
    {
        $GLOBALS['source_gate_effects']['unserialize']++;
    }

    public function failed(): void
    {
        $GLOBALS['source_gate_effects']['failed']++;
    }
}
