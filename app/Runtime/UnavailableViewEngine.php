<?php

declare(strict_types=1);

namespace App\Runtime;

use Illuminate\Contracts\View\Engine;

/** Executable templates need their own sealed compilation protocol before admission. */
final readonly class UnavailableViewEngine implements Engine
{
    public function __construct(private RuntimeSelection $selection) {}

    public function get($path, array $data = [])
    {
        self::reject($this->selection);
    }

    public static function reject(RuntimeSelection $selection): never
    {
        throw new CapabilityUnavailable($selection->runtime().'.view.render', $selection->runtime(), 'compiled_view_seal_pending');
    }
}
