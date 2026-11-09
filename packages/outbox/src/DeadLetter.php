<?php

declare(strict_types=1);

namespace Edufy\Outbox;

use Edufy\Kernel\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use LogicException;

final readonly class DeadLetter
{
    public function __construct(private TenantContext $tenant, private string $table = 'carrier_outbox') {}

    public function replay(string $eventId): bool
    {
        $this->assertPlatform();

        return DB::table($this->table)->where('id', $eventId)->where('status', 'dead')->update([
            'status' => 'pending', 'attempts' => 0, 'next_attempt_at' => now(), 'acknowledged_at' => null,
            'last_error' => null, 'claimed_at' => null, 'claimed_by' => null, 'updated_at' => now(),
        ]) === 1;
    }

    public function acknowledge(string $eventId): bool
    {
        $this->assertPlatform();

        return DB::table($this->table)->where('id', $eventId)->where('status', 'dead')->whereNull('acknowledged_at')
            ->update(['acknowledged_at' => now(), 'updated_at' => now()]) === 1;
    }

    public function alertOverdue(int $minutes): int
    {
        $this->assertPlatform();
        $count = DB::table($this->table)->where('status', 'dead')->whereNull('acknowledged_at')
            ->where('created_at', '<=', now()->subMinutes($minutes))->count();
        if ($count > 0) {
            Log::alert('domain-event.dead-letter-overdue', ['count' => $count]);
        }

        return $count;
    }

    private function assertPlatform(): void
    {
        if (! $this->tenant->isPlatform()) {
            throw new LogicException('Разбор DLQ требует явного платформенного контекста.');
        }
    }
}
