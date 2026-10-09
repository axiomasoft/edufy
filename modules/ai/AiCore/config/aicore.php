<?php

declare(strict_types=1);

return [
    'llm' => [
        'driver' => env('AICORE_LLM_DRIVER'),
    ],
    'voice' => [
        'driver' => env('AICORE_VOICE_DRIVER'),
    ],
    // Interactive adapters declare residency explicitly. An unknown name is not foreign-by-default.
    'interactive_adapters' => [],

    // A2.4: API capability slugs of AI agents (was root config az-guard.api_capabilities, read across services).
    // Identity publishes the api panel catalog via contract in B2.1; until then AiCore validates against its own list.
    'api_capabilities' => [
        'api.journal.submissions.ai_review',
        'api.lessons.summaries.ai_generate',
        'api.reports.dictate',
        'api.recommendations.ai_generate',
        'api.moderation.prescreen',
        'api.moderation.sanction',
        'api.crisis.alert',
        'api.social.posts.ai_draft',
        'api.copilot.query',
        'api.tutor.hint',
        'api.tutor.realtime',
        'api.content.script.generate',
        'api.content.video.generate',
        'api.content.tts.generate',
        'api.content.consistency.check',
        'api.content.assembly.run',
    ],
];
