<?php

declare(strict_types=1);

return [
    'real_adapters' => [
        'managed_runtime' => env('AICORE_REAL_MANAGED_RUNTIME', false),
        'text_learning_journey' => env('AICORE_REAL_TEXT_LEARNING_JOURNEY', false),
        'text_journey_recovery' => env('AICORE_REAL_TEXT_JOURNEY_RECOVERY', false),
        'text_pilot_admission' => env('AICORE_REAL_TEXT_PILOT_ADMISSION', false),
        'assistant_transcript_bridge' => env('AICORE_REAL_ASSISTANT_TRANSCRIPT_BRIDGE', false),
        'async_source_custody' => env('AICORE_REAL_ASYNC_SOURCE_CUSTODY', false),
        'observation_decision_authority' => env('AICORE_REAL_OBSERVATION_DECISION_AUTHORITY', false),
        'observation_source_custody' => env('AICORE_REAL_OBSERVATION_SOURCE_CUSTODY', false),
        'human_handoff_receiver' => env('AICORE_REAL_HUMAN_HANDOFF_RECEIVER', false),
        'pedagogical_release_authority' => env('AICORE_REAL_PEDAGOGICAL_RELEASE_AUTHORITY', false),
        'pedagogical_evaluation_gate' => env('AICORE_REAL_PEDAGOGICAL_EVALUATION_GATE', false),
        'pedagogical_runtime_pin' => env('AICORE_REAL_PEDAGOGICAL_RUNTIME_PIN', false),
    ],
    // Trusted deployment configuration only. Session profiles are indexed by school and session.
    'text_sessions' => [],
    'text_grants' => [],
    'text_evaluations' => [],
    'text_package_pins' => [],
    'usage_windows' => env('AI_USAGE_WINDOWS', '{}'),
    'usage_window_key_id' => env('AI_USAGE_WINDOW_KEY_ID'),
    'usage_window_signing_credential' => env('AI_USAGE_WINDOW_SIGNING_CREDENTIAL', '{}'),
    'ministry_grants' => json_decode(env('ADMIN_MINISTRY_GRANTS') ?: '{}', true, flags: JSON_THROW_ON_ERROR),
    'rate_cards' => [
        'issuer' => env('CONTROLLM_ISSUER_ID', 'edufy-ai-core'),
        'key_id' => env('CONTROLLM_ISSUER_KEY_ID', 'rc-ed25519-2026-q4'),
        'secret' => env('CONTROLLM_ED25519_SIGNING_CREDENTIAL'),
    ],
    'controllm' => [
        'schema' => 'ai',
        'receipts_path' => storage_path('app/private/controllm-receipts'),
        'unknown_policy' => 'quarantine',
        'policy_scope' => 'tenant',
        'signature' => ['issuers' => [
            env('CONTROLLM_ISSUER_ID', 'edufy-ai-core') => [
                env('CONTROLLM_ISSUER_KEY_ID', 'rc-ed25519-2026-q4') => env('CONTROLLM_ED25519_PUBLIC_CREDENTIAL', ''),
            ],
        ]],
    ],
    'receipt_signing_secret' => env('CONTROLLM_RECEIPT_SIGNING_CREDENTIAL'),
    'model_bounds' => json_decode((string) env('AICORE_MODEL_BOUNDS', '{}'), true, flags: JSON_THROW_ON_ERROR),
    'providers' => [
        'openai' => ['url' => env('AICORE_OPENAI_URL', 'https://api.openai.com/v1/chat/completions'), 'model' => env('AICORE_OPENAI_MODEL'),
            'credential' => env('AICORE_OPENAI_CREDENTIAL')],
        'anthropic' => ['url' => env('AICORE_ANTHROPIC_URL', 'https://api.anthropic.com/v1/messages'), 'model' => env('AICORE_ANTHROPIC_MODEL'),
            'credential' => env('AICORE_ANTHROPIC_CREDENTIAL')],
        'gemini' => ['url' => env('AICORE_GEMINI_URL'), 'model' => env('AICORE_GEMINI_MODEL'),
            'credential' => env('AICORE_GEMINI_CREDENTIAL')],
        'agenthub' => ['url' => env('AICORE_AGENTHUB_URL'), 'model' => env('AICORE_AGENTHUB_MODEL'),
            'credential' => env('AICORE_AGENTHUB_CREDENTIAL')],
        'loqum' => ['url' => env('AICORE_LOQUM_URL'), 'model' => env('AICORE_LOQUM_MODEL'),
            'credential' => env('AICORE_LOQUM_CREDENTIAL')],
    ],
    'llm' => [
        'driver' => env('AICORE_LLM_DRIVER'),
    ],
    'voice' => [
        'driver' => env('AICORE_VOICE_DRIVER'),
    ],
    // Interactive adapters declare residency explicitly. An unknown name is not foreign-by-default.
    'interactive_adapters' => [],

    // API capability slugs of AI agents (formerly read across services from root config az-guard.api_capabilities).
    // Identity owns the API panel catalog contract; AiCore validates against its own list pending that integration.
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
        'api.vaulter.documents.assist',
        'api.tutor.student_turn',
        'api.tutor.hint',
        'api.tutor.realtime',
        'api.content.script.generate',
        'api.content.video.generate',
        'api.content.tts.generate',
        'api.content.consistency.check',
        'api.content.assembly.run',
    ],
];
