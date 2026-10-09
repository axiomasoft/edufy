<?php

declare(strict_types=1);

namespace AiCore\Application\Interactive\Safety;

use AiCore\Contracts\CrisisReportData;
use AiCore\Contracts\CrisisReporter;
use AiCore\Domain\Enums\CrisisSourceType;
use AiCore\Domain\Sessions\Models\AiSession;

/**
 * Кризис-ветка интерактивной сессии. Согласия не читает: отзыв или отсутствие
 * согласия не подавляет запись. Событие фиксируется до выдачи ответа ребёнку.
 */
final readonly class CrisisFork
{
    public function __construct(
        private InteractiveRiskClassifier|false|null $classifier = null,
        private CrisisReporter|false|null $reporter = null,
        private BuildTranscriptFragment|false|null $fragments = null,
        private OutputSafetyFilter|false|null $output = null,
    ) {}

    /**
     * @param  list<SessionUtterance>  $turns
     * @param  callable(): string  $generate
     */
    public function release(AiSession $session, array $turns, callable $generate): string
    {
        $trigger = $this->latestChild(turns: $turns);
        if ($trigger !== null && is_string($session->school_id) && $session->school_id !== '') {
            $assessment = \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->classifier, \AiCore\Application\Interactive\Safety\InteractiveRiskClassifier::class)->classify(text: $trigger->text);
            if ($assessment->flagged && $assessment->category !== null) {
                \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->reporter, \AiCore\Contracts\CrisisReporter::class)->report(data: new CrisisReportData(
                    studentId: $session->student_id,
                    schoolId: $session->school_id,
                    triggerSource: 'ai_session',
                    category: $assessment->category,
                    actionTaken: 'notify_staff',
                    transcriptFragment: \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->fragments, \AiCore\Application\Interactive\Safety\BuildTranscriptFragment::class)->build(turns: $turns, triggerRef: $trigger->ref),
                    confidence: $assessment->confidence,
                    sourceType: CrisisSourceType::AiSession->value,
                    sourceRef: mb_substr($trigger->ref, 0, 40),
                    aiSessionId: $session->id,
                ));
            }
        }

        $answer = $generate();

        return \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->output, \AiCore\Application\Interactive\Safety\OutputSafetyFilter::class)->screen(
            text: $answer,
            session: $session,
            sourceRef: 'answer',
            report: true,
        );
    }

    /**
     * @param  list<SessionUtterance>  $turns
     */
    private function latestChild(array $turns): ?SessionUtterance
    {
        for ($index = count($turns) - 1; $index >= 0; $index--) {
            if ($turns[$index]->role === 'child') {
                return $turns[$index];
            }
        }

        return null;
    }
}
