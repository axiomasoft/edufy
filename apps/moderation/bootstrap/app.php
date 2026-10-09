<?php

declare(strict_types=1);

// Service 'moderation' composition root (ADR-006): defaults come from edufy/runtime; providers from bootstrap/providers.php.
return Edufy\Runtime\Service::configure(basePath: dirname(__DIR__), id: 'moderation')->create();
