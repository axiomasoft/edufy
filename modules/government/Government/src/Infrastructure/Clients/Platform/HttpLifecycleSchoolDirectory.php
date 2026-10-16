<?php

declare(strict_types=1);

namespace Government\Infrastructure\Clients\Platform;

use Closure;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Government\Application\Ports\Platform\LifecycleSchoolDirectory;

/** Current acknowledged ids only; the protocol supplies no historical membership, revision or pagination. */
final readonly class HttpLifecycleSchoolDirectory implements LifecycleSchoolDirectory
{
    /** @param Closure(string): CallContext $context */
    public function __construct(private WireClient $client, private Closure $context) {}

    public function schoolIds(): array
    {
        $result = $this->client->call('platform.lifecycle_school_directory.school_ids', [], ($this->context)('lifecycle_school_directory.school_ids'));
        $ids = $result->ok() && is_array($result->data) ? ($result->data['result'] ?? null) : null;
        // Match the real owner's fail-closed semantics, including an empty acknowledgement.
        if (! is_array($ids) || ! array_is_list($ids) || $ids === [] || array_filter($ids, static fn (mixed $id): bool => ! is_string($id) || $id === '') !== []) {
            throw new CapabilityUnavailable('government.platform.lifecycle_school_directory.school_ids', 'platform', 'wire:'.($result->error->value ?? 'contract_violation').':'.$result->outcome->value);
        }

        return $ids;
    }
}
