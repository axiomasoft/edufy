<?php

declare(strict_types=1);

namespace ContentStudio\Contracts\KnowKit;

final readonly class KnowKitExtractionFragment
{
    public function __construct(
        public string $fragmentId,
        public string $sourceId,
        public int $sourceRevision,
        public int $rightsRevision,
        public string $fileVersionId,
        public string $originalSha256,
        public int $sectionIndex,
        public string $chapterTitle,
        public string $pageSpan,
        public string $text,
        public string $textSha256,
        public string $parserVersion,
        public string $ocrVersion,
        public string $schemaVersion,
        public bool $hasAnswerKeyContamination,
        public bool $hasFormulaOrTableLoss,
        public bool $hasPromptInjection,
        public string $reviewStatus,
        public ?string $reviewedBy = null,
    ) {}

    public function isEligibleForStudentRelease(): bool
    {
        return $this->reviewStatus === 'approved'
            && ! $this->hasAnswerKeyContamination
            && ! $this->hasFormulaOrTableLoss
            && ! $this->hasPromptInjection
            && strlen($this->text) <= 4096;
    }
}
