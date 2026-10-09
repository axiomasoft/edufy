<?php
declare(strict_types=1);
$base=dirname(__DIR__,5).'/storage/hybrid/contextual-di-runtime-correctness-recheck/fixture';
$loader=require $base.'/vendor/autoload.php';$loader->addClassMap(require $base.'/vendor/composer/autoload_classmap.php');
$recipes=json_decode(file_get_contents($base.'/architecture/composition/runtime-di-bindings.json'),true,flags:JSON_THROW_ON_ERROR)['recipes'];
$audit=json_decode(file_get_contents($base.'/runtime/di-admission.json'),true,flags:JSON_THROW_ON_ERROR);
$parser=(new PhpParser\ParserFactory)->createForNewestSupportedVersion();$finder=new PhpParser\NodeFinder;$checks=[];
$check=static function(bool $ok,string $id)use(&$checks):void{if(!$ok){throw new LogicException($id);}$checks[]=$id;};
foreach(array_filter($recipes,static fn($r)=>str_starts_with($r['id'],'di.base.recipe.')) as $recipe) {
 $path=$recipe['source']['path'];$bytes=file_get_contents($base.'/'.$path);$check(hash('sha256',$bytes)===$recipe['source']['sha256'],'hash.'.$recipe['id']);
 $t=new PhpParser\NodeTraverser;$t->addVisitor(new PhpParser\NodeVisitor\NameResolver);$tree=$t->traverse($parser->parse($bytes));
 [$class,$method]=explode('::',$recipe['enclosing_symbol']);$decl=$finder->findFirst($tree,static fn($n)=>$n instanceof PhpParser\Node\Stmt\Class_ && (string)$n->namespacedName===$class);
 $declMethod=$decl?->getMethod($method);$check($declMethod!==null,'enclosing.'.$recipe['id']);
 $node=$finder->findFirst($declMethod->stmts,static fn($n)=>$n instanceof PhpParser\Node\Expr\MethodCall && [$n->getStartFilePos(),$n->getEndFilePos()+1]===$recipe['call_span']);
 $check($node!==null && $node->name instanceof PhpParser\Node\Identifier && $node->name->name===$recipe['api'],'callspan.'.$recipe['id']);
 $check($node->args[0]->value instanceof PhpParser\Node\Scalar\String_ ? $node->args[0]->value->value===$recipe['abstract'] : ($node->args[0]->value instanceof PhpParser\Node\Expr\ClassConstFetch && (string)$node->args[0]->value->class===$recipe['abstract']),'abstract.'.$recipe['id']);
 if($recipe['concrete_kind']==='closure') {
  $c=$node->args[1]->value;$w=$recipe['closure_witness'];$check($c instanceof PhpParser\Node\Expr\Closure || $c instanceof PhpParser\Node\Expr\ArrowFunction,'closurekind.'.$recipe['id']);
  $check([$c->getStartFilePos(),$c->getEndFilePos()+1]===$w['byte_span'] && $c->getStartLine()===$w['start_line'] && $c->getEndLine()===$w['end_line'],'closurebytes.'.$recipe['id']);
  $params=array_map(static fn($p,$i)=>['name'=>$p->var->name,'ordinal'=>$i,'variadic'=>$p->variadic,'by_reference'=>$p->byRef],$c->params,array_keys($c->params));
  $check($params===$w['parameters'],'closureparams.'.$recipe['id']);
 }
}
$bridge=$audit['guard_bridges']['resolve_build']['callee'];$bytes=file_get_contents($base.'/'.$bridge['path']);
$check(substr($bytes,$bridge['byte_span'][0],$bridge['byte_span'][1]-$bridge['byte_span'][0])==='$this->build($concrete)','exact.parent.oneshot.bytes');
$tree=$parser->parse($bytes);$method=$finder->findFirst($tree,static fn($n)=>$n instanceof PhpParser\Node\Stmt\ClassMethod && $n->name->name==='resolve');
$check($method->getStartFilePos()<$bridge['byte_span'][0] && $method->getEndFilePos()>$bridge['byte_span'][1],'exact.parent.resolve.enclosing');
$metadata=['Illuminate\\Database\\Eloquent\\Attributes\\Table'=>['vendor/laravel/framework/src/Illuminate/Database/Eloquent/Attributes/Table.php','8c413956cc7d3affc6d131078fb186b9372fd6aaea75f9b848be41b395ac911d'],'Platform\\Contracts\\PersonalData'=>['packages/kernel/src/Platform/Contracts/PersonalData.php','51ad7c4201d7a543127d62877e0c5bc1802a695804199bea67344be9b44b045e']];
foreach($metadata as $class=>[$path,$hash]) {
 $check(hash_file('sha256',$base.'/'.$path)===$hash,'metadata.hash.'.$class);$r=new ReflectionClass($class);$attrs=$r->getAttributes();
 $check($r->getFileName()===$base.'/'.$path && count($attrs)===1 && $attrs[0]->getName()==='Attribute' && $attrs[0]->getArguments()===[Attribute::TARGET_CLASS],'metadata.actual.class_target.'.$class);
 $check($r->getParentClass()===false && $r->getInterfaceNames()===[] && $r->getTraitNames()===[] && array_column(array_map(static fn($m)=>['name'=>$m->getName()],$r->getMethods()),'name')===['__construct'],'metadata.constructor_only.'.$class);
}
echo json_encode(['php'=>PHP_VERSION,'count'=>count($checks),'checks'=>$checks,'fixture_only'=>true,'metadata'=>$metadata],JSON_THROW_ON_ERROR).PHP_EOL;
