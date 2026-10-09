<?php

declare(strict_types=1);

namespace Edufy\Runtime;

use Illuminate\Console\Command;

/** Console command placeholder for a declared operation whose implementation is pending. */
final class UnavailableCommand extends Command
{
    public function __construct(string $signature, private readonly string $operation, private readonly string $owner, private readonly string $reason = 'implementation_pending')
    {
        $this->signature = $signature;
        $this->description = 'Unavailable: '.$operation;
        parent::__construct();
    }

    public function handle(): never
    {
        throw new CapabilityUnavailable($this->operation, $this->owner, $this->reason);
    }
}
