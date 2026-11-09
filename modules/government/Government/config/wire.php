<?php

declare(strict_types=1);

// Caller credentials of the government wire boundary (sha256 hashes only; values come from the deployment).
return [
    'credentials' => [],
    // Explicit machine authority in addition to the service credential's operation allowlist.
    'tenant_directory_machine_grants' => [],
];
