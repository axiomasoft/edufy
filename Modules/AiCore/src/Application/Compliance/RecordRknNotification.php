<?php

declare(strict_types=1);

namespace AiCore\Application\Compliance;

use AiCore\Domain\Compliance\Enums\RknVerdict;
use AiCore\Domain\Compliance\Models\AiCrossBorderNotification;
use AiCore\Domain\Compliance\Models\AiCrossBorderRecipient;
use AiCore\Domain\Compliance\RussianProductionCalendar;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

final readonly class RecordRknNotification
{
    public function __construct(private RussianProductionCalendar|false|null $calendar = null) {}

    /**
     * @param  list<string>  $subjectCategories
     * @param  list<string>  $dataCategories
     */
    public function execute(
        string $authorId,
        string $recipientId,
        string $purpose,
        string $legalBasis,
        array $subjectCategories,
        array $dataCategories,
        DateTimeImmutable $submittedAt,
        RknVerdict $verdict,
        ?DateTimeImmutable $verdictAt,
        ?string $notes,
    ): AiCrossBorderNotification {
        if (trim($authorId) === '' || trim($purpose) === '' || trim($legalBasis) === '') {
            throw new InvalidArgumentException('Уведомление РКН требует автора, цель и основание.');
        }

        if ($subjectCategories === [] || $dataCategories === []) {
            throw new InvalidArgumentException('Уведомление РКН требует категории субъектов и данных.');
        }

        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.application.compliance.recordrknnotification.execute');
        if (! AiCrossBorderRecipient::query()->whereKey($recipientId)->exists()) {
            throw new InvalidArgumentException('Уведомление ссылается на отсутствующую оценку получателя.');
        }

        try {
            $deadline = \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->calendar, \AiCore\Domain\Compliance\RussianProductionCalendar::class)->addWorkingDays(submittedAt: $submittedAt, workingDays: 10);
        } catch (LogicException $exception) {
            throw new LogicException('Срок рассмотрения РКН не вычислен: '.$exception->getMessage(), previous: $exception);
        }

        return DB::transaction(function () use (
            $authorId,
            $recipientId,
            $purpose,
            $legalBasis,
            $subjectCategories,
            $dataCategories,
            $submittedAt,
            $deadline,
            $verdict,
            $verdictAt,
            $notes,
        ): AiCrossBorderNotification {
            return AiCrossBorderNotification::query()->create([
                'recipient_id' => $recipientId,
                'purpose' => $purpose,
                'legal_basis' => $legalBasis,
                'subject_categories' => $subjectCategories,
                'data_categories' => $dataCategories,
                'submitted_at' => $submittedAt->format('Y-m-d'),
                'review_deadline' => $deadline->format('Y-m-d'),
                'verdict' => $verdict,
                'verdict_at' => $verdictAt?->format('Y-m-d'),
                'notes' => $notes,
                'recorded_by' => $authorId,
            ]);
        });
    }
}
