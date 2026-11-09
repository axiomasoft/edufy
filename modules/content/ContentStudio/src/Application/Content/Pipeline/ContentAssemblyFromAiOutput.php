<?php

declare(strict_types=1);

namespace ContentStudio\Application\Content\Pipeline;

use LogicException;

final readonly class ContentAssemblyFromAiOutput
{
    /** @param array<string, mixed> $output */
    public function storageRef(array $output): string
    {
        $ref = $output['storage_ref'] ?? null;
        if (! is_string($ref) || $ref === '') {
            throw new LogicException('Выход сборки должен содержать storage_ref.');
        }

        return $ref;
    }
}
