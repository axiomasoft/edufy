<?php

declare(strict_types=1);

namespace Government\Application\Ports\Files;

use RuntimeException;

/** Files refused byte intake with 404: this immutable upload is missing or expired, and no bytes were applied. */
final class UploadUnavailable extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Files upload is missing or expired; byte intake was not applied.');
    }
}
