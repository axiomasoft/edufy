<?php namespace IndependentExpression; class Endpoint { public static function Ready() {} private static function Secret() {} public function Instance() {} }
function mixed($flag,$callback) { return ($flag ? [Endpoint::class,'Ready'] : ($callback ?? [Endpoint::class,'Ready']))(); }
function assigned() { return ($cb = [Endpoint::class,'Secret'])(); }
function matched($flag) { return (match ($flag) { true => [Endpoint::class,'Ready'], default => [Endpoint::class,'Secret'] })(); }
function coerced() { ([false=>Endpoint::class,true=>'Secret'])(); ([0.0=>Endpoint::class,1.0=>'Secret'])(); ([0=>Endpoint::class,0=>'Secret'])(); }
function indirect($object,$key,$cb) { ($object->callback)(); ($object[$key])(); $cb(); }
throw new \RuntimeException('This source is an inert review fixture');
