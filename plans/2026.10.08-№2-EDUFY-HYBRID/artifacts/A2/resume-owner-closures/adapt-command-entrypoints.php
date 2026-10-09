<?php
declare(strict_types=1);
$root=getcwd();spl_autoload_register(static function(string$class)use($root){if(str_starts_with($class,'PhpParser\\')){$p=$root.'/vendor/nikic/php-parser/lib/PhpParser/'.str_replace('\\','/',substr($class,10)).'.php';if(is_file($p))require$p;}});
$parser=(new PhpParser\ParserFactory)->createForNewestSupportedVersion();$finder=new PhpParser\NodeFinder;
$profiles=['AiCore'=>'ai','ContentStudio'=>'content','Billing'=>'commerce','Marketplace'=>'commerce','Moderation'=>'moderation','Social'=>'community','Messenger'=>'community','Platform'=>'platform'];
$evidence=$root.'/plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/resume-owner-closures/';$caps=json_decode(file_get_contents($evidence.'owner-capabilities-proposal.json'),true);$results=[];
foreach($profiles as$module=>$profile){$dir=$root.'/Modules/'.$module.'/src/Presentation/Console';if(!is_dir($dir))continue;
foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir,FilesystemIterator::SKIP_DOTS))as$file){if(!str_ends_with($file->getPathname(),'.php'))continue;
 $path=substr($file->getPathname(),strlen($root)+1);$bytes=file_get_contents($file->getPathname());$nodes=$parser->parse($bytes);$tr=new PhpParser\NodeTraverser;$tr->addVisitor(new PhpParser\NodeVisitor\NameResolver);$nodes=$tr->traverse($nodes);$edits=[];
 foreach($finder->findInstanceOf($nodes,PhpParser\Node\Stmt\Class_::class)as$class){$handle=$class->getMethod('handle');if(!$handle||!$handle->stmts)continue;$name=(string)$class->namespacedName;$capability=$profile.'.console.'.strtolower((string)$class->name);$resolution='';
  foreach($handle->params as$param){$type=$param->type;if(!$type instanceof PhpParser\Node\Name)continue;$target=(string)$type;$text=substr($bytes,$param->getStartFilePos(),$param->getEndFilePos()-$param->getStartFilePos()+1);$old=substr($bytes,$type->getStartFilePos(),$type->getEndFilePos()-$type->getStartFilePos()+1);$new=str_replace($old,$old.'|false|null',$text);if(!$param->default)$new.=' = null';$edits[]=['start'=>$param->getStartFilePos(),'end'=>$param->getEndFilePos()+1,'text'=>$new];
   $paramName=$param->var->name;$resolution.="\n        $".$paramName.' = \\'.$module.'\\Infrastructure\\Composition\\OwnerAdmission::resolve($'.$paramName.', \\'.$target.'::class);';
  }
  $at=strpos($bytes,'{',$handle->getStartFilePos());$edits[]=['start'=>$at+1,'end'=>$at+1,'text'=>"\n        \\".$module."\\Infrastructure\\Composition\\OwnerAdmission::require('".$capability."');".$resolution];
  $caps[$profile][$capability]=['available'=>false,'owner'=>$profile,'reason'=>'A2 console operation unavailable until owner schema and business protocol integration.'];$results[]=['path'=>$path,'class'=>$name,'capability'=>$capability];
 }
 usort($edits,fn($a,$b)=>$b['start']<=>$a['start']);$next=strlen($bytes)+1;foreach($edits as$e){if($e['end']>$next)throw new RuntimeException('Overlap '.$path);$bytes=substr($bytes,0,$e['start']).$e['text'].substr($bytes,$e['end']);$next=$e['start'];}if($edits)file_put_contents($file->getPathname(),$bytes);
}}
file_put_contents($evidence.'owner-capabilities-proposal.json',json_encode($caps,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n");file_put_contents($evidence.'command-entrypoints.json',json_encode($results,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n");echo count($results)." command entries admitted\n";
