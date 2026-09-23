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
        private InteractiveRiskClassifier $classifier,
        private CrisisReporter $reporter,
        private BuildTranscriptFragment $fragments,
        private OutputSafetyFilter $output,
    ) {}

    /**
     * @param  list<SessionUtterance>  $turns
     * @param  callable(): string  $generate
     */
    public function release(AiSession $session, array $turns, callable $generate): string
    {
        $trigger = $this->latestChild(turns: $turns);
        if ($trigger !== null && is_string($session->school_id) && $session->school_id !== '') {
            $assessment = $this->classifier->classify(text: $trigger->text);
            if ($assessment->flagged && $assessment->category !== null) {
                $this->reporter->report(data: new CrisisReportData(
                    studentId: $session->student_id,
                    schoolId: $session->school_id,
                    triggerSource: 'ai_session',
                    category: $assessment->category,
                    actionTaken: 'notify_staff',
                    transcriptFragment: $this->fragments->build(turns: $turns, triggerRef: $trigger->ref),
                    confidence: $assessment->confidence,
                    sourceType: CrisisSourceType::AiSession->value,
                    sourceRef: mb_substr($trigger->ref, 0, 40),
                    aiSessionId: $session->id,
                ));
            }
        }

        $answer = $generate();

        return $this->output->screen(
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
