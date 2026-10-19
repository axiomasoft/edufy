<?php

namespace Fixture\Owner;

use Fixture\Attribute;
use Fixture\Local;
use Fixture\Reusable;
use Foreign\Group\Base as ParentAlias;
use Foreign\Group\Contract;
use Foreign\Group\Helper as Alias;

#[Attribute]
class Subject extends ParentAlias implements Contract
{
    use Reusable { Reusable::work as alternate; }

    public const VALUE = Local::VALUE;

    public const MARKER = Alias::class;

    public function defaults(Alias $value = new Alias): void {}

    public function run(Alias|Local $input): ?Alias
    {
        Alias::class;
        app(Alias::class);
        app('named.alias');
        new Alias;
        Alias::work();

        return null;
    }
}

require __DIR__.'/included.php';
// This file must never be required by offline scanning.
\file_put_contents(__DIR__.'/EXECUTED', 'product PHP executed');

// Offline fixture symbol, never a claimed internal PHP function.
function app(...$arguments)
{
    return null;
}
