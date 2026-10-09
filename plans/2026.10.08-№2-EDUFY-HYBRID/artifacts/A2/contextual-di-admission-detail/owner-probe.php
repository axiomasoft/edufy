<?php
declare(strict_types=1);
require dirname(__DIR__,5).'/vendor/autoload.php';
require __DIR__.'/prototype.php';
require dirname(__DIR__,5).'/Modules/Clubs/src/Application/Sessions/CreateAdHocSession.php';
require dirname(__DIR__,5).'/Modules/Government/src/Application/Ministry/GovernmentEvents.php';
$providers=[Illuminate\Events\EventServiceProvider::class,Illuminate\Log\LogServiceProvider::class,Illuminate\Log\Context\ContextServiceProvider::class,Illuminate\Routing\RoutingServiceProvider::class];
$rows=[];
foreach([['academy',Clubs\Application\Sessions\CreateAdHocSession::class,'schools'],['government',Government\Application\Ministry\GovernmentEvents::class,'events']] as [$owner,$class,$name]) {
 $selection=new App\Runtime\RuntimeSelection(['runtime'=>$owner,'process'=>'console','context'=>'build','revision'=>'fixture','storage_root'=>dirname(__DIR__,5).'/storage/hybrid/contextual-di-admission-detail/probes','composition'=>['profiles'=>[$owner=>['modules'=>[],'processes'=>['console'=>['providers'=>$providers,'records'=>[]]]]],'records'=>[],'capabilities'=>[]]]);
 $app=new App\Runtime\RuntimeApplication(dirname(__DIR__,5),$selection);
 $o=$app->build($class);if((new ReflectionProperty($o,$name))->getValue($o)!==null)throw new LogicException('default');
 $rows[]=['id'=>$owner.'.actual.defaults','factory_effects'=>0,'owner_body_invoked'=>false];
 $effects=0;$app->when($class)->needs('$'.$name)->give(function()use(&$effects):never {++$effects;throw new RuntimeException('owner-name-factory-marker');});
 try {$app->build($class);throw new LogicException('missing marker');}catch(RuntimeException $e){if($e->getMessage()!=='owner-name-factory-marker'||$effects!==1)throw $e;}
 $rows[]=['id'=>$owner.'.actual.contextual_name_RED','parameter'=>$name,'factory_effects'=>$effects,'owner_body_invoked'=>false];
 $c=new CDAContainer;$effects=0;
 try {$c->when($class)->needs('$'.$name)->give(function()use(&$effects){++$effects;});throw new LogicException('missing denial');}catch(CDAUnavailable $e){if($effects!==0)throw new LogicException('early effects');}
 $rows[]=['id'=>$owner.'.prototype.raw_context_rejected','factory_effects'=>$effects,'owner_body_invoked'=>false];
}
echo json_encode(['php'=>PHP_VERSION,'case_count'=>count($rows),'cases'=>$rows,'scope'=>'two actual owner constructor mechanisms; zero owner methods/provider boot','native_boot'=>false,'product_protection_implemented'=>false,'db'=>false,'network'=>false],JSON_THROW_ON_ERROR).PHP_EOL;
