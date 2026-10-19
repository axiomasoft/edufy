<?php

declare(strict_types=1);

namespace AiCore\Application\Interactive\Safety;

final readonly class BuildTranscriptFragment
{
    public const int MAX_CHARS = 240;

    /**
     * Реплика-триггер и одна предыдущая реплика. Остальная стенограмма в фрагмент не входит.
     *
     * @param  list<SessionUtterance>  $turns
     */
    public function build(array $turns, string $triggerRef): string
    {
        $index = null;
        foreach ($turns as $position => $turn) {
            if ($turn->ref === $triggerRef) {
                $index = $position;
            }
        }

        if ($index === null) {
            return '';
        }

        $window = $index > 0 ? [$turns[$index - 1], $turns[$index]] : [$turns[$index]];
        $text = implode("\n", array_map(
            static fn (SessionUtterance $turn): string => $turn->text,
            $window,
        ));

        if (mb_strlen($text) <= self::MAX_CHARS) {
            return $text;
        }

        return mb_substr($text, 0, self::MAX_CHARS);
    }
}
