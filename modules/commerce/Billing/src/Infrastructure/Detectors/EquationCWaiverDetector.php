<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Detectors;

use Illuminate\Support\Facades\Schema;

final readonly class EquationCWaiverDetector
{
    /**
     * Named deviation H-2: third accounting (`feature_usages`) is intentionally absent.
     *
     * @return list<string>
     */
    public function deviationIds(): array
    {
        if (Schema::hasTable('feature_usages')) {
            return ['feature_usages_present'];
        }

        return ['H-2:equation_c_waived'];
    }
}
