<?php

declare(strict_types=1);

use Edufy\Runtime\Service;

// Service 'school' composition root (ADR-006): defaults come from edufy/runtime; providers from bootstrap/providers.php.
return Service::configure(basePath: dirname(__DIR__), id: 'school')->create();
