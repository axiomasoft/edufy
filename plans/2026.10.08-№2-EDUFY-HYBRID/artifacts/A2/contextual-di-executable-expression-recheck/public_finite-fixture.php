<?php namespace IndependentExpression; class Endpoint { public static function Ready() {} private static function Secret() {} public function Instance() {} }
function coalesced($flag) { return (($flag ? ['1'=>'rEaDy','0'=>Endpoint::class] : 'IndependentExpression\\Endpoint::READY') ?? Endpoint::Ready(...))(); }
function shorthand() { return ([1=>'Ready',0=>Endpoint::class] ?: ['0'=>Endpoint::class,'1'=>'Ready'])(); }
function named() { return array_map(array: [], callback: [1=>'Ready',0=>Endpoint::class]); }
throw new \RuntimeException('This source is an inert review fixture');
