<?php

declare(strict_types=1);

namespace AiCore\Domain\Sessions\Services;

use AiCore\Domain\Sessions\Models\AiSession;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Платформенный hard-floor показа «это ИИ».
 *
 * Внутренняя мера продукта: действующая норма РФ не вводит общей обязанности
 * маркировки и раскрытия. Каденс 15 минут не является set_-настройкой.
 */
final class AiDisclosureService
{
    public const CADENCE_MINUTES = 15;

    public function recordInitial(AiSession $session): void
    {
        if ($this->marks($session) !== []) {
            return;
        }

        $this->appendMark($session);
    }

    public function releaseReply(AiSession $session, string $reply): string
    {
        $session->refresh();
        $marks = $this->marks($session);
        if ($marks === [] || $this->due(marks: $marks, now: now())) {
            $this->appendMark($session);
        }

        return $reply;
    }

    private function appendMark(AiSession $session): void
    {
        $marks = $this->marks($session);
        $marks[] = now()->toIso8601String();
        $session->disclosure_shown_at = $marks;
        $session->save();
    }

    /**
     * @param  list<string>  $marks
     */
    private function due(array $marks, CarbonInterface $now): bool
    {
        $last = $marks[count($marks) - 1];
        $shownAt = CarbonImmutable::parse($last);

        return $now->greaterThanOrEqualTo($shownAt->addMinutes(self::CADENCE_MINUTES));
    }

    /**
     * @return list<string>
     */
    private function marks(AiSession $session): array
    {
        return $session->disclosure_shown_at;
    }
}
