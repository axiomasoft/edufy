<?php

declare(strict_types=1);

namespace AiCore\Domain\Agents\Definitions;

use AiCore\Contracts\AgentDefinition;
use AiCore\Contracts\Enums\AgentAutonomy;
use AiCore\Contracts\Enums\AgentContour;
use AiCore\Contracts\Enums\AgentSideEffect;
use AiCore\Domain\Enums\AgentCode;

final class TutorRealtimeMediaAgent
{
    public static function definition(): AgentDefinition
    {
        return new AgentDefinition(
            code: AgentCode::TutorRealtimeMedia->value,
            autonomyFloor: AgentAutonomy::Auto,
            confirmRequired: false,
            sideEffect: AgentSideEffect::Read,
            capabilitySlug: 'api.tutor.realtime',
            entitlementSlug: AgentCode::Tutor->value,
            contour: AgentContour::Confirmable,
            subjectTypes: ['ai_session'],
            hardFloor: true,
            name: 'Репетитор (real-time медиа)',
            description: 'Интерактивная сессия с голосом и видео-слоем.',
            defaultEnabled: true,
        );
    }
}
