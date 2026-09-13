<?php

declare(strict_types=1);

namespace Identity\Contracts;

interface ParentRelationshipReader
{
    /**
     * @param  list<string>  $studentIds
     * @return list<string>
     */
    public function childrenAmong(string $parentId, array $studentIds): array;
}
