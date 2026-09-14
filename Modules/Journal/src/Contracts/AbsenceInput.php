<?php

declare(strict_types=1);

namespace Journal\Contracts;

final readonly class AbsenceInput
{
    public function __construct(public string $studentId, public string $startsOn, public ?string $endsOn, public string $reason, public ?string $excuseKind = null, public ?AbsenceDocument $document = null, public ?string $documentFileId = null) {}
}
