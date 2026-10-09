<?php
declare(strict_types=1);
require dirname(__DIR__,5).'/vendor/autoload.php';
require __DIR__.'/prototype.php';
$rows=[];
function checkCase(string $id,callable $fn,int $effects=0):void {global $rows;CDAFactory::$effects=0;CDAAttribute::$effects=0;$outcome=$fn();if(CDAFactory::$effects!==$effects || CDAAttribute::$effects!==0)throw new LogicException($id.' effects');$rows[]=['id'=>$id,'factory_effects'=>CDAFactory::$effects,'attribute_effects'=>CDAAttribute::$effects,'outcome'=>$outcome];}
function denied(callable $fn):string {try {$fn();}catch(CDAUnavailable $e){return $e->getMessage();}throw new LogicException('expected early denial');}
function record():array {return ['id'=>'di.context.prototype.local.value','provider'=>'CDAProvider','target'=>CDALocal::class,'parameter'=>'value','factory'=>[CDAFactory::class,'create'],'path'=>__DIR__.'/prototype.php','sha256'=>hash_file('sha256',__DIR__.'/prototype.php')];}
function admitted(bool $available=false):CDAContainer {$c=new CDAContainer;$c->provider='CDAProvider';$c->install(record());$c->provider='';$c->available=$available;return $c;}
foreach(['drivers','accounts','container'] as $key)checkCase('prototype.raw_registration.'.$key,fn()=>denied(fn()=>(new CDAContainer)->when(CDALocal::class)->needs('$'.$key)->give(function(){++CDAFactory::$effects;})));
checkCase('prototype.raw_add',fn()=>denied(fn()=>(new CDAContainer)->addContextualBinding(CDALocal::class,'$value',function(){++CDAFactory::$effects;})));
checkCase('prototype.direct_table',function(){$c=new CDAContainer;$c->contextual[CDALocal::class]['$value']=function(){++CDAFactory::$effects;};return denied(fn()=>$c->build(CDALocal::class));});
checkCase('prototype.provider_mismatch',fn()=>denied(fn()=>(new CDAContainer)->install(record())));
checkCase('prototype.stale_source',function(){$c=new CDAContainer;$c->provider='CDAProvider';$r=record();$r['sha256']=str_repeat('0',64);return denied(fn()=>$c->install($r));});
checkCase('prototype.pending_build',fn()=>denied(fn()=>admitted()->build(CDALocal::class)));
checkCase('prototype.pending_makeWith',fn()=>denied(fn()=>admitted()->makeWith(CDALocal::class,[])));
checkCase('prototype.admitted_factory',function(){$o=admitted(true)->build(CDALocal::class);if($o->value!=='admitted')throw new LogicException('factory value');return 'admitted';},1);
checkCase('prototype.repeated_factory',function(){$c=admitted(true);$c->build(CDALocal::class);$c->build(CDALocal::class);if(count($c->trace)!==3)throw new LogicException('trace');return 'two fresh invocations';},2);
checkCase('prototype.named_supplied',function(){$o=admitted()->makeWith(CDALocal::class,['value'=>'named-real']);if($o->value!=='named-real')throw new LogicException('named value');return $o->value;});
checkCase('prototype.default_local_branch',function(){$o=(new CDAContainer)->build(CDALocal::class);if($o->local()!=='local')throw new LogicException('local');return $o->local();});
checkCase('prototype.constructible_helper',function(){$o=(new CDAContainer)->build(CDAUsesHelper::class);if(!$o->helper instanceof CDAHelper)throw new LogicException('helper');return 'real helper';});
checkCase('prototype.late_substitution',function(){$c=admitted(true);$c->contextual[CDALocal::class]['$value']=function(){++CDAFactory::$effects;};return denied(fn()=>$c->build(CDALocal::class));});
checkCase('prototype.alias_changed',function(){$c=admitted(true);$c->alias('replacement',CDALocal::class);return denied(fn()=>$c->make(CDALocal::class));});
checkCase('prototype.duplicate',function(){$c=admitted(true);$c->provider='CDAProvider';return denied(fn()=>$c->install(record()));});
checkCase('prototype.attribute_constructor',fn()=>denied(fn()=>(new CDAContainer)->build(CDAAttributed::class)));
checkCase('prototype.BoundMethod_attribute',fn()=>denied(fn()=>Illuminate\Container\BoundMethod::call(new CDAContainer,function(#[CDAAttribute] string $value){})));
checkCase('prototype.BoundMethod_default',function(){$c=admitted();$v=Illuminate\Container\BoundMethod::call($c,function(string|false|null $value=null){return $value??'local';});if($v!=='local')throw new LogicException('bound default');return $v;});
checkCase('prototype.direct_closure_build',fn()=>denied(fn()=>(new CDAContainer)->build(function(){++CDAFactory::$effects;})));
// Actual final RuntimeApplication, with real base providers, no bootstrap/config/ORM/native launch.
$providers=[Illuminate\Events\EventServiceProvider::class,Illuminate\Log\LogServiceProvider::class,Illuminate\Log\Context\ContextServiceProvider::class,Illuminate\Routing\RoutingServiceProvider::class];
$selection=new App\Runtime\RuntimeSelection(['runtime'=>'notifications','process'=>'console','context'=>'build','revision'=>'fixture','storage_root'=>dirname(__DIR__,5).'/storage/hybrid/contextual-di-admission-detail/probes','composition'=>['profiles'=>['notifications'=>['modules'=>[],'processes'=>['console'=>['providers'=>$providers,'records'=>[]]]]],'records'=>[],'capabilities'=>[]]]);
$app=new App\Runtime\RuntimeApplication(dirname(__DIR__,5),$selection);
$actualEffects=0;$app->when(CDALocal::class)->needs('$value')->give(function()use(&$actualEffects){++$actualEffects;return 'actual-name-factory';});$o=$app->build(CDALocal::class);
if($actualEffects!==1||$o->value!=='actual-name-factory')throw new LogicException('actual runtime mechanism');
$rows[]=['id'=>'actual.RuntimeApplication.inherited_name_factory_RED','factory_effects'=>$actualEffects,'class'=>$app::class,'method_declared_by'=>(new ReflectionMethod($app,'resolvePrimitive'))->getDeclaringClass()->getName(),'native_boot'=>false,'outcome'=>'current source executes name factory before default'];
echo json_encode(['php'=>PHP_VERSION,'cases'=>$rows,'case_count'=>count($rows),'actual_runtime_mechanism'=>true,'product_protection_implemented'=>false,'native_boot'=>false,'db'=>false,'network'=>false],JSON_THROW_ON_ERROR).PHP_EOL;
