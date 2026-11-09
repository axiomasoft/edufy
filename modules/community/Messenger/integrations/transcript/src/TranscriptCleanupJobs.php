<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Chatom;

use AgenTools\Chatom\Contracts\SourceInvalidator;
use AgenTools\Chatom\Data\InvalidationReceipt;
use AgenTools\Chatom\Data\SourceInvalidation;
use Closure;

/** Trusted deployment resolver obtains a current exact Platform credential outside the queue envelope. */
final readonly class TranscriptCleanupJobs implements SourceInvalidator
{
    /** @param Closure(SourceInvalidation):TranscriptCleanup $resolve */
    public function __construct(private Closure $resolve) {}

    public function invalidate(SourceInvalidation $invalidation): InvalidationReceipt
    {
        return ($this->resolve)($invalidation)->invalidate($invalidation);
    }
}
