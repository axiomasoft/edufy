<?php

declare(strict_types=1);

$directory = json_decode((string) (env('NOTIFICATIONS_BILLING_ALERT_RECIPIENTS') ?: '{}'), true, flags: JSON_THROW_ON_ERROR);
if (! is_array($directory)) {
    throw new InvalidArgumentException('NOTIFICATIONS_BILLING_ALERT_RECIPIENTS must be a JSON directory.');
}

return $directory;
