<?php

declare(strict_types=1);

namespace App\Runtime;

use Illuminate\Console\Command;

final class UnavailableCommand extends Command
{
    public function __construct(private readonly array $record)
    {
        $this->signature = $record['signature'] ?? $record['target'];
        parent::__construct();
    }

    public function handle(): never
    {
        $this->laravel->make(CompositionManifest::class)->requireOperation($this->record);
        throw new CapabilityUnavailable($this->record['id'], $this->laravel->selection->runtime(), 'implementation_pending');
    }
}
