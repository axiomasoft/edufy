<?php

declare(strict_types=1);

namespace Clubs\Infrastructure\Clients\Platform;

use Closure;
use Clubs\Application\Ports\Platform\LifecycleSchoolDirectory;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;

/** Current acknowledged IDs for the hold sweep; tenant inventory cannot supply acknowledgement authority. */
final readonly class HttpLifecycleSchoolDirectory implements LifecycleSchoolDirectory
{
    /** @param Closure(string): CallContext $context */
    public function __construct(private WireClient $client, private Closure $context) {}

    public function schoolIds(): iterable
    {
        $result = $this->client->call('platform.lifecycle_school_directory.school_ids', [], ($this->context)('lifecycle_school_directory.school_ids'));
        $ids = $result->ok() && ! $result->pending() && is_array($result->data) ? ($result->data['result'] ?? null) : null;
        if (! is_array($ids) || ! array_is_list($ids) || $ids === [] || array_filter($ids, static fn (mixed $id): bool => ! is_string($id) || $id === '') !== []) {
            throw new CapabilityUnavailable('school.platform.lifecycle_school_directory.school_ids', 'platform', 'wire:'.($result->error->value ?? 'contract_violation').':'.$result->outcome->value);
        }

        return $ids;
    }
}
