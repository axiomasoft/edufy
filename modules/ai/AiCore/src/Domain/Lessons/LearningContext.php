<?php

declare(strict_types=1);

namespace AiCore\Domain\Lessons;

use InvalidArgumentException;

/** Current user-declared learning context, never an observation or proof of mastery. */
final readonly class LearningContext
{
    public ?string $checkpoint;

    public ?string $nextStep;

    public function __construct(public LessonIntent $intent, ?string $checkpoint = null, ?string $nextStep = null)
    {
        $this->checkpoint = self::text($checkpoint);
        $this->nextStep = self::text($nextStep);
    }

    /** @return array{version:int,goal:string,mode:string,checkpoint:?string,next_step:?string} */
    public function toArray(): array
    {
        return ['version' => 1, 'goal' => $this->intent->goal, 'mode' => $this->intent->mode->value,
            'checkpoint' => $this->checkpoint, 'next_step' => $this->nextStep];
    }

    /** @param array<string, mixed> $value */
    public static function fromArray(array $value): self
    {
        $keys = array_keys($value);
        sort($keys);
        if ($keys !== ['checkpoint', 'goal', 'mode', 'next_step', 'version'] || $value['version'] !== 1
            || ! is_string($value['goal']) || ! is_string($value['mode'])
            || ! (is_string($value['checkpoint']) || $value['checkpoint'] === null)
            || ! (is_string($value['next_step']) || $value['next_step'] === null)) {
            throw new InvalidArgumentException('Invalid learning context.');
        }
        $context = new self(new LessonIntent($value['goal'], $value['mode']), $value['checkpoint'], $value['next_step']);
        if ($context->toArray() != $value) {
            throw new InvalidArgumentException('Stored learning context must be canonical.');
        }

        return $context;
    }

    private static function text(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (! mb_check_encoding($value, 'UTF-8')) {
            throw new InvalidArgumentException('Learning context text must be valid UTF-8.');
        }
        $value = preg_replace('/\A[\s\p{Z}]+|[\s\p{Z}]+\z/u', '', $value);
        if ($value === null || mb_strlen($value, 'UTF-8') > LessonIntent::MAX_GOAL_LENGTH) {
            throw new InvalidArgumentException('Learning context text exceeds 4000 Unicode code points.');
        }

        return $value === '' ? null : $value;
    }
}
