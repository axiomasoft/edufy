<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Unavailable\Domain;

use Edufy\Runtime\CapabilityUnavailable;
use Messenger\Contracts\MessengerChannelRef;
use Messenger\Contracts\MessengerMessageRef;
use Messenger\Contracts\TextJourneySafetyDecision;
use Messenger\Contracts\TextJourneySafetyMatrixPort;

final class UnavailableTextJourneySafetyMatrix implements TextJourneySafetyMatrixPort
{
    public function evaluateTranscriptSafetyScenario(
        string $schoolId,
        MessengerChannelRef $channel,
        MessengerMessageRef $message,
        string $learnerId,
        string $scenario,
        array $context = [],
    ): TextJourneySafetyDecision {
        throw new CapabilityUnavailable('community.messenger.text_journey_safety', 'community', 'qualification_campaign_not_configured');
    }
}
