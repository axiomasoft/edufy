<?php

declare(strict_types=1);

namespace AiCore\Application\Crisis;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Throwable;

/** One dedicated sweep. Failed sends remain eligible, including private and guardianless learners. */
final class EscalateBreachedCrisisWatchdog implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $uniqueFor = 300;

    public function __construct()
    {
        $this->onConnection('crisis')->onQueue('crisis');
    }

    public function handle(Connection $db): void
    {
        $this->escalate($db, config('ai.crisis.safeguarding_leads', []), config('ai.crisis.on_call'),
            static function (string $recipient, string $signalId): void {
                $sent = Mail::mailer('crisis')->raw(
                    "Urgent safeguarding review required for signal {$signalId}.",
                    static fn (Message $message) => $message->to($recipient)->subject('Urgent safeguarding review'),
                );
                if ($sent === null) {
                    throw new RuntimeException('Crisis fallback was not sent.');
                }
            });
    }

    /**
     * @param  array<string, string>  $schoolLeads
     * @param  callable(string, string): void  $send
     */
    public function escalate(Connection $db, array $schoolLeads, ?string $onCall, callable $send): void
    {
        $rows = $this->pending($db)->orderBy('escalation_deadline_at')->orderBy('id')
            ->get(['id', 'notification_school_id']);
        $failure = null;
        foreach ($rows as $row) {
            try {
                $school = $row->notification_school_id;
                $recipient = $school === null ? $onCall : ($schoolLeads[$school] ?? $onCall);
                if (! filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
                    throw new RuntimeException('Missing crisis fallback recipient.');
                }
                $pending = $this->pending($db)->where('id', $row->id);
                if ($pending->exists()) {
                    $send($recipient, $row->id);
                    $pending->update(['fallback_escalated_at' => $db->raw('now()')]);
                }
            } catch (Throwable $error) {
                $failure ??= $error;
            }
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    private function pending(Connection $db): Builder
    {
        return $db->table('ai_crisis_events')->whereNull('receipt_received_at')
            ->whereNull('notification_receipt_event_id')->whereNull('fallback_escalated_at')
            ->where('escalation_deadline_at', '<', $db->raw('now()'));
    }
}
