<?php
declare(strict_types=1);
// Independently authored bounded mechanisms, never production admission authority.
$root=dirname(__DIR__,5);require $root.'/vendor/autoload.php';
final class RecheckDenied extends RuntimeException {}
final class RecheckLocal {public function __construct(public string|false|null $value=null){}}
final class RecheckEarly {public function __construct(#[RecheckUnknownEarly] public ?string $value=null){}}
final class RecheckStatic {public function execute(#[RecheckUnknownStatic] ?string $value=null){return $value;}}
final class RecheckScope {
    private array $stack=[];
    public function __construct(private readonly object $writer){}
    public function run(object $writer,string $provider,string $phase,callable $callback):mixed {
        if($writer!==$this->writer)throw new RecheckDenied('writer identity');
        $this->stack[]=[$provider,$phase];try{return $callback();}finally{array_pop($this->stack);}
    }
    public function current():?array{return $this->stack===[]?null:end($this->stack);}
}
final class RecheckContainer extends Illuminate\Container\Container {
    private array $ledger=[];private array $frames=[];private bool $install=false;
    public static int $effects=0;
    public function __construct(){
        $this->install=true;try{
            (new Illuminate\Events\EventServiceProvider($this))->register();
            $this->bind('inner',function(){++self::$effects;return 'inner';});
            $this->bind('outer',function($app){++self::$effects;return $app->make('inner');});
            $this->bind('self',function($app){++self::$effects;return $app->build($app->getBindings()['self']['concrete']);});
            $this->bind('cross',function($app){++self::$effects;return $app->build($app->getBindings()['inner']['concrete']);});
            $this->bind('throwing',function(){++self::$effects;throw new LogicException('factory');});
        }finally{$this->install=false;}
    }
    public function bind($abstract,$concrete=null,$shared=false){
        if(!$this->install||!$concrete instanceof Closure||isset($this->ledger[$abstract]))throw new RecheckDenied('closed registration');
        $this->ledger[$abstract]=[$concrete,(bool)$shared];parent::bind($abstract,$concrete,$shared);
    }
    private function tables():void {
        if(count($this->bindings)!==count($this->ledger))throw new RecheckDenied('table inventory');
        foreach($this->ledger as $k=>[$c,$s])if(($this->bindings[$k]['concrete']??null)!==$c||($this->bindings[$k]['shared']??null)!==$s)throw new RecheckDenied('strict original identity');
    }
    protected function resolve($abstract,$parameters=[],$raiseEvents=true){
        $this->tables();$key=$this->getAlias($abstract);$depth=count($this->frames);$with=count($this->with);$build=count($this->buildStack);
        $this->frames[]=['closure'=>$this->ledger[$key][0]??null,'consumed'=>false];
        try{return parent::resolve($abstract,$parameters,$raiseEvents);}finally{$this->frames=array_slice($this->frames,0,$depth);$this->with=array_slice($this->with,0,$with);$this->buildStack=array_slice($this->buildStack,0,$build);}
    }
    public function build($concrete){
        $this->tables();
        if($concrete instanceof Closure){$i=array_key_last($this->frames);$f=$i===null?null:$this->frames[$i];$caller=debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS,2)[1]??[];
            if($f===null||$f['consumed']||$f['closure']!==$concrete||($caller['class']??null)!==Illuminate\Container\Container::class||($caller['function']??null)!=='resolve')throw new RecheckDenied('private single use and parent relation');
            $this->frames[$i]['consumed']=true;
        }else{foreach((new ReflectionClass($concrete))->getConstructor()?->getParameters()??[] as $p)if($p->getAttributes()!==[])throw new RecheckDenied('indexed unknown attribute before autoload');}
        return parent::build($concrete);
    }
    public function resolveFromAttribute(ReflectionAttribute $attribute,ReflectionParameter $parameter){throw new RecheckDenied('late virtual guard');}
    public function tamper(Closure $c):void{$this->bindings['events']['concrete']=$c;}
    public function depths():array{return [count($this->frames),count($this->with),count($this->buildStack)];}
}
$rows=[];
function check(string $id,callable $run):void {global $rows;if($run()!==true)throw new LogicException($id);$rows[]=$id;}
function denied(callable $run):bool {try{$run();}catch(RecheckDenied){return true;}return false;}
$a=new RecheckContainer;
check('real_events_factory',fn()=>$a->make('events') instanceof Illuminate\Events\Dispatcher);
check('shared_alias_identity',function()use($a){$a->alias('events','event-alias');return $a->make('event-alias')===$a->make('events');});
check('direct_original_denied',fn()=>denied(fn()=>$a->build($a->getBindings()['events']['concrete'])));
check('unknown_registration_denied',fn()=>denied(fn()=>$a->bind('unknown',function(){++RecheckContainer::$effects;})));
check('before_resolving_cannot_spend_frame',function()use($a){$before=RecheckContainer::$effects;$a->beforeResolving('inner',function()use($a){if(!denied(fn()=>$a->build($a->getBindings()['inner']['concrete'])))throw new LogicException('stolen');});return $a->make('inner')==='inner'&&RecheckContainer::$effects===$before+1;});
check('nested_separate_frame',fn()=>$a->make('outer')==='inner'&&$a->depths()===[0,0,0]);
check('self_claim_consumed',fn()=>denied(fn()=>$a->make('self')));
check('cross_claim_denied',fn()=>denied(fn()=>$a->make('cross')));
check('exception_cleanup',function()use($a){try{$a->make('throwing',['unused'=>1]);}catch(LogicException $e){if($e->getMessage()!=='factory')throw $e;}return $a->depths()===[0,0,0]&&$a->make('inner')==='inner';});
check('default_preserved',fn()=>$a->build(RecheckLocal::class)->value===null);
check('named_preserved',fn()=>$a->makeWith(RecheckLocal::class,['value'=>'named'])->value==='named');
check('controlled_parent_call',fn()=>$a->call(fn(string|false|null $value=null)=>$value??'local')==='local');
$autoload=[];spl_autoload_register(function($class)use(&$autoload){if($class==='RecheckUnknownEarly'||$class==='RecheckUnknownStatic'){$autoload[]=$class;eval('#[Attribute] class '.$class.' implements \\Illuminate\\Contracts\\Container\\ContextualAttribute {}');}});
check('early_attribute_no_autoload',function()use($a,&$autoload){return denied(fn()=>$a->build(RecheckEarly::class))&&$autoload===[];});
check('raw_static_autoload_precedes_virtual_guard',function()use($a,&$autoload){return denied(fn()=>Illuminate\Container\BoundMethod::call($a,[new RecheckStatic,'execute']))&&$autoload===['RecheckUnknownStatic'];});
$a->tamper(function(){++RecheckContainer::$effects;});$before=RecheckContainer::$effects;
check('substitution_before_effects',fn()=>denied(fn()=>$a->make('events'))&&RecheckContainer::$effects===$before);
$key=new stdClass;$scope=new RecheckScope($key);
check('public_scope_wrong_key_denied',fn()=>denied(fn()=>$scope->run(new stdClass,'forged','register',fn()=>null))&&$scope->current()===null);
check('scope_phase_and_finally',function()use($scope,$key){try{$scope->run($key,'fixture','register',function()use($scope){if($scope->current()!==['fixture','register'])throw new LogicException('phase');throw new LogicException('expected');});}catch(LogicException $e){if($e->getMessage()!=='expected')throw $e;}return $scope->current()===null;});
// Fresh independent AST traversal checks all 18 recorded sites and members; source fixtures never execute.
$author=$root.'/plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/contextual-di-admission-correction';
$recipes=json_decode(file_get_contents($author.'/finite-existing-recipes.json'),true,512,JSON_THROW_ON_ERROR)['recipes'];$members=[];$registrations=[];
foreach(array_unique(array_column(array_column($recipes,'source'),'path')) as $path){$bytes=file_get_contents($root.'/'.$path);$nodes=(new PhpParser\ParserFactory)->createForNewestSupportedVersion()->parse($bytes);$t=new PhpParser\NodeTraverser;$t->addVisitor(new PhpParser\NodeVisitor\NameResolver);$nodes=$t->traverse($nodes);
    $walk=function($n)use(&$walk,&$registrations,$path){if(!$n instanceof PhpParser\Node)return;if($n instanceof PhpParser\Node\Expr\MethodCall&&$n->name instanceof PhpParser\Node\Identifier&&in_array((string)$n->name,['bind','singleton','scoped'],true))$registrations[$path.':'.$n->getStartFilePos().':'.($n->getEndFilePos()+1)]=(string)$n->name;foreach($n->getSubNodeNames() as $k){$v=$n->$k;if(is_array($v))foreach($v as $c)$walk($c);else $walk($v);}};foreach($nodes as $n)$walk($n);
}
check('all18_recipe_AST_calls',function()use($recipes,$registrations){if(count($recipes)!==18)return false;foreach($recipes as $r)if(($registrations[$r['source']['path'].':'.implode(':',$r['call_span'])]??null)!==$r['api'])return false;return true;});
$fixture='<?php namespace Independent; use Illuminate\\Container\\BoundMethod as Alias; function raw($app,$callback,$class,$member){Alias::call($app,$callback);Alias::getCallReflector($callback);$class::call();Alias::$member();}';
$nodes=(new PhpParser\ParserFactory)->createForNewestSupportedVersion()->parse($fixture);$t=new PhpParser\NodeTraverser;$t->addVisitor(new PhpParser\NodeVisitor\NameResolver);$nodes=$t->traverse($nodes);
$walk=function($n)use(&$walk,&$members){if(!$n instanceof PhpParser\Node)return;if($n instanceof PhpParser\Node\Expr\StaticCall)$members[]=[$n->class instanceof PhpParser\Node\Name?(string)$n->class:null,$n->name instanceof PhpParser\Node\Identifier?(string)$n->name:null];foreach($n->getSubNodeNames()as $k){$v=$n->$k;if(is_array($v))foreach($v as $c)$walk($c);else $walk($v);}};foreach($nodes as $n)$walk($n);
check('imported_member_distinction',fn()=>$members[0]===['Illuminate\\Container\\BoundMethod','call']&&$members[1]===['Illuminate\\Container\\BoundMethod','getCallReflector']);
check('dynamic_class_and_member_unresolved',fn()=>$members[2]===[null,'call']&&$members[3]===['Illuminate\\Container\\BoundMethod',null]);
echo json_encode(['php'=>PHP_VERSION,'case_count'=>count($rows),'cases'=>$rows,'recipe_count'=>count($recipes),'members'=>$members,'native_boot'=>false,'product_implementation'=>false,'imports_author_prototype'=>false],JSON_THROW_ON_ERROR).PHP_EOL;
