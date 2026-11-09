<?php

declare(strict_types=1);

// Only a deployment operator enables issuance in this owning app. No HTTP issuance or actor fallback.
return ['enabled' => (bool) env('PLATFORM_TRANSCRIPT_CLEANUP_ENABLED', false)];
