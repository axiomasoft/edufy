<?php

declare(strict_types=1);

namespace Journal\Contracts;

use DateTimeImmutable;

interface ParentVisibility
{
    /**
     * @param  list<string>  $markIds
     * @return array<string, bool>
     */
    public function marks(array $markIds, string $parentId, DateTimeImmutable $at): array;

    /**
     * @param  list<string>  $noteIds
     * @return array<string, bool>
     */
    public function behavior(array $noteIds, string $parentId, DateTimeImmutable $at): array;
}
