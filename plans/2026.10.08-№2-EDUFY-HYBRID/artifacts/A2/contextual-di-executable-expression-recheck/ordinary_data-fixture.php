<?php namespace IndependentExpression; class Endpoint { public static function Ready() {} private static function Secret() {} public function Instance() {} }
function values($object) { foreach ([1=>'php',0=>'blade'] as $value) {} $aliases=['One'=>Endpoint::class,'Two'=>Endpoint::class]; $ordinary=[0=>'concrete',1=>'shared']; return ['concrete','shared'] === ['target_source','registration_source'] && 'IndependentExpression\\Endpoint::Secret' !== 'IndependentExpression\\Endpoint::Ready' && $object::class; }
throw new \RuntimeException('This source is an inert review fixture');
