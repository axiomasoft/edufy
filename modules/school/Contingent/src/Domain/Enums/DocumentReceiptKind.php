<?php

declare(strict_types=1);

namespace Contingent\Domain\Enums;

enum DocumentReceiptKind: string
{
    case Personally = 'personally';
    case ByProxy = 'by_proxy';
    case Mail = 'mail';
}
