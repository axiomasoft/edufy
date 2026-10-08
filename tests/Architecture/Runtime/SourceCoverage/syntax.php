<?php
namespace Fixture\Owner;

use Foreign\Group\{Base as ParentAlias, Contract, Helper as Alias};
use Foreign\Unused;
use function strlen as length;
use const PHP_VERSION as VERSION;

#[\Fixture\Attribute]
class Subject extends ParentAlias implements Contract
{
    use \Fixture\Reusable { \Fixture\Reusable::work as alternate; }

    public const VALUE = \Fixture\Local::VALUE;
    public const MARKER = Alias::class;

    public function defaults(Alias $value = new Alias()): void {}

    public function run(Alias|\Fixture\Local $input): ?Alias
    {
        Alias::class;
        app(Alias::class);
        app('named.alias');
        new Alias();
        Alias::work();
        return null;
    }
}

require __DIR__.'/included.php';
// This file must never be required by offline scanning.
\file_put_contents(__DIR__.'/EXECUTED', 'product PHP executed');

// Offline fixture symbol, never a claimed internal PHP function.
function app(...$arguments) { return null; }
