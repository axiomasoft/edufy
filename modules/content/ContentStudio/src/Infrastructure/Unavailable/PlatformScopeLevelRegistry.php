<?php

declare(strict_types=1);

namespace ContentStudio\Infrastructure\Unavailable;

use ContentStudio\Application\Ports\Platform\ScopeLevelDescriptor;
use ContentStudio\Application\Ports\Platform\ScopeLevelRegistry;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Illuminate\Support\Str;
use LogicException;

/** B4.1: scope levels are read from platform. A failed call does not invent a level. */
final class PlatformScopeLevelRegistry implements ScopeLevelRegistry
{
    public function activeLevelsFor(string $resolver): array
    {
        $client = new WireClient(app(ContractCatalog::class), new OwnerEndpoint(
            caller: 'content',
            owner: 'platform',
            baseUrl: (string) config('wire.platform.url', 'http://127.0.0.1'),
            credential: (string) config('wire.platform.secret', 'platform-consumer-secret-32bytes!!'),
            testing: ! app()->environment('production'),
        ));
        $result = $client->call('platform.scope_level_registry.active_levels_for', ['resolver' => $resolver], new CallContext(
            operationId: (string) Str::uuid7(),
            correlationId: (string) Str::uuid7(),
            scope: ['type' => 'platform', 'owner' => 'platform', 'id' => null, 'purpose' => 'scope_level_registry.active_levels_for'],
        ));
        if (! $result->ok() || ! is_array($result->data) || ! is_array($result->data['result'] ?? null)) {
            throw new LogicException('Реестр ступеней недоступен.');
        }
        $levels = [];
        foreach ($result->data['result'] as $row) {
            if (! is_array($row) || ! is_string($row['key'] ?? null) || ! is_int($row['precedence'] ?? null)) {
                throw new LogicException('Реестр ступеней недоступен.');
            }
            $levels[] = new ScopeLevelDescriptor($row['key'], $row['precedence'], $row['carrier_table'] ?? null);
        }

        return $levels;
    }
}
