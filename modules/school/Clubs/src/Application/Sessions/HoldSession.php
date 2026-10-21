<?php

declare(strict_types=1);

namespace Clubs\Application\Sessions;

use Clubs\Contracts\ClubLeadership;
use Clubs\Domain\Models\ClubSession;
use Illuminate\Support\Facades\DB;
use LogicException;

final readonly class HoldSession
{
    public function __construct(private ClubLeadership $leadership) {}

    public function hold(string $sessionId, string $actorId, ?string $topic = null, ?string $notes = null): void
    {
        DB::transaction(function () use ($sessionId, $actorId, $topic, $notes): void {
            $session = ClubSession::query()->lockForUpdate()->findOrFail($sessionId);
            if (! $this->leadership->canLead(userId: $actorId, clubId: $session->club_id) || $session->status->value === 'cancelled') {
                throw new LogicException('Только допущенный руководитель может провести неотменённое занятие.');
            }
            $session->forceFill(['status' => 'held', 'conducted_by' => $actorId, 'topic' => $topic, 'notes' => $notes])->save();
        });
    }
}
