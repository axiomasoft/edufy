<?php
declare(strict_types=1);
$root = getcwd();
spl_autoload_register(static function (string $class) use ($root): void {
    if (str_starts_with($class, 'PhpParser\\')) {
        $path=$root.'/vendor/nikic/php-parser/lib/PhpParser/'.str_replace('\\','/',substr($class,10)).'.php';
        if(is_file($path))require $path;
    }
});
$parser=(new PhpParser\ParserFactory)->createForNewestSupportedVersion();
$profiles=json_decode(file_get_contents($root.'/architecture/manifests/profiles.json'),true,flags:JSON_THROW_ON_ERROR)['profiles'];
$exports=[];
foreach(['contracts','kernel'] as $manifest){
 $data=json_decode(file_get_contents($root.'/architecture/manifests/'.$manifest.'.json'),true,flags:JSON_THROW_ON_ERROR);
 $walk=function($item)use(&$walk,&$exports){if(!is_array($item))return;foreach($item as $k=>$v){if(is_string($v)&&in_array($k,['fqn','class','symbol']))$exports[$v]=true;if(is_array($v))$walk($v);}};$walk($data);
}
$output=[];
foreach($profiles as $profile){
 $files=[];
 foreach($profile['modules'] as $module){
  $iterator=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/Modules/'.$module,FilesystemIterator::SKIP_DOTS));
  foreach($iterator as $file){$path=substr($file->getPathname(),strlen($root)+1);if(!str_ends_with($path,'.php')||str_contains($path,'/tests/'))continue;
   $bytes=file_get_contents($file->getPathname());$nodes=$parser->parse($bytes);
   $traverser=new PhpParser\NodeTraverser;$traverser->addVisitor(new PhpParser\NodeVisitor\NameResolver);$nodes=$traverser->traverse($nodes);
   $refs=[];$methods=[];$declarations=[];
   $visitor=new class($refs,$methods,$declarations)extends PhpParser\NodeVisitorAbstract{
    public array $refs=[];public array $methods=[];public array $declarations=[];private array $classes=[];private array $stack=[];
    public function __construct(&$r,&$m,&$d){$this->refs=&$r;$this->methods=&$m;$this->declarations=&$d;}
    public function enterNode(PhpParser\Node $node){
     if($node instanceof PhpParser\Node\Stmt\ClassLike){$name=(string)($node->namespacedName??$node->name??'<anonymous>');$this->classes[]=$name;$this->declarations[]=$name;}
     if($node instanceof PhpParser\Node\Stmt\ClassMethod){$this->stack[]=['class'=>end($this->classes),'method'=>(string)$node->name,'line'=>$node->getStartLine(),'span'=>[$node->getStartFilePos(),$node->getEndFilePos()+1],'references'=>[]];}
     if($node instanceof PhpParser\Node\Name\FullyQualified){$name=(string)$node;$ref=['target'=>$name,'line'=>$node->getStartLine(),'span'=>[$node->getStartFilePos(),$node->getEndFilePos()+1]];$this->refs[]=$ref;if($this->stack)$this->stack[count($this->stack)-1]['references'][]=$ref;}
    }
    public function leaveNode(PhpParser\Node $node){if($node instanceof PhpParser\Node\Stmt\ClassMethod)$this->methods[]=array_pop($this->stack);if($node instanceof PhpParser\Node\Stmt\ClassLike)array_pop($this->classes);}
   };
   $traverser=new PhpParser\NodeTraverser;$traverser->addVisitor($visitor);$traverser->traverse($nodes);
   $foreign=[];foreach($refs as $ref){$namespace=explode('\\',$ref['target'])[0];if(is_dir($root.'/Modules/'.$namespace)&&!in_array($namespace,$profile['modules'],true)&&!isset($exports[$ref['target']]))$foreign[]=$ref;}
   $files[]=['path'=>$path,'sha256'=>hash('sha256',$bytes),'declarations'=>$declarations,'foreign_references'=>$foreign,'methods'=>$methods];
  }
 }
 $output[$profile['id']]=['modules'=>$profile['modules'],'processes'=>$profile['process_roles'],'files'=>$files,'composition_record_count'=>count(json_decode(file_get_contents($root.'/architecture/composition/'.$profile['id'].'.json'),true)['records'])];
}
echo json_encode($output,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n";
