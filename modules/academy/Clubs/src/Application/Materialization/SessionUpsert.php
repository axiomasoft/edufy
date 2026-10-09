<?php

declare(strict_types=1);

namespace Clubs\Application\Materialization;

use Clubs\Domain\Models\ClubSession;

final class SessionUpsert
{
    /** @param array<string, mixed> $attributes @return 'created'|'updated'|'unchanged'|'protected' */
    public function write(array $attributes): string
    {
        $session = ClubSession::query()->where('club_id', $attributes['club_id'])->where('date', $attributes['date'])
            ->where('starts_at', $attributes['starts_at'])->lockForUpdate()->first();
        if ($session === null) {
            ClubSession::query()->create($attributes);

            return 'created';
        }
        if ($session->status->value !== 'planned') {
            return 'protected';
        }
        $session->fill($attributes);
        if (! $session->isDirty()) {
            return 'unchanged';
        }
        $session->save();

        return 'updated';
    }
}
