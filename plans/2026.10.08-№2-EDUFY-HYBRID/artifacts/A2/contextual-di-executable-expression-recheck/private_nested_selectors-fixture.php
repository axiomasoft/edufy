<?php namespace IndependentExpression; class Endpoint { public static function Ready() {} private static function Secret() {} public function Instance() {} }
function nested($flag) { return ($flag ? ([Endpoint::class,'Secret'] ?? Endpoint::Ready(...)) : 'IndependentExpression\\Endpoint::Ready')(); }
function shorthand() { return ([Endpoint::class,'Secret'] ?: [Endpoint::class,'Ready'])(); }
throw new \RuntimeException('This source is an inert review fixture');
