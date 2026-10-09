<?php

declare(strict_types=1);

// Credential/session configuration is owned by modules/identity/Identity/config/auth.php.
return [
    'defaults' => ['guard' => 'principal', 'passwords' => null],
    'guards' => ['principal' => ['driver' => 'principal']],
    'providers' => [],
    'passwords' => [],
];
