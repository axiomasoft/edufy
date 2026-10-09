<?php
declare(strict_types=1);
require dirname(__DIR__,5).'/vendor/autoload.php';
require __DIR__.'/prototype.php';
final readonly class CDARealInjected {public function __construct(public Illuminate\Contracts\Container\Container|false|null $container=null){}}
$providers=[Illuminate\Events\EventServiceProvider::class,Illuminate\Log\LogServiceProvider::class,Illuminate\Log\Context\ContextServiceProvider::class,Illuminate\Routing\RoutingServiceProvider::class];
$selection=new App\Runtime\RuntimeSelection(['runtime'=>'notifications','process'=>'console','context'=>'build','revision'=>'fixture','storage_root'=>dirname(__DIR__,5).'/storage/hybrid/contextual-di-admission-detail/probes','composition'=>['profiles'=>['notifications'=>['modules'=>[],'processes'=>['console'=>['providers'=>$providers,'records'=>[]]]]],'records'=>[],'capabilities'=>[]]]);
$app=new App\Runtime\RuntimeApplication(dirname(__DIR__,5),$selection);$effects=0;
$app->when(CDARealInjected::class)->needs('$container')->give(function()use(&$effects):never{++$effects;throw new RuntimeException('must not execute');});
$o=$app->makeWith(CDARealInjected::class,['container'=>$app]);if($o->container!==$app || $effects!==0)throw new LogicException('actual identity');
$c=new CDAContainer;$o=$c->makeWith(CDARealInjected::class,['container'=>$app]);if($o->container!==$app)throw new LogicException('prototype identity');
echo json_encode(['php'=>PHP_VERSION,'case_count'=>2,'cases'=>[['id'=>'actual.RuntimeApplication.named_real_container','factory_effects'=>0,'identity_preserved'=>true],['id'=>'prototype.named_real_RuntimeApplication','factory_effects'=>0,'identity_preserved'=>true]],'native_boot'=>false,'product_protection_implemented'=>false,'db'=>false,'network'=>false],JSON_THROW_ON_ERROR).PHP_EOL;
