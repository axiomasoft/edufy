<?php
declare(strict_types=1);
$root=getcwd();
spl_autoload_register(static function(string $class)use($root){if(str_starts_with($class,'PhpParser\\')){$path=$root.'/vendor/nikic/php-parser/lib/PhpParser/'.str_replace('\\','/',substr($class,10)).'.php';if(is_file($path))require $path;}});
$parser=(new PhpParser\ParserFactory)->createForNewestSupportedVersion();
$modules=['AiCore'=>'ai','ContentStudio'=>'content','Billing'=>'commerce','Marketplace'=>'commerce','Moderation'=>'moderation','Social'=>'community','Messenger'=>'community'];
$finder=new PhpParser\NodeFinder;
$changes=[];$caps=[];$defaults=[];
// Exact primitive Kernel execution contracts are local; pure compatibility values remain usable.
$kernelSafe=['Platform\\Contracts\\TenantContext','Platform\\Contracts\\NamedTransition','Platform\\Contracts\\NamedCreationTransition','Platform\\Contracts\\NamedStateCarrier','Platform\\Domain\\Models\\ModelSnapshot','Platform\\Contracts\\AuditRecord','Platform\\Contracts\\EventEnvelopeData','Platform\\Contracts\\ErasureReport','Platform\\Contracts\\RetentionResult'];
$families=['Application','Domain','Infrastructure','Presentation'];
foreach($modules as $module=>$profile){
 $rolesModules=$profile==='commerce'?['Billing','Marketplace']:($profile==='community'?['Social','Messenger']:[$module]);
 $files=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/Modules/'.$module.'/src',FilesystemIterator::SKIP_DOTS));
 foreach($files as $file){
  $path=substr($file->getPathname(),strlen($root)+1);
  if(!str_ends_with($path,'.php')||str_contains($path,'/Contracts/')||str_contains($path,'/Infrastructure/Composition/')||str_ends_with($path,'ServiceProvider.php'))continue;
  $bytes=file_get_contents($file->getPathname());$nodes=$parser->parse($bytes);$traverser=new PhpParser\NodeTraverser;$traverser->addVisitor(new PhpParser\NodeVisitor\NameResolver);$resolved=$traverser->traverse($nodes);
  $edits=[];$fileCases=[];
  foreach($finder->findInstanceOf($resolved,PhpParser\Node\Stmt\Class_::class) as $class){
   if(!$class->name)continue;
   $name=(string)$class->namespacedName;$dependencyParams=[];
   $constructor=$class->getMethod('__construct');
   if($constructor){foreach($constructor->params as $param){
    $type=$param->type;$nullable=$type instanceof PhpParser\Node\NullableType;
    $actual=$nullable?$type->type:$type;
    if(!$actual instanceof PhpParser\Node\Name)continue;
    $target=(string)$actual;
    // Framework values and immutable input DTOs are not collaborator lookups.
    $namespace=explode('\\',$target)[0];
    if(!is_dir($root.'/Modules/'.$namespace)&&!in_array($namespace,['Platform'],true))continue;
    if(in_array($target,$kernelSafe,true)||preg_match('/(?:Data|Definition|Descriptor|Key|Result|Report|Snapshot|Transition|Carrier|Enum|Status)$/',$target))continue;
    $dependencyParams[(string)$param->var->name]=$target;
    if($param->flags!==0){
     $original=substr($bytes,$param->getStartFilePos(),$param->getEndFilePos()-$param->getStartFilePos()+1);
     $typeText=substr($bytes,$type->getStartFilePos(),$type->getEndFilePos()-$type->getStartFilePos()+1);
     $replacement=str_replace($typeText,$nullable?substr($typeText,1).'|false|null':$typeText.'|false|null',$original);
     if($param->default===null)$replacement.=' = null';
     $edits[]=['start'=>$param->getStartFilePos(),'end'=>$param->getEndFilePos()+1,'text'=>$replacement];
    }
   }}
   $foreignDependencyParams=array_filter($dependencyParams,fn($target)=>!in_array(explode('\\',$target)[0],$rolesModules,true)&&!in_array($target,$kernelSafe,true));
   foreach($class->getMethods() as $method){
    if($method->stmts===null)continue;
    $methodName=(string)$method->name;
    $methodForeign=[];
    foreach($finder->findInstanceOf($method->stmts,PhpParser\Node\Name\FullyQualified::class) as $ref){
     $target=(string)$ref;$ns=explode('\\',$target)[0];
     if(is_dir($root.'/Modules/'.$ns)&&!in_array($ns,$rolesModules,true)&&!in_array($target,$kernelSafe,true))$methodForeign[$target]=true;
    }
    $props=$finder->findInstanceOf($method->stmts,PhpParser\Node\Expr\PropertyFetch::class);
    foreach($props as $property){if($property->var instanceof PhpParser\Node\Expr\Variable&&$property->var->name==='this'&&$property->name instanceof PhpParser\Node\Identifier){$propertyName=(string)$property->name;if(isset($foreignDependencyParams[$propertyName]))$methodForeign[$foreignDependencyParams[$propertyName]]=true;}}
    // The pending execution boundary is finite per affected operation, never a namespace export.
    if($methodName!=='__construct'&&$methodForeign){
     // Local descriptor/metadata methods must remain callable at provider boot.
     if(in_array($methodName,['register','transitions','creation','definitions','registerAll','registerDefaults','key','model','mechanism','settingKey','guards'],true))continue;
     $capability=$profile.'.'.strtolower(str_replace('\\','.',substr($name,strlen($module)+1))).'.'.$methodName;
     $at=strpos($bytes,'{',$method->getStartFilePos());$edits[]=['start'=>$at+1,'end'=>$at+1,'text'=>"\n        \\".$module."\\Infrastructure\\Composition\\OwnerAdmission::require('".$capability."');"];
     $caps[$profile][$capability]=['available'=>false,'owner'=>$profile,'reason'=>'A2 owner integration pending; B/C business protocols are unavailable.'];
     $fileCases[]=['class'=>$name,'method'=>$methodName,'capability'=>$capability,'foreign_targets'=>array_keys($methodForeign)];
     if($method->isPublic()&&!str_contains($path,'/Models/'))$defaults[$module][$name]=$capability;
    }
   }
   // Replace promoted collaborator reads only, preserving assignment and lazy construction.
   foreach($dependencyParams as $paramName=>$target){
    $paramFound=null;foreach($constructor->params as $param)if($param->var->name===$paramName)$paramFound=$param;
    if($paramFound->flags===0)continue;
    foreach($class->getMethods() as $method){if($method->stmts===null)continue;
     foreach($finder->findInstanceOf($method->stmts,PhpParser\Node\Expr\PropertyFetch::class) as $property){
      if($property->var instanceof PhpParser\Node\Expr\Variable&&$property->var->name==='this'&&$property->name instanceof PhpParser\Node\Identifier&&(string)$property->name===$paramName){
       $start=$property->getStartFilePos();$end=$property->getEndFilePos()+1;
       // A promoted property may be intentionally reassigned in a mutable service.
       if(preg_match('/^\s*(?:=|\+=|\?\?=)/',substr($bytes,$end,8)))continue;
       $edits[]=['start'=>$start,'end'=>$end,'text'=>'\\'.$module.'\\Infrastructure\\Composition\\OwnerAdmission::resolve($this->'.$paramName.', \\'.$target.'::class)'];
      }
     }
    }
   }
  }
  if(!$edits)continue;
  usort($edits,fn($a,$b)=>$b['start']<=>$a['start']);$next=strlen($bytes)+1;
  foreach($edits as $edit){if($edit['end']>$next)throw new RuntimeException('Overlapping edits '.$path);$bytes=substr($bytes,0,$edit['start']).$edit['text'].substr($bytes,$edit['end']);$next=$edit['start'];}
  $changes[$path]=['baseline_sha256'=>hash_file('sha256',$file->getPathname()),'methods'=>$fileCases,'edit_count'=>count($edits)];file_put_contents($file->getPathname(),$bytes);
 }
}
$evidence=$root.'/plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/resume-owner-closures/';
foreach(['boundary-adaptations'=>$changes,'owner-capabilities-proposal'=>$caps,'owner-defaults-proposal'=>$defaults] as $name=>$data)file_put_contents($evidence.$name.'.json',json_encode($data,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n");
echo count($changes)." source files adapted\n";
