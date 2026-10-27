<?php

declare(strict_types=1);

return [
    // U7 prerequisite: verified backfill of ALL active grounds plus an ordered delivery watermark.
    // Per-sanction revisions and event-owned deactivation alone do not establish completeness.
    // No backfill/watermark exists yet. Terminal delivery throws without committing inbox or revision, so the
    // delivery owner must retain/retry the same event after verification. This flag alone is not that proof.
    'sanction_projection_complete' => false,
];
