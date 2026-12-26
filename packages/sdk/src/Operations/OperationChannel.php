<?php

declare(strict_types=1);

namespace Edufy\Sdk\Operations;

/** Transport channel through which an operation is invoked. */
enum OperationChannel: string
{
    case Rest = 'rest';
    case Wire = 'wire';
    case Mcp = 'mcp';
    case InProcess = 'in_process';
}
