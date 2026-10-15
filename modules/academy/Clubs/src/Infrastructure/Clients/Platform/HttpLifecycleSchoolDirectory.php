<?php

declare(strict_types=1);

namespace Clubs\Infrastructure\Clients\Platform;

use Closure;
use Clubs\Application\Ports\Platform\LifecycleSchoolDirectory;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;

/** C3.1: the school list for the prescreen hold sweep comes from platform.lifecycle_school_directory.school_ids. */
final readonly class HttpLifecycleSchoolDirectory implements LifecycleSchoolDirectory
{
    /** @param Closure(string): CallContext $context */
    public function __construct(private WireClient $client, private Closure $context) {}

    public function schoolIds(): iterable
    {
        $result = $this->client->call('platform.lifecycle_school_directory.school_ids', [], ($this->context)('lifecycle_school_directory.school_ids'));
        $ids = $result->ok() && is_array($result->data) ? ($result->data['result'] ?? null) : null;
        if (! is_array($ids) || array_filter($ids, static fn (mixed $id): bool => ! is_string($id)) !== []) {
            throw new CapabilityUnavailable('academy.platform.lifecycle_school_directory.school_ids', 'platform', 'wire:'.($result->error->value ?? 'contract_violation').':'.$result->outcome->value);
        }

        return array_values($ids);
    }
}
