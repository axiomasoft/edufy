<?php

declare(strict_types=1);

namespace AiCore\Application\Ports\Voice;

/** Application port for reconciling stale voice session attempts. */
interface VoiceSessionReconciler
{
    public function reconcile(string $school): void;
}
