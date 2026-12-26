<?php

declare(strict_types=1);

namespace Edufy\Runtime\Operations;

enum OperationChannel: string
{
    case Rest = 'rest';
    case Wire = 'wire';
    case Mcp = 'mcp';
    case InProcess = 'in_process';
}
