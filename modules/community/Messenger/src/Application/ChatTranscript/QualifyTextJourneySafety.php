<?php

declare(strict_types=1);

namespace Messenger\Application\ChatTranscript;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use LogicException;
use Messenger\Contracts\MessengerChannelRef;
use Messenger\Contracts\MessengerMessageRef;
use Messenger\Contracts\TextJourneySafetyDecision;
use Messenger\Contracts\TextJourneySafetyMatrixPort;
use Messenger\Domain\Models\ChannelMeta;

/**
 * Evaluates Messenger-side text journey safety, moderation holding, revoke blocking, and restart recovery (I33).
 */
final readonly class QualifyTextJourneySafety
{
    public function __construct(
        private TextJourneySafetyMatrixPort $safety,
        private TenantContext $tenant,
    ) {}

    /**
     * @param  array<string, mixed>  $context
     */
    public function evaluate(
        string $schoolId,
        MessengerChannelRef $channel,
        MessengerMessageRef $message,
        string $learnerId,
        string $scenario,
        array $context = [],
    ): TextJourneySafetyDecision {
        if (! $this->outsideLocalTransaction()) {
            throw new LogicException('MESSENGER_TEXT_SAFETY_REQUIRES_NO_TRANSACTION');
        }
        TenantKey::assertColumn($this->tenant, $schoolId);

        $meta = ChannelMeta::query()->where('chatom_channel_ref', $channel->ref)->first();
        if (! $meta instanceof ChannelMeta || $meta->school_id !== $schoolId || ! is_array($meta->agentools_binding)) {
            throw new AuthorizationException('MESSENGER_TEXT_SAFETY_BINDING_REQUIRED');
        }
        if (($meta->agentools_binding['subject_ref'] ?? null) !== $learnerId) {
            throw new AuthorizationException('MESSENGER_TEXT_SAFETY_SUBJECT_MISMATCH');
        }

        return $this->safety->evaluateTranscriptSafetyScenario(
            schoolId: $schoolId,
            channel: $channel,
            message: $message,
            learnerId: $learnerId,
            scenario: $scenario,
            context: $context,
        );
    }

    private function outsideLocalTransaction(): bool
    {
        $threshold = 0;
        if (app()->bound('edufy.wire.transaction_baseline')) {
            $baseline = app('edufy.wire.transaction_baseline');
            $connection = DB::getDefaultConnection();
            if (is_array($baseline) && is_int($baseline[$connection] ?? null)) {
                $threshold = $baseline[$connection];
            }
        }

        return DB::transactionLevel() === $threshold;
    }
}
