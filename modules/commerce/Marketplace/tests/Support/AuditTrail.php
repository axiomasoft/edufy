<?php

declare(strict_types=1);

namespace Marketplace\Tests\Support;

use DateTimeImmutable;
use Edufy\Kernel\Audit\AuditKey;
use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;
use Edufy\Testing\TestResourceGuard;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * C4.1: the audit log is platform-owned (AuditPort is unavailable in apps/commerce). Owner double that keeps the
 * transactional promise of the real port: a record becomes visible only when the caller's transaction commits
 * (DB::afterCommit), so a rolled-back payout leaves no audit. Records go to a run-storage file, so worker processes
 * (concurrency fixtures) and the test read one trail.
 */
final class AuditTrail implements AuditPort
{
    public static function bind(bool $fresh = true): self
    {
        $trail = new self;
        if ($fresh) {
            @unlink(self::file());
        }
        app()->instance(AuditPort::class, $trail);

        return $trail;
    }

    public static function count(string $action): int
    {
        return count(array_filter(self::records(), fn (array $r): bool => $r['action'] === $action));
    }

    /** @return list<array{action: string, actor_id: ?string, object_id: ?string, payload: array<string, mixed>}> */
    public static function records(): array
    {
        $lines = is_file(self::file()) ? file(self::file(), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [];

        return array_map(fn (string $l): array => json_decode($l, true, flags: JSON_THROW_ON_ERROR), $lines ?: []);
    }

    public function write(AuditRecord $record): AuditKey
    {
        $line = json_encode(['action' => $record->action, 'actor_id' => $record->actorId, 'object_id' => $record->objectId,
            'payload' => $record->payload], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n";
        DB::afterCommit(fn () => file_put_contents(self::file(), $line, FILE_APPEND | LOCK_EX));

        return new AuditKey((int) hrtime(true), new DateTimeImmutable);
    }

    public function sensitiveRead(AuditRecord $record, callable $read): mixed
    {
        $this->write($record);

        return $read();
    }

    public function find(AuditKey $key): ?AuditRecord
    {
        throw new LogicException('AuditTrail double: find() is not used by commerce.');
    }

    private static function file(): string
    {
        return TestResourceGuard::storageRoot().'/marketplace-audit-trail.jsonl';
    }
}
