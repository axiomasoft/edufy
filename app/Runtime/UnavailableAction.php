<?php

declare(strict_types=1);

namespace App\Runtime;

use Illuminate\Http\Request;

final class UnavailableAction
{
    public function __invoke(Request $request): never
    {
        $record = $request->route()->getAction('runtime_record');
        if (! is_array($record)) {
            throw new \RuntimeException('Unavailable route has no operation record.');
        }
        app(CompositionManifest::class)->requireOperation($record);
        throw new CapabilityUnavailable($record['id'], app(RuntimeSelection::class)->runtime(), 'implementation_pending');
    }
}
