<?php
declare(strict_types=1);
final class CDADenied extends RuntimeException {}
final class CDALocalDefault {public function __construct(public string|false|null $value=null){}}
final class CDAHelperValue {}
final class CDALocalHelper {public function __construct(public CDAHelperValue $helper){}}
final class CDALedgerApplication extends Illuminate\Foundation\Application {
    private array $recipes; private array $registered=[];private array $frames=[];private ?string $scope=null;private string $phase='';private int $sequence=0;
    public static int $effects=0;
    public function __construct(string $root,array $scan,private readonly string $role){
        $fresh=cdaScan($root,array_keys($scan['files']));if($scan!==$fresh)throw new CDADenied('stale immutable audit');
        if(!in_array($role,['console','http','worker','scheduler','realtime'],true))throw new CDADenied('role');$this->recipes=$scan['registrations'];
        parent::__construct($root);
        $this->scope=self::class;$this->phase='fixture';try{$this->installFixtures();}finally{$this->scope=null;$this->phase='';}
    }
    protected function registerBaseBindings(){ $this->scope=Illuminate\Foundation\Application::class;$this->phase='base';try{parent::registerBaseBindings();}finally{$this->scope=null;$this->phase='';} }
    public function register($provider,$force=false){$class=is_string($provider)?$provider:$provider::class;
        if(!in_array($class,[Illuminate\Events\EventServiceProvider::class,Illuminate\Log\LogServiceProvider::class,Illuminate\Log\Context\ContextServiceProvider::class,Illuminate\Routing\RoutingServiceProvider::class],true))throw new CDADenied('exact provider');
        $old=[$this->scope,$this->phase];$this->scope=$class;$this->phase='register';try{return parent::register($provider,$force);}finally{[$this->scope,$this->phase]=$old;}}
    protected function registerLaravelCloudServices(){}
    public function runningInConsole(){return false;} // Bounded constructor probe avoids environment reads/hydration hook.
    private function installFixtures():void {
        $this->bind('cda.inner',function(){++self::$effects;return 'inner';});
        $this->bind('cda.outer',function($app){++self::$effects;return $app->make('cda.inner');});
        $this->bind('cda.throw',function(){++self::$effects;throw new RuntimeException('fixture failure');});
        $this->bind('cda.reuse',function($app){++self::$effects;return $app->build($app->getBindings()['cda.reuse']['concrete']);});
        $this->bind('cda.cross',function($app){++self::$effects;return $app->build($app->getBindings()['cda.inner']['concrete']);});
        $this->singleton('cda.shared',function(){++self::$effects;return new stdClass;});
    }
    public function bind($abstract,$concrete=null,$shared=false){
        if($this->scope===null||$this->phase===''||!is_string($abstract))throw new CDADenied('unscoped registration');
        $trace=debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS);$recipe=null;
        foreach($this->recipes as $r){if($r['abstract']!==$abstract)continue;
            $declared=$this->scope===self::class?'fixture':($this->scope===Illuminate\Foundation\Application::class?'base':'register');
            if($this->phase!==$declared)continue;
            $found=false;foreach($trace as $f){if(($f['class']??'').'::'.($f['function']??'')===$r['enclosing_symbol'])$found=true;}
            if($found){if($recipe!==null)throw new CDADenied('ambiguous registration');$recipe=$r;}
        }
        if($recipe!==null && (bool)$shared!==in_array($recipe['api'],['singleton','scoped'],true))throw new CDADenied('lifetime');
        if($recipe===null||isset($this->registered[$abstract]))throw new CDADenied('missing or duplicate recipe');
        if($recipe['concrete_kind']==='closure'){
            if(!$concrete instanceof Closure)throw new CDADenied('closure recipe substitution');$ref=new ReflectionFunction($concrete);$w=$recipe['closure_witness'];
            // Corroborates the private phase + exact AST bytes + original object. It does not mint authority by itself.
            if(!str_ends_with($ref->getFileName(),'/'.$recipe['path'])||$ref->getStartLine()!==$w['start_line']||$ref->getEndLine()!==$w['end_line'])throw new CDADenied('closure witness');
        }else{if(($concrete??$abstract)!==$recipe['concrete'])throw new CDADenied('class recipe');$concrete=parent::getClosure($abstract,$concrete??$abstract);}
        $this->registered[$abstract]=['closure'=>$concrete,'shared'=>(bool)$shared,'recipe'=>$recipe,'role'=>$this->role];
        parent::bind($abstract,$concrete,$shared);
    }
    private function guard():void {
        if(count($this->bindings)!==count($this->registered))throw new CDADenied('binding inventory');
        foreach($this->registered as $key=>$r){if(($this->bindings[$key]['concrete']??null)!==$r['closure']||($this->bindings[$key]['shared']??null)!==$r['shared']||$r['role']!==$this->role)throw new CDADenied('binding substitution');}
    }
    protected function resolve($abstract,$parameters=[],$raiseEvents=true){
        $this->guard();$canonical=$this->getAlias($abstract);$record=$this->registered[$canonical]??null;
        $depth=count($this->frames);$with=count($this->with);$build=count($this->buildStack);
        $this->frames[]=['sequence'=>++$this->sequence,'key'=>$canonical,'closure'=>$record['closure']??null,'used'=>false];
        try{return parent::resolve($abstract,$parameters,$raiseEvents);}finally{$this->frames=array_slice($this->frames,0,$depth);$this->with=array_slice($this->with,0,$with);$this->buildStack=array_slice($this->buildStack,0,$build);}
    }
    public function build($concrete){$this->guard();
        if($concrete instanceof Closure){$i=array_key_last($this->frames);$f=$i===null?null:$this->frames[$i];$caller=debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS,2)[1]??[];
            if($f===null||$f['used']||$f['closure']!==$concrete||($caller['function']??'')!=='resolve'||($caller['class']??'')!==Illuminate\Container\Container::class)throw new CDADenied('no private single-use permit');
            $this->frames[$i]['used']=true;
        }return parent::build($concrete);
    }
    public function depths():array{return[count($this->frames),count($this->with),count($this->buildStack)];}
    public function fixtureTamper(string $key,Closure $closure):void{$this->bindings[$key]['concrete']=$closure;} // Deliberately adversarial fixture hook; never product API.
}
