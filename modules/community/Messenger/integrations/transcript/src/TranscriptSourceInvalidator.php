<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Chatom;

use AgenTools\Chatom\Bridge\BridgeFailure;
use AgenTools\Chatom\Contracts\SourceInvalidator;
use AgenTools\Chatom\Data\InvalidationReceipt;
use AgenTools\Chatom\Data\SourceInvalidation;
use AgenTools\Chatom\Platform\PostgresSourceInvalidator;
use AgenToolsPlatform\Core\Security\ExecutionContext;
use Edufy\Kernel\Tenancy\TenantContext;
use Messenger\Contracts\MessengerChannelRef;

/** Current authenticated request consumer of actual native source tombstones; no derived/erasure ACK or job grant. */
final readonly class TranscriptSourceInvalidator implements SourceInvalidator
{
    public function __construct(private TranscriptTextFactory $factory, private TenantContext $tenant,
        private ?TranscriptCleanupJobs $cleanup = null) {}

    public function invalidate(SourceInvalidation $invalidation): InvalidationReceipt
    {
        if ($this->cleanup instanceof TranscriptCleanupJobs) {
            return $this->cleanup->invalidate($invalidation);
        }

        if ($invalidation->dependency !== 'source' || $invalidation->source->channel === null
            || $invalidation->origin->value !== 'default' || $invalidation->space->value !== 'default') {
            throw new BridgeFailure('OWNER_CLEANUP_UNAVAILABLE');
        }
        $runtime = $this->factory->channel(new MessengerChannelRef($invalidation->source->channel), $invalidation);
        $context = ($runtime->context)('chatom.delivery');

        $invalidator = new PostgresSourceInvalidator($runtime->deliveries,
            static fn (SourceInvalidation $input): ExecutionContext => $context,
            new SchoolTranscriptTenantMapping($this->tenant));

        return $invalidator->invalidate($invalidation);
    }
}
