<?php

declare(strict_types=1);

namespace AiCore\Domain\Lessons;

use AiCore\Domain\Sessions\Guards\SocraticPromptContract;
use InvalidArgumentException;

/** User goal stays data; only Edufy's fixed pedagogy supplies instructions. */
final readonly class LessonIntent
{
    public const int MAX_GOAL_LENGTH = 4000;

    public string $goal;

    public AssistanceMode $mode;

    public function __construct(string $goal, string $mode)
    {
        if (! mb_check_encoding($goal, 'UTF-8')) {
            throw new InvalidArgumentException('Lesson goal must be valid UTF-8.');
        }
        $goal = preg_replace('/\A[\s\p{Z}]+|[\s\p{Z}]+\z/u', '', $goal);

        if ($goal === null || $goal === '' || mb_strlen($goal, 'UTF-8') > self::MAX_GOAL_LENGTH) {
            throw new InvalidArgumentException('Lesson goal must contain 1 to 4000 Unicode code points.');
        }
        $this->goal = $goal;
        $this->mode = AssistanceMode::tryFrom($mode) ?? throw new InvalidArgumentException('Unsupported lesson assistance mode.');
    }

    /** @return list<string> */
    public function instructions(): array
    {
        return [$this->mode->directive(), SocraticPromptContract::DIRECTIVE];
    }
}
