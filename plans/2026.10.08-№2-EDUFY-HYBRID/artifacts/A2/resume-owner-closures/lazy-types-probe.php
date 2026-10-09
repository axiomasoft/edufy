<?php
declare(strict_types=1);
$autoload=[];$GLOBALS['ownerProbeEffects']=0;
spl_autoload_register(static function(string $name)use(&$autoload):void{$autoload[]=$name;throw new RuntimeException('PROBE_AUTOLOAD:'.$name);});
$results=[];
$check=static function(string $name,callable $test)use(&$results,&$autoload):void{$before=count($autoload);$test();if(count($autoload)!==$before)throw new RuntimeException('Unexpected autoload '.$name);$results[]=['case'=>$name,'autoload'=>0];};
$check('declaration.singleton.union.intersection.dnf.parameter.property.return',static function(){require __DIR__.'/lazy-types-fixture.php';});
$check('reflection.type_names_are_metadata',static function(){foreach([OwnerTypeProbe\LocalPort::class,OwnerTypeProbe\LazyTypes::class]as$class){$r=new ReflectionClass($class);foreach($r->getProperties()as$p)$p->getType();foreach($r->getMethods()as$m){$m->getReturnType();foreach($m->getParameters()as$p){$p->getType();if($p->isDefaultValueAvailable())$p->getDefaultValue();}}}});
$object=null;
$check('new.union_default_null',static function()use(&$object){$object=new OwnerTypeProbe\LazyTypes;if($object->dependency!==null)throw new RuntimeException('Wrong default');});
$check('new.union_named_false',static function(){if((new OwnerTypeProbe\LazyTypes(dependency:false))->dependency!==false)throw new RuntimeException('False identity lost');});
$check('call.nullable_default',static function()use($object){if($object->nullable()!==null)throw new RuntimeException('nullable');});
$check('call.union_default_and_false',static function()use($object){if($object->union()!==null||$object->union(input:false)!==false)throw new RuntimeException('union');});
$check('call.dnf_default',static function()use($object){if($object->dnf()!==null)throw new RuntimeException('dnf');});
foreach(['singleton','intersection','nullable','union','dnf']as$method){$check('wrong_argument.'.$method.'.before_body',static function()use($object,$method){$before=$GLOBALS['ownerProbeEffects'];try{$object->$method(input:new stdClass);throw new RuntimeException('Wrong object admitted');}catch(TypeError){}if($before!==$GLOBALS['ownerProbeEffects'])throw new RuntimeException('Method body ran');});}
foreach(['singleton','unionProperty','intersectionProperty','dependency']as$property){$check('wrong_property.'.$property.'.before_assignment',static function()use($object,$property){try{$object->$property=new stdClass;throw new RuntimeException('Wrong property admitted');}catch(TypeError){}});}
$loading=[];
foreach(['extends'=>'class BadExtends extends \\OwnerProbeMissing\\AbsentBase {}','implements'=>'class BadImplements implements \\OwnerProbeMissing\\AbsentInterface {}','new'=>'new \\OwnerProbeMissing\\AbsentNew;','default_constant'=>'function value($x=\\OwnerProbeMissing\\AbsentDefault::VALUE){} value();','attribute'=>'#[\\OwnerProbeMissing\\AbsentAttribute] class Attr{} (new ReflectionClass(Attr::class))->getAttributes()[0]->newInstance();']as$name=>$code){$before=count($autoload);try{eval($code);throw new RuntimeException('Loading negative did not load');}catch(Throwable $e){$cause=$e;while($cause->getPrevious()!==null)$cause=$cause->getPrevious();if(!str_starts_with($cause->getMessage(),'PROBE_AUTOLOAD:'))throw$e;}if(count($autoload)!==$before+1)throw new RuntimeException('Loading count');$loading[]=['case'=>$name,'autoload'=>1];}
echo json_encode(['php'=>PHP_VERSION,'product_autoload'=>false,'cases'=>$results,'loading_controls'=>$loading,'pure_effects'=>$GLOBALS['ownerProbeEffects'],'declared_missing'=>array_filter(get_declared_classes(),static fn($c)=>str_starts_with($c,'OwnerProbeMissing\\'))],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR)."\n";
