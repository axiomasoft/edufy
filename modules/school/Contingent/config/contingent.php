<?php

declare(strict_types=1);

return [
    // Opt-in application only. Production also requires catalog admission and durable scoped coverage.
    // Declared transport recipients retain events while this is off; legacy membership commands stay active.
    'sanction_events_enabled' => env('CONTINGENT_SANCTION_EVENTS_ENABLED', false),
    // U7 prerequisite: verified backfill of ALL active grounds plus an ordered delivery watermark.
    // Per-sanction revisions and event-owned deactivation alone do not establish completeness.
    // Bounded bootstrap persists that proof by scope. Production subscription checks it for every relevant fact.
    // Incomplete delivery throws without committing inbox or revision. This legacy flag alone is never proof.
    'sanction_projection_complete' => false,
];
