<?php
declare(strict_types=1);
// Own mechanism prototype; deliberately not installed in product RuntimeApplication.
final class CDAUnavailable extends RuntimeException {}
final class CDAContainer extends Illuminate\Container\Container {
 private array $owned=[];
 private array $records=[];
 public string $provider='';
 public bool $available=false;
 public array $trace=[];
 public function when($concrete) { throw new CDAUnavailable('raw_contextual_registration_unavailable'); }
 public function addContextualBinding($concrete,$abstract,$implementation) {throw new CDAUnavailable('raw_contextual_registration_unavailable');}
 public function whenHasAttribute(string $attribute,Closure $handler) {throw new CDAUnavailable('contextual_attribute_unavailable');}
 public function resolveFromAttribute(ReflectionAttribute $attribute,ReflectionParameter $parameter) {throw new CDAUnavailable('contextual_attribute_unavailable');}
 public function fireAfterResolvingAttributeCallbacks(array $attributes,$object) {if($attributes!==[]) throw new CDAUnavailable('attribute_callbacks_unavailable');}
 public function install(array $record):void {
  // Prototype record validation uses only this pinned fixture file and a finite target.
  if(array_keys($record)!==['id','provider','target','parameter','factory','path','sha256'] || $record['provider']!==$this->provider || $this->provider!=='CDAProvider' || $record['target']!==CDALocal::class || $record['parameter']!=='value' || $record['factory']!==[CDAFactory::class,'create'] || $record['path']!==__FILE__ || hash_file('sha256',__FILE__)!==$record['sha256'] || isset($this->records[$record['id']]) || $this->getAlias($record['target'])!==$record['target'])throw new CDAUnavailable('invalid_record_or_provider');
  $target=$record['target'];$key='$'.$record['parameter'];
  if(isset($this->contextual[$target][$key]))throw new CDAUnavailable('duplicate_pair');
  $wrapper=function($container)use($record):mixed {
   $this->check();
   if($container!==$this || ! $this->available)throw new CDAUnavailable('di_factory_capability_unavailable');
   $this->trace[]=['id'=>$record['id'],'phase'=>'invoke'];
   return ($record['factory'])($this);
  };
  $this->records[$record['id']]=$record;$this->owned[$target][$key]=$wrapper;
  parent::addContextualBinding($target,$key,$wrapper);
  $this->trace[]=['id'=>$record['id'],'phase'=>'register'];
 }
 private function check():void {
  if($this->contextual!==$this->owned || $this->contextualAttributes!==[])throw new CDAUnavailable('contextual_table_changed');
  foreach($this->records as $r)if($this->getAlias($r['target'])!==$r['target'] || $this->getAlias('$'.$r['parameter'])!=='$'.$r['parameter'] || hash_file('sha256',$r['path'])!==$r['sha256'])throw new CDAUnavailable('contextual_identity_changed');
 }
 protected function getContextualConcrete($abstract) {$this->check();return parent::getContextualConcrete($abstract);}
 protected function findInContextualBindings($abstract) {$this->check();return parent::findInContextualBindings($abstract);}
 public function build($concrete) {$this->check();if($concrete instanceof Closure)throw new CDAUnavailable('direct_closure_build_unavailable');return parent::build($concrete);}
}
final class CDAFactory {public static int $effects=0;public static function create($container):string {++self::$effects;return 'admitted';}}
final class CDALocal {public function __construct(public string|false|null $value=null){} public function local():string{return $this->value??'local';}}
final class CDAHelper {}
final class CDAUsesHelper {public function __construct(public CDAHelper $helper){}}
#[Attribute(Attribute::TARGET_PARAMETER)] final class CDAAttribute implements Illuminate\Contracts\Container\ContextualAttribute {public static int $effects=0;public function __construct(){++self::$effects;} public static function resolve(self $attribute,$container){++self::$effects;return 'attribute';}}
final class CDAAttributed {public function __construct(#[CDAAttribute] public string $value){}}
