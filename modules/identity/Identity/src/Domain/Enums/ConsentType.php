<?php

declare(strict_types=1);

namespace Identity\Domain\Enums;

enum ConsentType: string
{
    case PersonalData = 'personal_data';
    case MarketplaceLiveParticipation = 'marketplace_live_participation';
    case MarketplaceLiveRecordingDistribution = 'marketplace_live_recording_distribution';
    case AiVideoBiometric = 'ai_video_biometric';
    case VoiceProcessing = 'voice_processing';
    case CrossBorderTransfer = 'cross_border_transfer';
}
