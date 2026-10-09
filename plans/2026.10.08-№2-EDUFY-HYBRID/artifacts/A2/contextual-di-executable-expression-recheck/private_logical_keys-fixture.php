<?php namespace IndependentExpression; class Endpoint { public static function Ready() {} private static function Secret() {} public function Instance() {} }
function numbered() { return (['1' => 'Secret', 0 => Endpoint::class])(); }
function implicit() { return ([0 => Endpoint::class, 'Secret'])(); }
throw new \RuntimeException('This source is an inert review fixture');
