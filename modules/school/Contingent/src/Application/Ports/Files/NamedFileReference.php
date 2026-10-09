<?php

declare(strict_types=1);

namespace Contingent\Application\Ports\Files;

use InvalidArgumentException;

/** Local consumer copy of Files/Contracts/NamedFileReference (owner: files); disposition pending:B3.1 (A2.5). */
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
