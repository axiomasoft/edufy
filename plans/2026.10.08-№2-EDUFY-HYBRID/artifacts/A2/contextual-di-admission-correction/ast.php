<?php
declare(strict_types=1);
// Bounded offline parser: product/fixture PHP files are parsed, never executed.
function cdaScan(string $root, array $paths): array {
    $parserRoot=$root.'/vendor/nikic/php-parser/lib/PhpParser/';
    spl_autoload_register(static function($class)use($parserRoot){if(str_starts_with($class,'PhpParser\\')){ $file=$parserRoot.str_replace('\\','/',substr($class,10)).'.php';if(is_file($file))require_once$file; }});
    $out=['schema_version'=>1,'files'=>[],'members'=>[],'registrations'=>[],'attributes'=>[]];
    foreach($paths as $path){$bytes=file_get_contents($root.'/'.$path);$sha=hash('sha256',$bytes);$out['files'][$path]=$sha;
        $ast=(new PhpParser\ParserFactory)->createForNewestSupportedVersion()->parse($bytes);
        $t=new PhpParser\NodeTraverser;$t->addVisitor(new PhpParser\NodeVisitor\NameResolver);$ast=$t->traverse($ast);
        $walk=function($node,$class=null,$symbol='<file>')use(&$walk,&$out,$path,$bytes,$sha){
            if(!$node instanceof PhpParser\Node)return;
            if($node instanceof PhpParser\Node\Stmt\ClassLike){$class=isset($node->namespacedName)?(string)$node->namespacedName:null;$symbol=$class??'<anonymous-class>';}
            if($node instanceof PhpParser\Node\Stmt\ClassMethod)$symbol=($class??'<class>').'::'.$node->name;
            if($node instanceof PhpParser\Node\Stmt\Function_)$symbol=(string)($node->namespacedName??$node->name);
            $span=[$node->getStartFilePos(),$node->getEndFilePos()+1];
            $base=['path'=>$path,'sha256'=>$sha,'call_span'=>$span,'enclosing_symbol'=>$symbol];
            if($node instanceof PhpParser\Node\Expr\StaticCall){$out['members'][]=$base+['static_class'=>$node->class instanceof PhpParser\Node\Name?(string)$node->class:null,'member'=>$node->name instanceof PhpParser\Node\Identifier?(string)$node->name:null,'dispatch'=>'static_call'];}
            if($node instanceof PhpParser\Node\Attribute){$out['attributes'][]=$base+['identity'=>(string)$node->name];}
            if($node instanceof PhpParser\Node\Expr\MethodCall && $node->name instanceof PhpParser\Node\Identifier && in_array((string)$node->name,['bind','singleton','scoped'],true)){
                $value=function($n){if($n instanceof PhpParser\Node\Scalar\String_)return$n->value;if($n instanceof PhpParser\Node\Expr\ClassConstFetch && $n->class instanceof PhpParser\Node\Name && strtolower((string)$n->name)==='class')return(string)$n->class;return null;};
                $abstract=$value($node->args[0]->value??null);$concrete=$node->args[1]->value??null;
                if($abstract!==null){$closure=$concrete instanceof PhpParser\Node\Expr\Closure || $concrete instanceof PhpParser\Node\Expr\ArrowFunction;
                    $w=$closure?['byte_span'=>[$concrete->getStartFilePos(),$concrete->getEndFilePos()+1],'start_line'=>$concrete->getStartLine(),'end_line'=>$concrete->getEndLine(),'ast_sha256'=>hash('sha256',substr($bytes,$concrete->getStartFilePos(),$concrete->getEndFilePos()+1-$concrete->getStartFilePos()))]:null;
                    $out['registrations'][]=$base+['api'=>(string)$node->name,'abstract'=>$abstract,'concrete_kind'=>$closure?'closure':'class','concrete'=>$closure?null:($concrete===null?$abstract:$value($concrete)),'closure_witness'=>$w];
                }
            }
            foreach($node->getSubNodeNames() as $name){$child=$node->$name;if(is_array($child)){foreach($child as $c)$walk($c,$class,$symbol);}else$walk($child,$class,$symbol);}
        };foreach($ast as $node)$walk($node);
    }return$out;
}
