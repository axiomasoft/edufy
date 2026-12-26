<?php

declare(strict_types=1);

arch('chassis SDK classes use strict types')
    ->expect('Edufy\Sdk')
    ->toUseStrictTypes();

arch('chassis SDK contains no debug helpers')
    ->expect(['dd', 'dump', 'ray', 'var_dump', 'print_r'])
    ->not->toBeUsedIn('Edufy\Sdk');

arch('chassis Wire classes use strict types and avoid debug helpers')
    ->expect('Edufy\Wire')
    ->toUseStrictTypes()
    ->and(['dd', 'dump', 'ray', 'var_dump'])
    ->not->toBeUsedIn('Edufy\Wire');

arch('tooling src uses strict types and avoids debug helpers')
    ->expect('EdufyTools')
    ->toUseStrictTypes()
    ->and(['dd', 'dump', 'ray'])
    ->not->toBeUsedIn('EdufyTools');

arch('chassis SDK enums are backed')
    ->expect('Edufy\Sdk')
    ->enums()
    ->toImplement(BackedEnum::class);

arch('chassis Kernel enums are backed')
    ->expect('Edufy\Kernel')
    ->enums()
    ->toImplement(BackedEnum::class);

arch('chassis Wire enums are backed')
    ->expect('Edufy\Wire')
    ->enums()
    ->toImplement(BackedEnum::class);
