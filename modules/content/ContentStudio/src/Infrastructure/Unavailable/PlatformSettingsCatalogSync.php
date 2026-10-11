<?php

declare(strict_types=1);

namespace ContentStudio\Infrastructure\Unavailable;

use ContentStudio\Application\Ports\Platform\SettingsCatalogSync;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Illuminate\Support\Str;
use LogicException;

/** B4.1: catalog sync is an owner command. A failed call does not invent definitions. */
final class PlatformSettingsCatalogSync implements SettingsCatalogSync
{
    public function synchronize(): void
    {
        $catalog = app(ContractCatalog::class);
        $client = new WireClient($catalog, new OwnerEndpoint(
            caller: (string) config('wire.platform.caller', 'ai'),
            owner: 'platform',
            baseUrl: (string) config('wire.platform.url', 'http://127.0.0.1'),
            credential: (string) config('wire.platform.secret', 'platform-consumer-secret-32bytes!!'),
            testing: ! app()->environment('production'),
        ));
        $result = $client->call('platform.settings_catalog_sync.synchronize', [], new CallContext(
            operationId: (string) Str::uuid7(),
            correlationId: (string) Str::uuid7(),
            scope: ['type' => 'platform', 'owner' => 'platform', 'id' => null, 'purpose' => 'settings_catalog_sync.synchronize'],
        ));
        if (! $result->ok()) {
            throw new LogicException('Синхронизация каталога настроек недоступна.');
        }
    }
}
