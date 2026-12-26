<?php

declare(strict_types=1);

namespace Government\Contracts;

enum MinistrySeeLevel: string
{
    case None = 'none';
    case Directory = 'directory';
    case Dashboard = 'dashboard';
}
