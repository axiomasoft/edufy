<?php

declare(strict_types=1);

namespace Platform\Infrastructure\Lifecycle;

use Illuminate\Database\Eloquent\Model;
use Platform\Contracts\RetentionHoldFacts;
use Edufy\Kernel\Lifecycle\RetentionHoldReader;
use Throwable;

final class CommunicationsRetentionGuard implements RetentionHoldFacts
{
    /** @var list<RetentionHoldReader> */
    private array $readers = [];

    /** @var array<string, int> */
    private const REASON_PRIORITY = [
        'owner_unavailable' => 0,
        'active_complaint' => 1,
        'active_sanction' => 2,
        'legal_hold' => 3,
        'journal_attachment' => 4,
    ];

    public function register(RetentionHoldReader $reader): void
    {
        $this->readers[] = $reader;
    }

    /** @param class-string<Model> $modelClass */
    public function skipReason(string $modelClass, string $rowId): ?string
    {
        $table = (new $modelClass)->getTable();
        $chosen = null;
        $chosenRank = PHP_INT_MAX;

        foreach ($this->readers as $reader) {
            try {
                $reason = $reader->skipReason(table: $table, rowId: $rowId);
            } catch (Throwable) {
                return 'owner_unavailable';
            }

            if ($reason === null) {
                continue;
            }

            $rank = self::REASON_PRIORITY[$reason] ?? 99;
            if ($rank < $chosenRank) {
                $chosen = $reason;
                $chosenRank = $rank;
            }

            if ($reason === 'owner_unavailable') {
                return 'owner_unavailable';
            }
        }

        return $chosen;
    }
}
