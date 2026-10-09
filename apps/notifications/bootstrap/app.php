<?php

declare(strict_types=1);

use Edufy\Runtime\Service;

// Service 'notifications' composition root (ADR-006): defaults come from edufy/runtime; providers from bootstrap/providers.php.
return Service::configure(basePath: dirname(__DIR__), id: 'notifications')->create();
