<?php

declare(strict_types=1);

return [
    // U7 prerequisite: verified backfill of ALL active grounds plus an ordered delivery watermark.
    // Per-sanction revisions and event-owned deactivation alone do not establish completeness.
    // No backfill/watermark exists yet. Pending terminal facts need reconciliation after it is provided.
    'sanction_projection_complete' => false,
];
