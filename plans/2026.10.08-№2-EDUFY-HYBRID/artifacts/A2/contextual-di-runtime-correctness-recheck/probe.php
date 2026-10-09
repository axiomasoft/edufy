<?php
declare(strict_types=1);
$root = dirname(__DIR__, 5);
$base = $root.'/storage/hybrid/contextual-di-runtime-correctness-recheck/fixture';
$loader = require $base.'/vendor/autoload.php';
$loader->addClassMap(require $base.'/vendor/composer/autoload_classmap.php');
require $base.'/bootstrap/runtime.php';
require $base.'/tests/Unit/Runtime/ContextualAdmissionTest.php';
use App\Runtime\RuntimeApplication;
use App\Runtime\RuntimeSelection;
use App\Runtime\CapabilityUnavailable;
use RuntimeAdmissionTests\FixtureValues;
use RuntimeAdmissionTests\FixtureProvider;
use RuntimeAdmissionTests\Factory;
use RuntimeAdmissionTests\Helper;
use RuntimeAdmissionTests\DefaultTarget;
$receipt = json_decode(file_get_contents($base.'/receipt.json'), true, flags: JSON_THROW_ON_ERROR);
$observations=[];
$check=static function (bool $condition,string $id) use (&$observations):void {
 if (!$condition) {throw new LogicException('FAILED '.$id);}
 $observations[$id]=['result'=>'PASS'];
};
$denied=static function(string $id,callable $operation,string $reason) use (&$observations):void {
 try {$operation();throw new LogicException('Missing rejection '.$id);} catch(CapabilityUnavailable $e) {
  if ($e->reason!==$reason) {throw new LogicException('Wrong rejection '.$id.': '.$e->reason);}
  $observations[$id]=['result'=>'PASS','operation'=>$e->operation,'reason'=>$e->reason];
 }
};
$fresh=static function(bool $available=false) use ($base,$receipt):RuntimeApplication {
 $r=$receipt;$r['composition']['capabilities']['notifications.value.factory']['available']=$available;
 $app=new RuntimeApplication($base,new RuntimeSelection($r));FixtureValues::config($app);return $app;
};
$snapshot=static fn(RuntimeApplication $app,string $name):array=>(new ReflectionProperty($app,$name))->getValue($app);
$corrupt=static function(RuntimeApplication $app,string $name,callable $change) use($snapshot):void {
 (new ReflectionProperty($app,$name))->setValue($app,$change($snapshot($app,$name)));
};
$app=$fresh();$check(PHP_VERSION==='8.5.8','pinned.real.php85');
$check($app->make('app')===$app && $app->make(Illuminate\Container\Container::class)===$app,'base.canonical.application.identity');
foreach(['useAppPath'=>'path','useBootstrapPath'=>'path.bootstrap','useConfigPath'=>'path.config','useDatabasePath'=>'path.database','useLangPath'=>'path.lang','usePublicPath'=>'path.public','useStoragePath'=>'path.storage'] as $method=>$key) {
 $value=$base.'/custom/'.str_replace('.','/',$key);$app->$method($value);$check($app->make($key)===$value,'base.real.path.setter.'.$method);
}
$check($app->configurationIsCached()===false && $app->make('config_loaded_from_cache')===false,'base.real.configuration.cacheflag');
$check($app->make('config') instanceof Illuminate\Config\Repository,'base.real.bootstrap.config');
FixtureValues::request($app);$request=$app->make('request');FixtureValues::request($app);$check($app->make('request') instanceof Illuminate\Http\Request && $app->make('request')!==$request,'base.real.console.request.replace');
$app=$fresh();$events=$app->make('events');$check($events instanceof Illuminate\Events\Dispatcher && $app->make('events')===$events,'cache.shared.actual.factory.identity');
$app->alias('events','recheck.event.one');$app->alias('recheck.event.one','recheck.event.two');$app->alias('recheck.event.two','recheck.event.three');$app->alias('events','recheck.event.one');
$check($app->make('recheck.event.three')===$events,'alias.first.chain.same_target.reuse');
$aliases=$snapshot($app,'aliases');$instances=$snapshot($app,'instances');
$denied('alias.recorded.canonical.instance.reject',fn()=>FixtureValues::ordinary($app,'recheck.event.three',new Helper),'recorded_binding_instance_requires_source_provenance');
$check($snapshot($app,'aliases')===$aliases && $snapshot($app,'instances')===$instances,'alias.instance.reject.before.both.mutations');
FixtureValues::ordinary($app,'recheck.ordinary',new Helper);
$denied('alias.recorded.retarget.reject',fn()=>$app->alias('recheck.ordinary','recheck.event.one'),'binding_alias_retarget_not_admitted');
$check($snapshot($app,'aliases')===$aliases,'alias.retarget.reject.before.mutation');
$denied('alias.three_node.cycle.reject',fn()=>$app->alias('recheck.event.three','recheck.event.one'),'alias_cycle_not_admitted');
$check($snapshot($app,'aliases')===$aliases && $app->make('recheck.event.three')===$events,'alias.cycle.map_and.identity.preserved');
$app->forgetInstance('events');$new=$app->make('recheck.event.three');$check($new instanceof Illuminate\Events\Dispatcher && $new!==$events,'cache.shared.forget_and_recreate.alias');
$scoped=$app->make(Illuminate\Log\Context\Repository::class);$check($app->make(Illuminate\Log\Context\Repository::class)===$scoped,'cache.scoped.reuse');$app->forgetScopedInstances();
$check($app->make(Illuminate\Log\Context\Repository::class)!==$scoped && $app->make('events')===$new,'cache.scoped.forget_preserves.shared');
$value=new Helper;FixtureValues::ordinary($app,'recheck.explicit',$value);$app->alias('recheck.explicit','recheck.explicit.alias');$replacement=new Helper;
FixtureValues::ordinary($app,'recheck.explicit.alias',$replacement);$check($app->make('recheck.explicit.alias')===$replacement && $app->make('recheck.explicit')===$value,'instance.indexed.ordinary.alias.replace');
$app->forgetInstance('recheck.explicit');FixtureValues::ordinary($app,'recheck.explicit',$value);$check($app->make('recheck.explicit')===$value,'instance.indexed.ordinary.forget_reuse');
$aliases=$snapshot($app,'aliases');$instances=$snapshot($app,'instances');
$denied('instance.unindexed.caller.reject',fn()=>$app->instance('recheck.explicit',new Helper),'foreign_di_source');
$check($snapshot($app,'aliases')===$aliases && $snapshot($app,'instances')===$instances,'instance.unindexed.reject.before.mutation');
foreach(['pre','post','base','config','request'] as $mode) {
 $app=$fresh();if($mode==='post'){$app->make('events');}if($mode==='request'){FixtureValues::request($app);}
 $key=match($mode){'base'=>'app','config'=>'config','request'=>'request',default=>'events'};
 $corrupt($app,'instances',static function(array $map)use($key):array{$map[$key]=new Helper;return $map;});
 $denied('cache.foreign.'.$mode.'.integrity',fn()=>$app->assertDIIntegrity(),'instance_table_identity_mismatch');
 $denied('cache.foreign.'.$mode.'.return_rejected',fn()=>$app->make($key),'instance_table_identity_mismatch');
}
foreach(['extra','closure','shared'] as $mode) {
 $app=$fresh();$corrupt($app,'bindings',static function(array $map)use($mode):array {
  if($mode==='extra'){$map['events']['extra']=true;}elseif($mode==='closure'){$map['events']['concrete']=static fn()=>new Helper;}else{$map['events']['shared']=false;}return $map;
 });
 $denied('binding.strict.row.'.$mode,fn()=>$app->make('events'),'binding_table_identity_mismatch');
}
$app=$fresh();$app->register(FixtureProvider::class);$shared=$app->make('test.shared');
$check($app->makeWith('test.shared',['override'=>'supplied'])!==$shared && $app->make('test.shared')===$shared,'cache.named.shared.preserves.original');
$nested=null;$app->afterResolving('events',function($value,$app)use(&$nested):void{$nested=$app->make('events');$app->make('log');});
$check($app->make('events')===$nested && $app->make('log') instanceof Illuminate\Log\LogManager,'cache.real.parent.callback.nested_identity');
$app->forgetInstances();$check($app->make('events') instanceof Illuminate\Events\Dispatcher,'cache.whole.forget.factory.recreate');
$app=$fresh();$app->afterResolving('events',function($value,$app)use($corrupt):void{$corrupt($app,'instances',static function(array $map):array{$map['events']=new Helper;return $map;});});
$denied('cache.callback.foreign_before_return',fn()=>$app->make('events'),'instance_table_identity_mismatch');
$app=$fresh();$app->register(FixtureProvider::class);Factory::$corruptCache=true;
try{$denied('cache.original.factory.corruption',fn()=>$app->make('test.shared'),'instance_table_identity_mismatch');}finally{Factory::$corruptCache=false;}
$app=$fresh();$instances=$snapshot($app,'instances');$aliases=$snapshot($app,'aliases');
$denied('contextual.indexed.instance_before_registration',fn()=>FixtureValues::ordinary($app,DefaultTarget::class,new Helper),'recorded_binding_instance_requires_source_provenance');
$denied('contextual.alias_before_registration',fn()=>$app->alias(DefaultTarget::class,'recheck.context'),'contextual_alias_not_admitted');
$check($snapshot($app,'instances')===$instances && $snapshot($app,'aliases')===$aliases,'contextual.rejection.before.cache_and_alias_mutation');
$app->register(FixtureProvider::class);$denied('contextual.registered.instance',fn()=>FixtureValues::ordinary($app,DefaultTarget::class,new Helper),'recorded_binding_instance_requires_source_provenance');
$before=Factory::$effects;$denied('contextual.unavailable.no_factory',fn()=>$app->make(DefaultTarget::class),'test.unavailable');$check(Factory::$effects===$before,'contextual.unavailable.zero_effects');
$check($app->makeWith(DefaultTarget::class,['value'=>'named'])->value==='named','contextual.named_override');
$app=$fresh(true);$app->register(FixtureProvider::class);$before=Factory::$effects;$check($app->make(DefaultTarget::class)->value==='factory' && $app->make(DefaultTarget::class)->value==='factory' && Factory::$effects===$before+2,'contextual.available.invocation_repeated_no_cache');
$app=$fresh();$check($app->make(DefaultTarget::class)->value===null && $app->call([new DefaultTarget,'invoke'])===null && $app->call(DefaultTarget::class, ['value'=>'named'],'invoke')==='named','ordinary.real.Container.call.default_and_named_defaultMethod');
$check($app->makeWith(RuntimeAdmissionTests\TransferTarget::class,['container'=>$app])->container===$app,'ordinary.named.container.identity');
$app->register(FixtureProvider::class);$check($app->make('test.outer')==='inner','permit.real.nested.factory');
foreach(['self','cross'] as $mode){$before=Factory::$effects;$denied('permit.indexed.factory.'.$mode,fn()=>$app->make('test.'.$mode),'binding_build_permit_unavailable');$check(Factory::$effects===$before+1 && $app->make('test.inner')==='inner','permit.one_shot.and_cleanup.'.$mode);}
try{$app->makeWith('test.throw',['value'=>'poison']);throw new LogicException('Missing fixture exception');}catch(RuntimeException $e){$check($e->getMessage()==='fixture exception' && $app->makeWith(RuntimeAdmissionTests\TransferTarget::class,['container'=>$app])->container===$app && $app->build(RuntimeAdmissionTests\TransferTarget::class)->container===null,'permit.exception.finally_restores_frames');}
$denied('permit.direct.original_closure',fn()=>$app->build($app->getBindings()['events']['concrete']),'binding_build_permit_unavailable');
try{$app->registrationScope->run(new stdClass,FixtureProvider::class,'register',fn()=>null);throw new LogicException('No writer rejection');}catch(LogicException $e){$check($e->getMessage()==='Registration scope writer or phase mismatch.','registration.private.writer');}
$app=$fresh();FixtureValues::request($app);$url=$app->make('url');$check($url instanceof Illuminate\Routing\UrlGenerator && $app->make('routes')===$app->make('router')->getRoutes() && $app->make('url')===$url,'URL.actual.original.extender_and_routes_relation');
$check($app->make(Illuminate\Foundation\PackageManifest::class) instanceof App\Runtime\ClosedPackageManifest && $app->make('router') instanceof App\Runtime\RuntimeRouter,'recipes.actual.two_unresolved_replacements');
$app=$fresh();$check(!class_exists(Platform\Contracts\PersonalData::class,false),'metadata.exact.type_initially_unloaded');
$model=$app->make(Notifications\Domain\Models\Notification::class);$check($model instanceof Illuminate\Database\Eloquent\Model && $model->getTable()==='notifications' && $model->getAttributes()===[] && !$model->exists,'metadata.real.indexed.Notification.construct_no_DB');
$check($app->makeWith(Notifications\Domain\Models\Notification::class,['attributes'=>[]])->getTable()==='notifications','metadata.real.model.named_constructor');
$check($app->make(RuntimeAdmissionTests\MetadataTarget::class)->value==='default','metadata.fixture.exact.class_types');
$autoload=[];$trap=static function(string $class)use(&$autoload):void{if(str_starts_with($class,'RuntimeAdmissionUnknown\\')||$class==='Platform\\Contracts\\PersonalDataExtra'){$autoload[]=$class;}};spl_autoload_register($trap,true,true);
try{$denied('metadata.unknown.before_type_load',fn()=>$app->build(RuntimeAdmissionTests\UnknownAttributeTarget::class),'attribute_not_admitted_v1');$denied('metadata.lookalike.before_type_load',fn()=>$app->build(RuntimeAdmissionTests\MetadataLookalikeTarget::class),'attribute_not_admitted_v1');$denied('metadata.exact_wrong_scope',fn()=>$app->build(RuntimeAdmissionTests\WrongMetadataScopeTarget::class),'attribute_not_admitted_v1');$check($autoload===[],'metadata.unknown.zero_type_autoload');}finally{spl_autoload_unregister($trap);}
$check($app->build(RuntimeAdmissionTests\TransferTarget::class)->container===null,'metadata.denial_preserves_ordinary_runtime');
echo json_encode(['php'=>PHP_VERSION,'observations'=>$observations,'count'=>count($observations),'runtime_source_sha256'=>hash_file('sha256',$base.'/app/Runtime/RuntimeApplication.php'),'fixture_only'=>true,'db'=>false,'network'=>false],JSON_THROW_ON_ERROR).PHP_EOL;
