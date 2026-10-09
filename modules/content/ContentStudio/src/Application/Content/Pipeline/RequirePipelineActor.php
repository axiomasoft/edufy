<?php

declare(strict_types=1);

namespace ContentStudio\Application\Content\Pipeline;

use LogicException;

final readonly class RequirePipelineActor
{
    public function resolve(?string $actorId): string
    {
        if ($actorId === null || $actorId === '') {
            throw new LogicException('Для операции конвейера контента требуется явный actorId.');
        }

        return $actorId;
    }
}
