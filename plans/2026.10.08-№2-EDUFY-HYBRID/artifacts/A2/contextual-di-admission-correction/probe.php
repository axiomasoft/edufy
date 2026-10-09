<?php
declare(strict_types=1);
$root=dirname(__DIR__,5);require $root.'/vendor/autoload.php';require __DIR__.'/ast.php';require __DIR__.'/ledger.php';require __DIR__.'/source-verifier.php';
$prefix='vendor/laravel/framework/src/Illuminate/';$relative=substr(__DIR__,strlen($root)+1);
$paths=[$prefix.'Foundation/Application.php',$prefix.'Container/Container.php',$prefix.'Events/EventServiceProvider.php',$prefix.'Log/LogServiceProvider.php',$prefix.'Log/Context/ContextServiceProvider.php',$prefix.'Routing/RoutingServiceProvider.php','app/Runtime/RuntimeApplication.php',$relative.'/ledger.php',$relative.'/source-fixture.php'];
$scan=cdaScan($root,$paths);$rows=[];
function ok(string $id,callable $test){global$rows;$before=CDALedgerApplication::$effects;$value=$test();$rows[]=['id'=>$id,'result'=>$value,'fixture_factory_effects'=>CDALedgerApplication::$effects-$before];}
function deny(callable $test):string{try{$test();}catch(CDADenied$e){return$e->getMessage();}throw new LogicException('expected denial');}
foreach(['console','http','worker','scheduler','realtime'] as $role){$a=new CDALedgerApplication($root,$scan,$role);
    ok($role.'.real_events',function()use($a){$o=$a->make('events');if(!$o instanceof Illuminate\Events\Dispatcher)throw new LogicException('events');return$o::class;});
    ok($role.'.real_log',function()use($a){$o=$a->make('log');if(!$o instanceof Illuminate\Log\LogManager)throw new LogicException('log');return$o::class;});
    ok($role.'.real_scoped_class',function()use($a){$o=$a->make(Illuminate\Log\Context\Repository::class);if(!$o instanceof Illuminate\Log\Context\Repository)throw new LogicException('context');return$o::class;});
    ok($role.'.real_base_manifest',function()use($a){$o=$a->make(Illuminate\Foundation\PackageManifest::class);if(!$o instanceof Illuminate\Foundation\PackageManifest)throw new LogicException('manifest');return$o::class;});
    ok($role.'.nested',function()use($a){if($a->make('cda.outer')!=='inner'||$a->depths()!==[0,0,0])throw new LogicException('nested');return'nested separate permits';});
    ok($role.'.shared_alias',function()use($a){$a->alias('cda.shared','cda.alias');$o=$a->make('cda.alias');if($o!==$a->make('cda.shared'))throw new LogicException('shared');return'identity';});
    ok($role.'.direct_original_closure',fn()=>deny(fn()=>$a->build($a->getBindings()['events']['concrete'])));
    ok($role.'.unknown_factory',fn()=>deny(fn()=>$a->bind('unknown',function(){++CDALedgerApplication::$effects;})));
    ok($role.'.duplicate_existing',fn()=>deny(fn()=>$a->singleton('events',function(){++CDALedgerApplication::$effects;})));
    ok($role.'.recursive_reuse',fn()=>deny(fn()=>$a->make('cda.reuse')));
    ok($role.'.cross_permit',fn()=>deny(fn()=>$a->make('cda.cross')));
    ok($role.'.exception_cleanup',function()use($a){try{$a->make('cda.throw');}catch(RuntimeException$e){if($e->getMessage()!=='fixture failure')throw$e;}if($a->depths()!==[0,0,0])throw new LogicException('cleanup');if($a->make('cda.inner')!=='inner')throw new LogicException('next');return'finally restored';});
    ok($role.'.local_default_named_helper',function()use($a){if($a->build(CDALocalDefault::class)->value!==null||$a->makeWith(CDALocalDefault::class,['value'=>'named'])->value!=='named'||!$a->build(CDALocalHelper::class)->helper instanceof CDAHelperValue)throw new LogicException('local');return'default/named/helper';});
    ok($role.'.controlled_bridge',function()use($a){if($a->call(function(string|false|null$value=null){return$value??'local';})!=='local')throw new LogicException('bridge');return'actual inherited Container::call';});
    ok($role.'.substitution',function()use($a){$a->fixtureTamper('events',function(){++CDALedgerApplication::$effects;});return deny(fn()=>$a->make('events'));});
}
$stale=$scan;$stale['files'][$paths[2]]=str_repeat('0',64);ok('stale_audit',fn()=>deny(fn()=>new CDALedgerApplication($root,$stale,'console')));
$missing=$scan;$missing['registrations']=array_values(array_filter($missing['registrations'],fn($r)=>$r['abstract']!=='events'));ok('missing_recipe',fn()=>deny(fn()=>new CDALedgerApplication($root,$missing,'console')));
$duplicate=$scan;$duplicate['registrations'][]=$duplicate['registrations'][0];ok('duplicate_recipe',fn()=>deny(fn()=>new CDALedgerApplication($root,$duplicate,'console')));
ok('unknown_role',fn()=>deny(fn()=>new CDALedgerApplication($root,$scan,'forged')));
$providers=[Illuminate\Events\EventServiceProvider::class,Illuminate\Log\LogServiceProvider::class,Illuminate\Log\Context\ContextServiceProvider::class,Illuminate\Routing\RoutingServiceProvider::class];
$app=new App\Runtime\RuntimeApplication($root,new App\Runtime\RuntimeSelection(['runtime'=>'notifications','process'=>'console','context'=>'build','revision'=>'correction-fixture','storage_root'=>$root.'/storage/hybrid/contextual-di-admission-correction/probes','composition'=>['profiles'=>['notifications'=>['modules'=>[],'processes'=>['console'=>['providers'=>$providers,'records'=>[]]]]],'records'=>[],'capabilities'=>[]]]));
ok('actual_RuntimeApplication_real_events_observation',function()use($app){if(!$app->make('events') instanceof Illuminate\Events\Dispatcher)throw new LogicException('actual');return'current unmodified actual RuntimeApplication';});
ok('forged_provider',function()use($root,$scan){$a=new CDALedgerApplication($root,$scan,'console');return deny(fn()=>$a->register(new class($a) extends Illuminate\Events\EventServiceProvider {}));});
$sourceResult=cdaSourceCases($root,$scan);
echo json_encode(['source_verifier'=>$sourceResult,'php'=>PHP_VERSION,'case_count'=>count($rows),'cases'=>$rows,'scan'=>$scan,'native_boot'=>false,'product_implementation'=>false,'prototype_runningInConsole_override'=>true,'db'=>false,'network'=>false],JSON_THROW_ON_ERROR).PHP_EOL;
