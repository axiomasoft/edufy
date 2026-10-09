<?php
declare(strict_types=1);
$root=getcwd();spl_autoload_register(static function(string$class)use($root){if(str_starts_with($class,'PhpParser\\')){$p=$root.'/vendor/nikic/php-parser/lib/PhpParser/'.str_replace('\\','/',substr($class,10)).'.php';if(is_file($p))require$p;}});
$parser=(new PhpParser\ParserFactory)->createForNewestSupportedVersion();$finder=new PhpParser\NodeFinder;
$profiles=['AiCore'=>'ai','ContentStudio'=>'content','Billing'=>'commerce','Marketplace'=>'commerce','Moderation'=>'moderation','Social'=>'community','Messenger'=>'community'];$evidence=$root.'/plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/resume-owner-closures/';$caps=json_decode(file_get_contents($evidence.'owner-capabilities-proposal.json'),true);$results=[];
foreach($profiles as$module=>$profile){foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator('Modules/'.$module.'/src',FilesystemIterator::SKIP_DOTS))as$file){$path=$file->getPathname();if(!str_ends_with($path,'.php')||str_contains($path,'/Contracts/')||str_ends_with($path,'ServiceProvider.php')||str_contains($path,'/Infrastructure/Composition/'))continue;
 $bytes=file_get_contents($path);$nodes=$parser->parse($bytes);$tr=new PhpParser\NodeTraverser;$tr->addVisitor(new PhpParser\NodeVisitor\NameResolver);$nodes=$tr->traverse($nodes);$edits=[];
 foreach($finder->findInstanceOf($nodes,PhpParser\Node\Stmt\Class_::class)as$class){if(!$class->name)continue;$className=(string)$class->namespacedName;
  foreach($class->getMethods()as$method){$name=(string)$method->name;if(!$method->stmts||in_array($name,['register','transitions','creation','__construct'],true))continue;
   $body=substr($bytes,$method->getStartFilePos(),$method->getEndFilePos()-$method->getStartFilePos()+1);
   // Existing exact foreign-operation guard already precedes local effects.
   if(str_contains($body,'OwnerAdmission::require('))continue;
   foreach($method->stmts as$stmt){$calls=$finder->findInstanceOf([$stmt],PhpParser\Node\Expr\StaticCall::class);$effect=null;
    foreach($calls as$call){if(!$call->name instanceof PhpParser\Node\Identifier||!$call->class instanceof PhpParser\Node\Name)continue;$target=(string)$call->class;$operation=(string)$call->name;
     if($target==='Illuminate\\Support\\Facades\\DB'||$operation==='query'&&is_dir('Modules/'.explode('\\',$target)[0])){$effect=$call;break;}}
    if(!$effect)continue;
    $capability=$profile.'.'.strtolower(str_replace('\\','.',substr($className,strlen($module)+1))).'.'.$name;
    $at=$stmt->getStartFilePos();$lineStart=strrpos(substr($bytes,0,$at),"\n");$indent=$lineStart===false?'        ':substr($bytes,$lineStart+1,$at-$lineStart-1);if(trim($indent)!=='')$indent='        ';
    $edits[]=['start'=>$at,'end'=>$at,'text'=>'\\'.$module."\\Infrastructure\\Composition\\OwnerAdmission::require('".$capability."');\n".$indent];
    $caps[$profile][$capability]=['available'=>false,'owner'=>$profile,'reason'=>'A2 owner schema and business operation unavailable pending B/C integration.'];$results[]=['path'=>$path,'class'=>$className,'method'=>$name,'capability'=>$capability,'first_sql_line'=>$effect->getStartLine(),'guard_before_statement_line'=>$stmt->getStartLine()];break;
   }
  }
 }
 usort($edits,fn($a,$b)=>$b['start']<=>$a['start']);foreach($edits as$edit)$bytes=substr($bytes,0,$edit['start']).$edit['text'].substr($bytes,$edit['end']);if($edits)file_put_contents($path,$bytes);
}}
file_put_contents($evidence.'owner-capabilities-proposal.json',json_encode($caps,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n");file_put_contents($evidence.'sql-boundaries.json',json_encode($results,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n");echo count($results)." exact SQL method boundaries admitted\n";
