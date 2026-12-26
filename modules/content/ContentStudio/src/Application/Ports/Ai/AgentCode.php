<?php

declare(strict_types=1);

namespace ContentStudio\Application\Ports\Ai;

/** Local consumer copy of AiCore/Domain/Enums/AgentCode (owner: ai); requires the owning protocol configuration. */
enum AgentCode: string
{
    case HomeworkCheck = 'homework_check';
    case LessonSummary = 'lesson_summary';
    case ReportDictation = 'report_dictation';
    case Recommendations = 'recommendations';
    case Moderation = 'moderation';
    case Crisis = 'crisis';
    case VaulterDocumentAssistant = 'vaulter_document_assistant';
    case StudentTutorTurn = 'student_tutor_turn';
    case Tutor = 'tutor';
    case TutorRealtimeMedia = 'tutor_realtime_media';
    case SchoolCopilot = 'school_copilot';
    case ContentScriptWriter = 'content_script_writer';
    case ContentVideoGen = 'content_video_gen';
    case ContentTtsGen = 'content_tts_gen';
    case ContentConsistencyCheck = 'content_consistency_check';
    case ContentAssembly = 'content_assembly';
}
