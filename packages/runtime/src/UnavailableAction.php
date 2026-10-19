<?php

declare(strict_types=1);

namespace Edufy\Runtime;

use Illuminate\Http\Request;
use RuntimeException;

/**
 * Route action for a declared operation whose implementation is pending:
 *   Route::post('/x', UnavailableAction::class)->defaults('capability', ['operation' => …, 'owner' => …, 'reason' => …]);
 */
final class UnavailableAction
{
    public function __invoke(Request $request): never
    {
        $capability = $request->route()?->defaults['capability'] ?? null;
        if (! is_array($capability) || ! is_string($capability['operation'] ?? null) || ! is_string($capability['owner'] ?? null)) {
            throw new RuntimeException('Unavailable route must declare defaults.capability {operation, owner, reason}.');
        }

        throw new CapabilityUnavailable($capability['operation'], $capability['owner'], (string) ($capability['reason'] ?? 'implementation_pending'));
    }
}
