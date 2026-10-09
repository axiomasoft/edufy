<?php

declare(strict_types=1);

namespace AiCore\Application\Interactive\Safety;

use AiCore\Contracts\CrisisReportData;
use AiCore\Contracts\CrisisReporter;
use AiCore\Domain\Enums\CrisisSourceType;
use AiCore\Domain\Sessions\Models\AiSession;

final readonly class OutputSafetyFilter
{
    public const string REFUSAL = 'Я не могу с этим помочь. Если тебе тяжело или небезопасно, поговори со взрослым рядом или с классным руководителем.';

    public function __construct(
        private InteractiveRiskClassifier|false|null $classifier = null,
        private CrisisReporter|false|null $reporter = null,
        private BuildTranscriptFragment|false|null $fragments = null,
    ) {}

    public function screen(string $text, AiSession $session, string $sourceRef, bool $report = true): string
    {
        $assessment = \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->classifier, \AiCore\Application\Interactive\Safety\InteractiveRiskClassifier::class)->classify(text: $text);
        if (! $assessment->flagged || $assessment->category === null) {
            return $text;
        }

        if ($report && is_string($session->school_id) && $session->school_id !== '') {
            \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->reporter, \AiCore\Contracts\CrisisReporter::class)->report(data: new CrisisReportData(
                studentId: $session->student_id,
                schoolId: $session->school_id,
                triggerSource: 'output_filter',
                category: $assessment->category,
                actionTaken: 'notify_staff',
                transcriptFragment: \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->fragments, \AiCore\Application\Interactive\Safety\BuildTranscriptFragment::class)->build(
                    turns: [new SessionUtterance(ref: $sourceRef, role: 'tutor', text: $text)],
                    triggerRef: $sourceRef,
                ),
                confidence: $assessment->confidence,
                sourceType: CrisisSourceType::AiSession->value,
                sourceRef: mb_substr($sourceRef, 0, 40),
                aiSessionId: $session->id,
            ));
        }

        return self::REFUSAL;
    }
}
