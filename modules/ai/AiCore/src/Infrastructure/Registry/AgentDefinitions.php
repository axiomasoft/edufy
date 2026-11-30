<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Registry;

use AiCore\Contracts\AgentDefinition;
use AiCore\Contracts\AgentRegistry;
use AiCore\Contracts\Enums\AgentAutonomy;
use AiCore\Contracts\Enums\AgentContour;
use AiCore\Contracts\Enums\AgentSideEffect;
use AiCore\Domain\Agents\Definitions\TutorRealtimeMediaAgent;
use AiCore\Domain\Enums\AgentCode;
use AiCore\Infrastructure\Composition\OwnerAdmission;

final readonly class AgentDefinitions
{
    public function __construct(private AgentRegistry|false|null $registry = null) {}

    public function registerAll(): void
    {
        foreach (self::definitions() as $definition) {
            OwnerAdmission::resolve($this->registry, AgentRegistry::class)->register(definition: $definition);
        }
    }

    /**
     * @return list<AgentDefinition>
     */
    public static function definitions(): array
    {
        return [
            new AgentDefinition(
                code: AgentCode::HomeworkCheck->value,
                autonomyFloor: AgentAutonomy::Confirm,
                confirmRequired: true,
                sideEffect: AgentSideEffect::Write,
                capabilitySlug: 'api.journal.submissions.ai_review',
                entitlementSlug: AgentCode::HomeworkCheck->value,
                contour: AgentContour::Confirmable,
                subjectTypes: ['jrn_submissions'],
                hardFloor: true,
                name: 'Проверка ДЗ',
                description: 'Разбор сдачи и черновик оценки с подтверждением учителя.',
                defaultEnabled: true,
            ),
            new AgentDefinition(
                code: AgentCode::LessonSummary->value,
                autonomyFloor: AgentAutonomy::Auto,
                confirmRequired: false,
                sideEffect: AgentSideEffect::Draft,
                capabilitySlug: 'api.lessons.summaries.ai_generate',
                entitlementSlug: AgentCode::LessonSummary->value,
                contour: AgentContour::Confirmable,
                subjectTypes: ['lsn_lessons'],
                hardFloor: false,
                name: 'Выжимка занятия',
                description: 'Генерация резюме занятия с мягким окном публикации.',
                defaultEnabled: true,
            ),
            new AgentDefinition(
                code: AgentCode::ReportDictation->value,
                autonomyFloor: AgentAutonomy::Confirm,
                confirmRequired: true,
                sideEffect: AgentSideEffect::Write,
                capabilitySlug: 'api.reports.dictate',
                entitlementSlug: AgentCode::ReportDictation->value,
                contour: AgentContour::Confirmable,
                subjectTypes: [],
                hardFloor: true,
                name: 'Диктовка отчёта',
                description: 'Голосовая диктовка отчёта с двухфазным подтверждением.',
                defaultEnabled: true,
            ),
            new AgentDefinition(
                code: AgentCode::Recommendations->value,
                autonomyFloor: AgentAutonomy::Auto,
                confirmRequired: false,
                sideEffect: AgentSideEffect::Draft,
                capabilitySlug: 'api.recommendations.ai_generate',
                entitlementSlug: AgentCode::Recommendations->value,
                contour: AgentContour::Confirmable,
                subjectTypes: ['ai_recommendations'],
                hardFloor: false,
                name: 'Рекомендации обучения',
                description: 'Персональные рекомендации для родителя с premium-гейтом публикации.',
                defaultEnabled: false,
            ),
            new AgentDefinition(
                code: AgentCode::Moderation->value,
                autonomyFloor: AgentAutonomy::Auto,
                confirmRequired: false,
                sideEffect: AgentSideEffect::Draft,
                capabilitySlug: 'api.moderation.prescreen',
                entitlementSlug: AgentCode::Moderation->value,
                contour: AgentContour::Prescreen,
                subjectTypes: ['msg_messages', 'soc_posts', 'mod_reports', 'mkt_submissions'],
                hardFloor: true,
                name: 'Модерация контента',
                description: 'Прескрин публикаций и эскалация санкций модератору.',
                defaultEnabled: true,
            ),
            new AgentDefinition(
                code: AgentCode::Crisis->value,
                autonomyFloor: AgentAutonomy::Auto,
                confirmRequired: false,
                sideEffect: AgentSideEffect::Write,
                capabilitySlug: 'api.crisis.alert',
                entitlementSlug: AgentCode::Crisis->value,
                contour: AgentContour::Prescreen,
                subjectTypes: [],
                hardFloor: true,
                name: 'Кризис-детекция',
                description: 'Синхронная детекция риска и алерт ответственным лицам.',
                defaultEnabled: true,
            ),
            new AgentDefinition(
                code: AgentCode::Tutor->value,
                autonomyFloor: AgentAutonomy::Auto,
                confirmRequired: false,
                sideEffect: AgentSideEffect::Read,
                capabilitySlug: 'api.tutor.hint',
                entitlementSlug: AgentCode::Tutor->value,
                contour: AgentContour::Confirmable,
                subjectTypes: ['ai_session'],
                hardFloor: true,
                name: 'Репетитор',
                description: 'Подсказки в сессии репетиторства с consent-gate.',
                defaultEnabled: true,
            ),
            new AgentDefinition(
                code: AgentCode::VaulterDocumentAssistant->value,
                autonomyFloor: AgentAutonomy::Assist,
                confirmRequired: false,
                sideEffect: AgentSideEffect::Read,
                capabilitySlug: 'api.vaulter.documents.assist',
                entitlementSlug: AgentCode::VaulterDocumentAssistant->value,
                contour: AgentContour::Confirmable,
                subjectTypes: [],
                hardFloor: true,
                name: 'Помощник по документам',
                description: 'Подготовка ответа по документам Vaulter.',
                defaultEnabled: true,
            ),
            new AgentDefinition(
                code: AgentCode::StudentTutorTurn->value,
                autonomyFloor: AgentAutonomy::Assist,
                confirmRequired: false,
                sideEffect: AgentSideEffect::Read,
                capabilitySlug: 'api.tutor.student_turn',
                entitlementSlug: AgentCode::StudentTutorTurn->value,
                contour: AgentContour::Confirmable,
                subjectTypes: [],
                hardFloor: true,
                name: 'Репетитор ученика',
                description: 'Ответ репетитора в учебной сессии.',
                defaultEnabled: true,
            ),
            TutorRealtimeMediaAgent::definition(),
            new AgentDefinition(
                code: AgentCode::SchoolCopilot->value,
                autonomyFloor: AgentAutonomy::Assist,
                confirmRequired: false,
                sideEffect: AgentSideEffect::Read,
                capabilitySlug: 'api.copilot.query',
                entitlementSlug: AgentCode::SchoolCopilot->value,
                contour: AgentContour::Confirmable,
                subjectTypes: ['soc_posts'],
                hardFloor: false,
                name: 'Школьный копилот',
                description: 'Q&A для администрации и черновики публикаций после подтверждения.',
                defaultEnabled: true,
            ),
            new AgentDefinition(
                code: AgentCode::ContentScriptWriter->value,
                autonomyFloor: AgentAutonomy::Confirm,
                confirmRequired: false,
                sideEffect: AgentSideEffect::Draft,
                capabilitySlug: 'api.content.script.generate',
                entitlementSlug: AgentCode::ContentScriptWriter->value,
                contour: AgentContour::Confirmable,
                subjectTypes: ['cnt_modules'],
                hardFloor: false,
                name: 'Сценарист контента',
                description: 'Генерация сценария учебного модуля.',
                defaultEnabled: true,
            ),
            new AgentDefinition(
                code: AgentCode::ContentVideoGen->value,
                autonomyFloor: AgentAutonomy::Confirm,
                confirmRequired: false,
                sideEffect: AgentSideEffect::Write,
                capabilitySlug: 'api.content.video.generate',
                entitlementSlug: AgentCode::ContentVideoGen->value,
                contour: AgentContour::Confirmable,
                subjectTypes: ['vid_scenes', 'cnt_modules'],
                hardFloor: false,
                name: 'Генерация видео',
                description: 'Генерация видеоклипа по сцене.',
                defaultEnabled: true,
            ),
            new AgentDefinition(
                code: AgentCode::ContentTtsGen->value,
                autonomyFloor: AgentAutonomy::Confirm,
                confirmRequired: false,
                sideEffect: AgentSideEffect::Write,
                capabilitySlug: 'api.content.tts.generate',
                entitlementSlug: AgentCode::ContentTtsGen->value,
                contour: AgentContour::Confirmable,
                subjectTypes: ['vid_scenes', 'cnt_modules'],
                hardFloor: false,
                name: 'Генерация озвучки',
                description: 'Синтез речи для сцены.',
                defaultEnabled: true,
            ),
            new AgentDefinition(
                code: AgentCode::ContentConsistencyCheck->value,
                autonomyFloor: AgentAutonomy::Confirm,
                confirmRequired: false,
                sideEffect: AgentSideEffect::Read,
                capabilitySlug: 'api.content.consistency.check',
                entitlementSlug: AgentCode::ContentConsistencyCheck->value,
                contour: AgentContour::Confirmable,
                subjectTypes: ['cnt_modules'],
                hardFloor: false,
                name: 'Проверка консистентности',
                description: 'Сверка стиля и персонажей по модулю.',
                defaultEnabled: true,
            ),
            new AgentDefinition(
                code: AgentCode::ContentAssembly->value,
                autonomyFloor: AgentAutonomy::Confirm,
                confirmRequired: false,
                sideEffect: AgentSideEffect::Write,
                capabilitySlug: 'api.content.assembly.run',
                entitlementSlug: AgentCode::ContentAssembly->value,
                contour: AgentContour::Confirmable,
                subjectTypes: ['cnt_modules'],
                hardFloor: false,
                name: 'Сборка модуля',
                description: 'Сведение аудио и видео в финальный ролик.',
                defaultEnabled: true,
            ),
        ];
    }
}
