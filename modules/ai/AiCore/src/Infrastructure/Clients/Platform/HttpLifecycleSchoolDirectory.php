<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Clients\Platform;

use AiCore\Application\Ports\Platform\LifecycleSchoolDirectory;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Illuminate\Support\Str;

/** Existing current acknowledgement only; no membership, principal or account admission authority. */
final readonly class HttpLifecycleSchoolDirectory implements LifecycleSchoolDirectory
{
    public function __construct(private WireClient $client) {}

    public function schoolIds(): iterable
    {
        $result = $this->client->call('platform.lifecycle_school_directory.school_ids', [], new CallContext(
            (string) Str::uuid7(), (string) Str::uuid7(), ['type' => 'platform', 'owner' => 'platform', 'id' => null, 'purpose' => 'lifecycle_school_directory.school_ids'],
        ));
        $ids = $result->ok() && ! $result->pending() && is_array($result->data) ? ($result->data['result'] ?? null) : null;
        if (! is_array($ids) || ! array_is_list($ids) || $ids === [] || array_filter($ids, static fn (mixed $id): bool => ! is_string($id) || $id === '') !== []) {
            throw new CapabilityUnavailable('ai.platform.lifecycle_school_directory.school_ids', 'platform', 'current_acknowledgement_unavailable');
        }

        return $ids;
    }
}
