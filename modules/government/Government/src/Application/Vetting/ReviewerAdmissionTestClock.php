<?php

declare(strict_types=1);

namespace Government\Application\Vetting;

/**
 * Testing-only observation clock offset for ReviewerAdmission (a readonly class cannot hold static state).
 * Review note D-29: replace with an injected Clock.
 *
 * @internal
 */
final class ReviewerAdmissionTestClock
{
    /** Seconds added to both the monotonic and the wall view of observation age. */
    public static float $offset = 0.0;
}
