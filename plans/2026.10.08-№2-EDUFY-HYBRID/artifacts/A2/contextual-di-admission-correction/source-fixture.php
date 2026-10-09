<?php
namespace CDACorrectionFixture;
use Illuminate\Container\BoundMethod as BM;
function raw($app, $callback) { return BM::call($app, $callback); }
function query($callback) { return BM::getCallReflector($callback); }
function dynamic($class, $method, $app, $callback) { return $class::$method($app, $callback); }
function member($app, $callback, $method) { return BM::$method($app, $callback); }
#[InertMetadata] final class Local { public function __construct(#[UnknownDI] public string|false|null $value = null) {} }
