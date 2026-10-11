<?php

declare(strict_types=1);

namespace Moderation\Infrastructure\Unavailable;

use Edufy\Kernel\Audit\AuditKey;
use Edufy\Kernel\Audit\AuditRecord;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Illuminate\Support\Str;
use LogicException;
use Moderation\Application\Ports\Platform\AuditReadFeed;

/** B4.1: moderation reads the platform projection. A failed call does not invent a row. */
final class PlatformAuditReadFeed implements AuditReadFeed
{
    public function forAction(string $action): array
    {
        $client = new WireClient(app(ContractCatalog::class), new OwnerEndpoint(
            caller: 'moderation',
            owner: 'platform',
            baseUrl: (string) config('wire.platform.url', 'http://127.0.0.1'),
            credential: (string) config('wire.platform.secret', 'platform-consumer-secret-32bytes!!'),
            testing: ! app()->environment('production'),
        ));
        $result = $client->call('platform.audit_read_feed.for_action', ['action' => $action], new CallContext(
            operationId: (string) Str::uuid7(),
            correlationId: (string) Str::uuid7(),
            scope: ['type' => 'platform', 'owner' => 'platform', 'id' => null, 'purpose' => 'audit_read_feed.for_action'],
        ));
        if (! $result->ok() || ! is_array($result->data) || ! is_array($result->data['result'] ?? null)) {
            throw new LogicException('Лента аудита недоступна.');
        }
        $rows = [];
        foreach ($result->data['result'] as $row) {
            if (! is_array($row)) {
                continue;
            }
            $record = new AuditRecord(action: (string) ($row['action'] ?? $action), accessKind: 'read');
            $rows[] = ['key' => new AuditKey(id: (int) ($row['id'] ?? 0), createdAt: new \DateTimeImmutable), 'record' => $record];
        }

        return $rows;
    }
}
