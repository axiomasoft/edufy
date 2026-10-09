<?php

declare(strict_types=1);

namespace Files\Contracts;

use InvalidArgumentException;

final readonly class NamedFileReference
{
    public function __construct(
        public string $attachableType,
        public string $attachableId,
        public string $fileId,
    ) {
        if ($attachableType === '' || $attachableId === '' || $fileId === '') {
            throw new InvalidArgumentException('Именованная ссылка на файл должна содержать тип, носитель и файл.');
        }
    }
}
