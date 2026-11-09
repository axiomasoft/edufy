<?php

declare(strict_types=1);

namespace Messenger\Contracts;

interface TextJourneySafetyMatrixPort
{
    /**
     * @param  array<string, mixed>  $context
     */
    public function evaluateTranscriptSafetyScenario(
        string $schoolId,
        MessengerChannelRef $channel,
        MessengerMessageRef $message,
        string $learnerId,
        string $scenario,
        array $context = [],
    ): TextJourneySafetyDecision;
}
