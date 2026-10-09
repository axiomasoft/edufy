<?php
declare(strict_types=1);
$root=dirname(__DIR__,5);require $root.'/vendor/autoload.php';
final class PeerDenied extends RuntimeException {}
final class PeerFactory {public static int $effects=0;public static function value($c):string{++self::$effects;return 'admitted';}}
final class PeerLocal {public function __construct(public string|false|null $value=null){} }
final class PeerHelper {}
final class PeerNeedsHelper {public function __construct(public PeerHelper $helper){} }
final class PeerReal {public function __construct(public Illuminate\Contracts\Container\Container|false|null $container=null){} }
final class PeerAttributeTarget {public function __construct(#[PeerUnknownAttribute] public string $value='local'){} }
final class PeerContainer extends Illuminate\Container\Container {
 private array $ledger=[];private array $records=[];public string $provider='peer';public bool $available=false;
 public function when($concrete){throw new PeerDenied('raw');}
 public function addContextualBinding($concrete,$abstract,$implementation){throw new PeerDenied('raw');}
 public function registerPeer(string $provider,string $hash):void {
  if($provider!==$this->provider||$provider!=='peer'||$hash!==hash_file('sha256',__FILE__)||$this->records)throw new PeerDenied('record');
  $f=function($c){$this->guard();if($c!==$this||!$this->available)throw new PeerDenied('pending');return PeerFactory::value($this);};
  parent::addContextualBinding(PeerLocal::class,'$value',$f);$this->ledger=$this->contextual;$this->records=[PeerLocal::class];
 }
 private function guard():void {if($this->contextual!==$this->ledger||$this->contextualAttributes!==[])throw new PeerDenied('map');if($this->records&&$this->getAlias(PeerLocal::class)!==PeerLocal::class)throw new PeerDenied('alias');}
 private function attributes(array $attrs):void {foreach($attrs as $a)throw new PeerDenied('unsupported attribute '.$a->getName());}
 public function build($concrete){$this->guard();if($concrete instanceof Closure)throw new PeerDenied('direct closure');$r=new ReflectionClass($concrete);$this->attributes($r->getAttributes());if($m=$r->getConstructor())foreach($m->getParameters() as $p)$this->attributes($p->getAttributes());return parent::build($concrete);}
 protected function resolve($abstract,$parameters=[],$raiseEvents=true){$this->guard();return parent::resolve($abstract,$parameters,$raiseEvents);}
 public function call($callback,array $parameters=[],$defaultMethod=null){$this->guard();$r=new ReflectionFunction($callback);foreach($r->getParameters()as$p)$this->attributes($p->getAttributes());return parent::call($callback,$parameters,$defaultMethod);}
 protected function getContextualConcrete($abstract){$this->guard();return parent::getContextualConcrete($abstract);}
 protected function findInContextualBindings($abstract){$this->guard();return parent::findInContextualBindings($abstract);}
 public function resolveFromAttribute(ReflectionAttribute $a,ReflectionParameter $p){throw new PeerDenied('virtual attribute denial');}
 public function fireAfterResolvingAttributeCallbacks(array $attrs,$object){$this->attributes($attrs);}
}
$autoload=0;$attributeEffects=0;
spl_autoload_register(function($name)use(&$autoload,&$attributeEffects){if($name==='PeerUnknownAttribute'){++$autoload;eval('#[Attribute(Attribute::TARGET_PARAMETER)] final class PeerUnknownAttribute implements Illuminate\\Contracts\\Container\\ContextualAttribute {public function __construct(){++$GLOBALS["attributeEffects"]; } public static function resolve(self $a,$c){return "bad";}}');}},true,true);
$rows=[];function test(string $id,callable $f,int $expected=0):void {global $rows;PeerFactory::$effects=0;$out=$f();if(PeerFactory::$effects!==$expected)throw new LogicException($id);$rows[]=['id'=>$id,'factory_effects'=>PeerFactory::$effects,'outcome'=>$out];}
function reject(callable $f):string{try{$f();}catch(PeerDenied$e){return $e->getMessage();}throw new LogicException('expected denial');}
function peer(bool $a=false):PeerContainer{$c=new PeerContainer;$c->registerPeer('peer',hash_file('sha256',__FILE__));$c->available=$a;return$c;}
function actual(string $owner='notifications'):App\Runtime\RuntimeApplication{global$root;$p=[Illuminate\Events\EventServiceProvider::class,Illuminate\Log\LogServiceProvider::class,Illuminate\Log\Context\ContextServiceProvider::class,Illuminate\Routing\RoutingServiceProvider::class];return new App\Runtime\RuntimeApplication($root,new App\Runtime\RuntimeSelection(['runtime'=>$owner,'process'=>'console','context'=>'build','revision'=>'independent-fixture','storage_root'=>$root.'/storage/hybrid/contextual-di-admission-detail-review/probes','composition'=>['profiles'=>[$owner=>['modules'=>[],'processes'=>['console'=>['providers'=>$p,'records'=>[]]]]],'records'=>[],'capabilities'=>[]]]));}
$app=actual();
test('main01.actual_RuntimeApplication_RED',function()use($app){$app->when(PeerLocal::class)->needs('$value')->give(fn()=>PeerFactory::value($app));if($app->build(PeerLocal::class)->value!=='admitted')throw new LogicException('actual');return'current product name factory before default';},1);
test('main02.plain_Container_RED',function(){$c=new Illuminate\Container\Container;$c->when(PeerLocal::class)->needs('$value')->give(fn()=>PeerFactory::value($c));$c->build(PeerLocal::class);return'outside runtime contract';},1);
test('main03.raw_when',fn()=>reject(fn()=>(new PeerContainer)->when(PeerLocal::class)));
test('main04.raw_add',fn()=>reject(fn()=>(new PeerContainer)->addContextualBinding(PeerLocal::class,'$value',fn()=>PeerFactory::value(null))));
test('main05.direct_table',function(){$c=new PeerContainer;$c->contextual[PeerLocal::class]['$value']=fn()=>PeerFactory::value($c);return reject(fn()=>$c->build(PeerLocal::class));});
test('main06.unrelated_table',function(){$c=peer(true);$c->contextual['Other']['$unknown']=fn()=>PeerFactory::value($c);return reject(fn()=>$c->build(PeerLocal::class));});
test('main07.attribute_table',function(){$c=new PeerContainer;$c->contextualAttributes['Other']=fn()=>PeerFactory::value($c);return reject(fn()=>$c->build(PeerHelper::class));});
test('main08.provider_mismatch',fn()=>reject(fn()=>(new PeerContainer)->registerPeer('other',hash_file('sha256',__FILE__))));
test('main09.hash_mismatch',fn()=>reject(fn()=>(new PeerContainer)->registerPeer('peer',str_repeat('0',64))));
test('main10.duplicate',function(){$c=peer();return reject(fn()=>$c->registerPeer('peer',hash_file('sha256',__FILE__)));});
test('main11.pending_build',fn()=>reject(fn()=>peer()->build(PeerLocal::class)));
test('main12.pending_makeWith',fn()=>reject(fn()=>peer()->makeWith(PeerLocal::class,[])));
test('main13.legitimate_factory',function(){if(peer(true)->build(PeerLocal::class)->value!=='admitted')throw new LogicException('value');return'admitted';},1);
test('main14.per_invocation',function(){$c=peer(true);$c->build(PeerLocal::class);$c->available=false;return reject(fn()=>$c->build(PeerLocal::class));},1);
test('main15.local_default',function(){if((new PeerContainer)->build(PeerLocal::class)->value!==null)throw new LogicException('default');return'null';});
test('main16.constructible_helper',function(){if(!(new PeerContainer)->build(PeerNeedsHelper::class)->helper instanceof PeerHelper)throw new LogicException('helper');return'helper';});
test('main17.named_default_override',function(){if(peer()->makeWith(PeerLocal::class,['value'=>'supplied'])->value!=='supplied')throw new LogicException('named');return'identity/value preserved';});
test('main18.late_replacement',function(){$c=peer(true);$c->contextual[PeerLocal::class]['$value']=fn()=>PeerFactory::value($c);return reject(fn()=>$c->build(PeerLocal::class));});
test('main19.alias',function(){$c=peer(true);$c->alias('replacement',PeerLocal::class);return reject(fn()=>$c->make(PeerLocal::class));});
test('main20.attribute_build_before_autoload',function()use(&$autoload){$n=$autoload;$v=reject(fn()=>(new PeerContainer)->build(PeerAttributeTarget::class));if($autoload!==$n)throw new LogicException('early autoload');return$v;});
$call=function(#[PeerUnknownAttribute] string $value='local'){return$value;};
test('main21.call_before_attribute_autoload',function()use($call,&$autoload){$n=$autoload;$v=reject(fn()=>(new PeerContainer)->call($call));if($autoload!==$n)throw new LogicException('call autoload');return$v;});
test('main22.direct_static_BoundMethod_autoload_RED',function()use($call,&$autoload,&$attributeEffects){$n=$autoload;$v=reject(fn()=>Illuminate\Container\BoundMethod::call(new PeerContainer,$call));if($autoload!==$n+1||$attributeEffects!==0)throw new LogicException('static path');return'IS_INSTANCEOF autoload precedes virtual denial; raw static source must be rejected';});
require$root.'/Modules/Clubs/src/Application/Sessions/CreateAdHocSession.php';require$root.'/Modules/Government/src/Application/Ministry/GovernmentEvents.php';
foreach([['academy',Clubs\Application\Sessions\CreateAdHocSession::class,'schools'],['government',Government\Application\Ministry\GovernmentEvents::class,'events']]as[$owner,$class,$name]){
 test($owner.'.actual_default',function()use($owner,$class,$name){$o=actual($owner)->build($class);if((new ReflectionProperty($o,$name))->getValue($o)!==null)throw new LogicException('owner default');return'null, no owner method';});
 test($owner.'.actual_name_RED',function()use($owner,$class,$name){$c=actual($owner);$c->when($class)->needs('$'.$name)->give(function(){++PeerFactory::$effects;throw new RuntimeException('peer marker');});try{$c->build($class);}catch(RuntimeException$e){if($e->getMessage()!=='peer marker')throw$e;return'factory before owner method';}throw new LogicException('missing marker');},1);
 test($owner.'.prototype_raw_reject',fn()=>reject(fn()=>(new PeerContainer)->when($class)));
}
test('named01.actual_real_Container',function()use($app){$app->when(PeerReal::class)->needs('$container')->give(fn()=>PeerFactory::value(null));if($app->makeWith(PeerReal::class,['container'=>$app])->container!==$app)throw new LogicException('actual named');return'real RuntimeApplication preserved';});
test('named02.prototype_real_Container',function()use($app){if((new PeerContainer)->makeWith(PeerReal::class,['container'=>$app])->container!==$app)throw new LogicException('peer named');return'real RuntimeApplication preserved';});
$events=$app->make('events');$binding=$app->getBindings()['events']['concrete'];$bindingReflection=new ReflectionFunction($binding);$baseBinding=['class'=>$events::class,'source'=>$bindingReflection->getFileName(),'line'=>$bindingReflection->getStartLine(),'binding_record_count'=>count(array_filter(json_decode(file_get_contents($root.'/architecture/composition/framework.json'),true)['records'],fn($r)=>$r['kind']==='binding'))];
if(count($rows)!==30)throw new LogicException('count');echo json_encode(['php'=>PHP_VERSION,'case_count'=>count($rows),'main_cases'=>22,'owner_cases'=>6,'named_real_cases'=>2,'cases'=>$rows,'base_provider_registered_Closure'=>$baseBinding,'attribute_autoload_effects'=>$autoload,'attribute_constructor_effects'=>$attributeEffects,'native_boot'=>false,'product_protection_implemented'=>false],JSON_THROW_ON_ERROR).PHP_EOL;
