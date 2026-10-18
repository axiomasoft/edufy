<?php

declare(strict_types=1);

namespace ContentStudio\Infrastructure\Outbox;

use ContentStudio\Application\Ports\Platform\EventOutboxReader;
use Illuminate\Support\Facades\DB;

/**
 * P12 (owner decision 2026-10-11, as on mirror main 9dc18af4): ModuleStatusChanged is ContentStudio's own event, so the
 * invariant-66 detector reads the content service's own owner-local outbox carrier (edufy/outbox). No Platform
 * capability is involved; the detector uses its local outbox instead of an unavailable foreign adapter.
 */
final readonly class OwnEventOutboxReader implements EventOutboxReader
{
    public function __construct(private string $table = 'carrier_outbox') {}

    /** @return list<array<string, mixed>> */
    public function payloadsByName(string $eventName): array
    {
        $payloads = [];
        foreach (DB::table($this->table)->where('name', $eventName)->orderBy('occurred_at')->orderBy('id')->pluck('payload') as $raw) {
            $decoded = is_string($raw) ? json_decode($raw, true, 512, JSON_THROW_ON_ERROR) : $raw;
            if (is_array($decoded)) {
                $payloads[] = $decoded;
            }
        }

        return $payloads;
    }
}
