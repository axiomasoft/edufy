<?php
declare(strict_types=1);
$root=getcwd();spl_autoload_register(static function(string $class)use($root){if(str_starts_with($class,'PhpParser\\')){$p=$root.'/vendor/nikic/php-parser/lib/PhpParser/'.str_replace('\\','/',substr($class,10)).'.php';if(is_file($p))require$p;}});
$parser=(new PhpParser\ParserFactory)->createForNewestSupportedVersion();$finder=new PhpParser\NodeFinder;$pretty=new PhpParser\PrettyPrinter\Standard;
$profiles=json_decode(file_get_contents('architecture/manifests/profiles.json'),true)['profiles'];$output=[];
foreach($profiles as $profile){if(!in_array($profile['id'],['content','community','moderation','commerce','ai','notifications','platform'],true))continue;
 foreach($profile['modules'] as $module){
  $iterator=new RecursiveIteratorIterator(new RecursiveDirectoryIterator('Modules/'.$module.'/src',FilesystemIterator::SKIP_DOTS));
  foreach($iterator as $f){if(!$f->isFile()||!str_ends_with($f->getPathname(),'.php'))continue;
   $path=$f->getPathname();$bytes=file_get_contents($path);$nodes=$parser->parse($bytes);$tr=new PhpParser\NodeTraverser;$tr->addVisitor(new PhpParser\NodeVisitor\NameResolver);$nodes=$tr->traverse($nodes);
   foreach($finder->find($nodes,fn($n)=>$n instanceof PhpParser\Node\Expr\MethodCall||$n instanceof PhpParser\Node\Expr\StaticCall)as$call){
    if(!$call->name instanceof PhpParser\Node\Identifier)continue;$name=(string)$call->name;
    if(!in_array($name,['bind','singleton','scoped','instance','extend','beforeResolving','mergeConfigFrom','commands','command','loadMigrationsFrom','loadRoutesFrom','listen','aliasMiddleware','morphMap','register','registerErasure','registerCreation','registerStatusWriteBypass','saved','deleted','registerVideo','registerTts'],true))continue;
    $args=[];foreach($call->args as$i=>$arg){if(!$arg instanceof PhpParser\Node\Arg)continue;$value=$arg->value;$key=$arg->name?(string)$arg->name:(string)$i;
     $literal=$value instanceof PhpParser\Node\Scalar\String_?$value->value:($value instanceof PhpParser\Node\Expr\ClassConstFetch&&(string)$value->name==='class'?(string)$value->class:null);
     $args[$key]=['expression'=>$pretty->prettyPrintExpr($value),'literal'=>$literal,'line'=>$value->getStartLine(),'kind'=>$value->getType()];
     if($value instanceof PhpParser\Node\Expr\Array_){$items=[];foreach($value->items as$item){if(!$item)continue;$v=$item->value;$items[]=['key'=>$item->key instanceof PhpParser\Node\Scalar\String_?$item->key->value:null,'literal'=>$v instanceof PhpParser\Node\Scalar\String_?$v->value:($v instanceof PhpParser\Node\Expr\ClassConstFetch&&(string)$v->name==='class'?(string)$v->class:null),'expression'=>$pretty->prettyPrintExpr($v)];}$args[$key]['items']=$items;}
    }
    $output[$profile['id']][]=['path'=>$path,'sha256'=>hash('sha256',$bytes),'line'=>$call->getStartLine(),'method'=>$name,'receiver'=>($call instanceof PhpParser\Node\Expr\MethodCall?$pretty->prettyPrintExpr($call->var):(string)$call->class),'args'=>$args,'expression'=>$pretty->prettyPrintExpr($call)];
   }
  }
 }
}
echo json_encode($output,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)."\n";
