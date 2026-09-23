<?php

declare(strict_types=1);

namespace Clubs\Application\Sessions;

use Clubs\Contracts\ClubLeadership;
use Clubs\Domain\Models\ClubSession;
use Illuminate\Support\Facades\DB;
use LogicException;

final readonly class CancelSession
{
    public function __construct(private ClubLeadership $leadership) {}

    public function cancel(string $sessionId, string $actorId, ?string $notes = null): void
    {
        DB::transaction(function () use ($sessionId, $actorId, $notes): void {
            $session = ClubSession::query()->lockForUpdate()->findOrFail($sessionId);
            if (! $this->leadership->canLead(userId: $actorId, clubId: $session->club_id) || $session->status->value === 'held') {
                throw new LogicException('Только допущенный руководитель может отменить непроведённое занятие.');
            }
            $session->forceFill(['status' => 'cancelled', 'notes' => $notes])->save();
        });
    }
}
