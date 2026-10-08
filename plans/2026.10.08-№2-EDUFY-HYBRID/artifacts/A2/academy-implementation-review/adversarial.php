<?php
declare(strict_types=1);
require __DIR__.'/replay.php';
$extra=[];$initial=$effects;
$test=static function(bool $v,string $name)use(&$extra):void{if(!$v)throw new RuntimeException('independent FAIL '.$name);$extra[]=$name;};
foreach($constructorClasses as $class=>$params){
 $rc=new ReflectionClass($class);$test($rc->isReadOnly(),'readonly '.$class);
 foreach((new ReflectionMethod($class,'__construct'))->getParameters()as $i=>$param){
  $type=$param->getType();$test($type instanceof ReflectionUnionType,'real union '.$class.' '.$param->name);
  $types=array_map(fn($t)=>$t->getName(),$type->getTypes());
  $test(in_array($params[$i]['resolved_name'],$types,true),'original real type '.$class.' '.$param->name);
  $app->when($class)->needs($params[$i]['resolved_name'])->give($dependencyClosure);
  $test(in_array('Closure',$types,true)&&in_array('null',$types,true)&&count($types)===3,'finite types '.$class.' '.$param->name);
  $test($param->name===$params[$i]['name']&&$param->isDefaultValueAvailable()&&$param->getDefaultValue()===null,'original name null default '.$class.' '.$param->name);
 }
 $app->when($class)->needs('SchoolOrg\\Contracts\\ScheduleSource')->give($dependencyClosure);
 $app->when($class)->needs('Platform\\Contracts\\TenantContext')->give($dependencyClosure);
 $test($app->build($class) instanceof $class,'contextual public build '.$class);
}
foreach($signatures['paths']as $entry)foreach($entry['public_methods']as $method)if($method['method']==='handle'&&str_contains($entry['path'],'/Presentation/Console/')){
 $bytes=file_get_contents($stage.'/'.$entry['path']);preg_match('/namespace ([^;]+);/',$bytes,$ns);preg_match('/final class (\w+)/',$bytes,$cn);$class=$ns[1].'\\'.$cn[1];
 foreach((new ReflectionMethod($class,'handle'))->getParameters()as $i=>$p){$types=array_map(fn($t)=>$t->getName(),$p->getType()->getTypes());$test(in_array($method['parameters'][$i]['resolved_name'],$types,true)&&$p->name===$method['parameters'][$i]['name']&&$p->getDefaultValue()===null,'original real command signature '.$class.' '.$p->name);}
}
foreach(Clubs\Infrastructure\Composition\AcademyOperations::pending() as $target=>$cap){$alias='review.alias.'.count($extra);$app->alias($target,$alias);$before=$effects;try{$app->make($alias);throw new RuntimeException('alias admitted');}catch(App\Runtime\CapabilityUnavailable $e){$test($e->envelope()['error']['operation']===$cap&&$effects===$before,'actual alias '.$target);}}
$valid=[['submitted',null],['prescreen',null],['prescreen_hold',null],['in_review',null],['changes_requested',null],['approved','approved'],['rejected','rejected'],['rejected','revoked'],['withdrawn','withdrawn']];
foreach(['submitted','prescreen','prescreen_hold','in_review','changes_requested','approved','rejected','withdrawn','unknown','']as $s)foreach([null,'approved','rejected','revoked','withdrawn','unknown','']as $k){
 if(in_array([$s,$k],$valid,true))continue;$before=$effects;
 try{$audience->recipientIds($uuid,$s,$k);throw new RuntimeException('invalid pair admitted');}catch(LogicException $e){$test($e->getMessage()==='Некорректная пара status/resolution_kind допуска секции.'&&$before===$effects,'invalid audience '.json_encode([$s,$k]));}
}
$test($app->call([$calendar,'skips'],['date'=>'invalid','followSchoolCalendar'=>false])===false,'BoundMethod local calendar');
$before=$effects;try{$app->call([$calendar,'skips'],['date'=>'invalid','followSchoolCalendar'=>true]);throw new RuntimeException('calendar admitted');}catch(App\Runtime\CapabilityUnavailable $e){$test($e->envelope()['error']['operation']==='academy.sessions.calendar'&&$before===$effects,'BoundMethod pending calendar');}
$saved=$app->make(App\Runtime\CompositionManifest::class);unset($app[App\Runtime\CompositionManifest::class]);
foreach([fn()=>Clubs\Infrastructure\Composition\AcademyAdmission::require('academy.sessions.calendar'),fn()=>(new Clubs\Application\Materialization\CalendarFilter)->skips('date',true)]as $i=>$fn){
 try{$fn();throw new RuntimeException('missing manifest admitted');}catch(App\Runtime\CapabilityUnavailable $e){$test($e->envelope()['error']===['code'=>'capability_unavailable','operation'=>'academy.sessions.calendar','owner'=>'academy','reason'=>'runtime_selection_missing'],'missing manifest '.$i);}
}
$test((new Clubs\Application\Materialization\CalendarFilter)->skips('invalid',false)===false,'missing manifest local branch');$app->instance(App\Runtime\CompositionManifest::class,$saved);
$test($effects===$initial&&$foreign===[],'all independent adversarial zero effects');
$result=['status'=>'PASS_independent_adversarial','checks'=>$extra,'effects_before'=>$initial,'effects_after'=>$effects,'foreign_autoload'=>$foreign,'limits'=>['local SQL and DDL trapped, no application DB','source acceptance and held event/migrate integrations unchanged']];
file_put_contents($scratch.'/adversarial.json',json_encode($result,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n");echo json_encode(['independent_checks'=>count($extra),'effects_unchanged'=>$initial===$effects,'foreign'=>$foreign])."\n";
