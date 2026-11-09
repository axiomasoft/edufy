<?php

declare(strict_types=1);

namespace ContentStudio\Domain\Content\Enums;

enum VidJobStatus: string
{
    case Queued = 'queued';
    case Running = 'running';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    case Retrying = 'retrying';
}
