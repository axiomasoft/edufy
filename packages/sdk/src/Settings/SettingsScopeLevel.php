<?php

declare(strict_types=1);

namespace Edufy\Sdk\Settings;

enum SettingsScopeLevel: int
{
    case System = 0;
    case Platform = 10;
    case Region = 20;
    case Municipality = 30;
    case Organization = 40;
    case Group = 50;
    case User = 60;
}
