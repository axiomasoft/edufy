<?php

declare(strict_types=1);

return [
    'accel_redirect' => filter_var(env('FILES_X_ACCEL_REDIRECT', false), FILTER_VALIDATE_BOOLEAN),
];
