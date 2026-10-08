<?php

declare(strict_types=1);

$repository = dirname(__DIR__, 5);
$stage = $repository.'/storage/hybrid/government-implementation-review/probe-tree';
$role = $argv[1] ?? 'http';
$mutation = $argv[2] ?? '';
$loader = require $stage.'/vendor/autoload.php';
require $stage.'/bootstrap/runtime.php';
$roles = ['http','worker','scheduler','console'];
if (! in_array($role, $roles, true)) throw new LogicException('unknown-role');
$fragment = json_decode(file_get_contents($repository.'/architecture/composition/government.json'),true,flags:JSON_THROW_ON_ERROR);
$records = [];
foreach (['framework','kernel','government'] as $name) {
    $data=json_decode(file_get_contents($repository.'/architecture/composition/'.$name.'.json'),true,flags:JSON_THROW_ON_ERROR);
    $fragment['capabilities']=array_replace($data['capabilities']??[],$fragment['capabilities']);
    foreach ($data['records'] as $r) $records[$r['id']]=$r;
}
if ($mutation==='callback-stale') $records['government.attachment.MinistryStaffVerification']['callbacks']['visibility']['sha256']=str_repeat('0',64);
if ($mutation==='callback-missing') unset($records['government.settings.scope.country']);
if ($mutation==='foreign-panel') $fragment['foreign-panel']='Identity\Infrastructure\Authorization\AdminPanelProvider';
$tree=json_decode(file_get_contents(__DIR__.'/probe-tree-receipt.json'),true,flags:JSON_THROW_ON_ERROR);
$exact=[];
foreach (json_decode(file_get_contents($repository.'/architecture/manifests/kernel.json'),true,flags:JSON_THROW_ON_ERROR)['files'] as $e) $exact[$e['class']]=true;
foreach (json_decode(file_get_contents($repository.'/architecture/manifests/contracts.json'),true,flags:JSON_THROW_ON_ERROR)['contracts'] as $e) if(in_array('government',$e['consumers'],true))$exact[$e['class']]=true;
$foreign=[];
spl_autoload_register(static function(string $class)use(&$foreign,$exact):void{
    if(isset($exact[$class]))return;
    if(preg_match('/^(Identity|Files|SchoolOrg|Contingent|Analytics|Journal|Notifications|Moderation|Social|Messenger|AiCore|Billing|Clubs|ContentStudio|Showcase|Marketplace|Platform)\\\\/',$class)){
        $foreign[]=$class;throw new LogicException('foreign-autoload:'.$class);
    }
},true,true);
$active=array_keys(array_filter($records,static fn(array $r):bool=>in_array($role,$r['processes'],true)&&in_array($r['disposition'],['active','pending_capability'],true)));
$providers=array_values(array_map(static fn(array $r):string=>$r['target'],array_filter($records,static fn(array $r):bool=>$r['kind']==='provider')));
$selection=new App\Runtime\RuntimeSelection(['runtime'=>'government','process'=>$role,'base_path'=>$stage,'storage_root'=>$stage.'/storage','cache_root'=>$stage.'/storage/uncreated-cache','context'=>'serve',
    'composition'=>['records'=>$records,'capabilities'=>$fragment['capabilities'],'profiles'=>['government'=>['modules'=>['Government'],'processes'=>[$role=>['providers'=>$providers,'records'=>$active]]]]],
    'artifact'=>['files'=>$tree['files']]]);
$app=new App\Runtime\RuntimeApplication($stage,$selection);
$app->instance('config',new Illuminate\Config\Repository(['app'=>['env'=>'testing','debug'=>true,'key'=>'probe-key','providers'=>[]],'cache'=>['default'=>'array','stores'=>['array'=>['driver'=>'array']]],'view'=>['paths'=>[],'compiled'=>$stage.'/storage/framework/views'],'database'=>['default'=>'forbidden','connections'=>[]]]));
Illuminate\Support\Facades\Facade::setFacadeApplication($app);
$app['config']->set('az-guard',array_replace(require $stage.'/config/az-guard.php',require $stage.'/Modules/Government/config/az-guard.php'));
$app['config']->set('auth',require $stage.'/config/auth.php');
$app->singleton(Illuminate\Contracts\Console\Kernel::class,App\Runtime\RuntimeConsoleKernel::class);
if(isset($fragment['foreign-panel']))$app['config']->set('az-guard.panels',[$fragment['foreign-panel']]);
$effects=['foreign_dependency'=>0,'db'=>0,'network'=>0,'dispatch'=>0,'factory'=>0,'serialization'=>0,'failure'=>0];
$assertions=0;$cases=[];
$check=static function(bool $ok,string $name)use(&$assertions):void{++$assertions;if(!$ok)throw new RuntimeException('FAIL '.$name);};
$reject=static function(string $name,string $cap,Closure $fn)use(&$cases,$fragment,$check,&$effects):void{
    $before=$effects;
    try{$fn();throw new RuntimeException('did-not-reject:'.$name);}catch(App\Runtime\CapabilityUnavailable $e){
        $entry=$fragment['capabilities'][$cap];
        $check($e->envelope()===['error'=>['code'=>'capability_unavailable','operation'=>$cap,'owner'=>$entry['owner'],'reason'=>$entry['reason']]],'exact-envelope:'.$name);
        $check($effects===$before,'no-effects:'.$name);$cases[$name]=['capability'=>$cap,'outcome'=>$e->envelope()];
    }
};
$registration=[Illuminate\Foundation\Providers\FoundationServiceProvider::class,Illuminate\Bus\BusServiceProvider::class,Illuminate\Auth\AuthServiceProvider::class,Illuminate\Cache\CacheServiceProvider::class,Illuminate\Database\DatabaseServiceProvider::class,Illuminate\Database\MigrationServiceProvider::class,Illuminate\Filesystem\FilesystemServiceProvider::class,Illuminate\View\ViewServiceProvider::class,Illuminate\Translation\TranslationServiceProvider::class,Illuminate\Hashing\HashServiceProvider::class,
    Edufy\Kernel\KernelServiceProvider::class,Government\GovernmentServiceProvider::class,AzGuard\AzGuardServiceProvider::class,AzGuard\Context\AzGuardContextServiceProvider::class];
try{
    foreach($registration as $provider)$app->register($provider);
    $app->boot();
    if($mutation!=='')throw new RuntimeException('mutation-did-not-reject');
}catch(Throwable $e){
    if($mutation==='')throw $e;
    $check(!str_starts_with($e->getMessage(),'mutation-did-not-reject'),'mutation rejects');
    $check($foreign===[],'mutation-before-foreign-autoload');
    if($mutation==='foreign-panel')$check($e->getMessage()==='Foreign Government authorization panel.','specific closed panel rejection');
    echo json_encode(['role'=>$role,'mutation'=>$mutation,'rejection'=>$e->getMessage(),'php'=>PHP_VERSION,'foreign'=>$foreign,'assertions'=>$assertions],JSON_PRETTY_PRINT)."\n";exit;
}
$check($app->getLoadedProviders()[Government\GovernmentServiceProvider::class]??false,'actual Government owner provider invoked');
$check($app->getLoadedProviders()[Government\Authorization\GovPanelProvider::class]??false,'actual nested GovPanel provider invoked');
$check(array_keys($app->make(AzGuard\AzGuardManager::class)->getPanels())===['gov'],'only own Gov panel');
$check($app['config']->get('auth.providers')===[],'no Identity credential ORM');
$check($app['config']->get('auth.defaults.guard')==='principal','Principal guard remains selected');
$check(count($app['router']->getRoutes())===0,'no invented Government product routes');
$check($app->make('db')->getConnections()===[],'zero boot DB connections');
$check($app->resolved(Illuminate\Console\Scheduling\Schedule::class)===($role==='scheduler'),'scheduler role isolation');
$check($app->resolved('migrator')===false,'migrator not eagerly resolved');
if($role==='console'){
    $paths=$app->make('migrator')->paths();$check(in_array($stage.'/Modules/Government/database/migrations',$paths,true),'own console migrations actual');
    $kernel=$app->make(Illuminate\Contracts\Console\Kernel::class);
    (new ReflectionMethod($kernel,'commands'))->invoke($kernel);
    $console=(new ReflectionMethod($kernel,'getArtisan'))->invoke($kernel);
    $console->setAutoExit(false);$console->setCatchExceptions(false);
    $selected=null;
    foreach($app->composition->records('command')as $record)if(str_starts_with($record['id'],'government.command.')&&$record['disposition']==='pending_capability'){$selected=$record;break;}
    $check($selected!==null,'actual declared pending package command selected');
    $command=$console->find($selected['target']);$input=['command'=>$selected['target']];
    foreach($command->getDefinition()->getArguments()as $argument)if($argument->isRequired()&&$argument->getName()!=='command')$input[$argument->getName()]=$argument->isArray()?['probe']:'probe';
    $reject('actual-console-loader:'.$selected['target'],$selected['capability'],fn()=>$console->run(new Symfony\Component\Console\Input\ArrayInput($input),new Symfony\Component\Console\Output\BufferedOutput));
}
$check(Government\Authorization\GovPermissionCatalog::keys()===['gov.schools.dashboard.view','gov.schools.directory.view','gov.stats.view','gov.contingent.view','gov.exports.generate'],'own exact permissions');
$tagged=iterator_to_array($app->tagged('azguard.grant_sources'));
$check(count(array_filter($tagged,static fn($v)=>$v instanceof Government\Authorization\MinistryContextualRoleGrantSource))===1,'actual own grant singleton tag');
$grant=$app->make(Government\Authorization\MinistryContextualRoleGrantSource::class);
$previousContext=$app->make(AzGuard\Context\AuthorizationContextManager::class);
$previousContext->set(new AzGuard\Context\AuthorizationContext('gov','ministry','old'));
$app->forgetScopedInstances();
$freshContext=$app->make(AzGuard\Context\AuthorizationContextManager::class);
$check($freshContext!==$previousContext&&$freshContext->current('gov')===null,'actual authorization scope reset');
$check($grant===$app->make(Government\Authorization\MinistryContextualRoleGrantSource::class),'original grant singleton scope retained');
$check($grant->permissionsFor(new App\Runtime\Auth\PrincipalUser('actor'),'gov')->keys()===[],'singleton uses fresh current context, no old-ministry grant');
$check($app->make(SchoolOrg\Contracts\TerritoryReader::class) instanceof Government\Infrastructure\EloquentTerritoryReader,'exact territory declaration/local reader');
$check($app->make(Government\Contracts\MinistryJurisdiction::class) instanceof Government\Application\Ministry\MinistryJurisdictionEvaluator,'local Government authority');
$jurisdiction=$app->make(Government\Contracts\MinistryJurisdiction::class);
foreach(Government\Contracts\MinistryVisibilityTarget::cases()as $target){
    $expected=match($target){Government\Contracts\MinistryVisibilityTarget::SchoolAdministration=>Government\Contracts\MinistrySeeLevel::Directory,Government\Contracts\MinistryVisibilityTarget::SchoolOrganization=>Government\Contracts\MinistrySeeLevel::Dashboard,default=>Government\Contracts\MinistrySeeLevel::None};
    $check($jurisdiction->seeLevel($target,true)===$expected,'independent own jurisdiction visibility '.$target->name);
    $check($jurisdiction->seeLevel($target,false)===Government\Contracts\MinistrySeeLevel::None,'independent no jurisdiction visibility '.$target->name);
}

// For pending probes an actual query/transport/dispatch attempt is an effect, never fake data.
Illuminate\Database\Eloquent\Model::setConnectionResolver(new class($effects)implements Illuminate\Database\ConnectionResolverInterface{
    private array $counts;public function __construct(array &$counts){$this->counts=&$counts;}
    public function connection($name=null){++$this->counts['db'];throw new LogicException('owner-query-boundary');}
    public function getDefaultConnection(){return 'forbidden';}public function setDefaultConnection($name){throw new LogicException('db-mutation');}
});
foreach(['Identity\\Contracts\\AccountReader','SchoolOrg\\Contracts\\SchoolReader','Platform\\Contracts\\SettingsPort','Platform\\Contracts\\RetentionDays','Platform\\Contracts\\EventBus','Platform\\Contracts\\EventRegistry']as $abstract){
    $app->bind($abstract,static function()use(&$effects){++$effects['foreign_dependency'];throw new LogicException('dependency-construction');});
}
$typedInvocations=0;
$app->beforeResolving(stdClass::class,static function()use(&$typedInvocations):void{++$typedInvocations;throw new LogicException('typed-callback-reached');});
foreach(Government\Infrastructure\Composition\GovernmentOperations::pending()as $target=>$cap){
    $alias='review.alias.'.str_replace('\\','.',$target);
    $app->alias($target,$alias);
    $reject('independent-alias:'.$target,$cap,fn()=>$app->make($alias));
    $reject('make:'.$target,$cap,fn()=>$app->make($target));
    if($target==='Government\\Infrastructure\\Notifications\\RegisterCategories')continue; // Mandatory foreign interface: loader admission only, no export.
    if($target==='Government\\Contracts\\MinistryVettingProcess')continue;
    if($target==='Government\\Infrastructure\\Files\\MinistryVerificationAttachable'){
        $check($app->build($target) instanceof Files\Contracts\AttachableVisibility,'local direct visibility build, execution admitted at method');continue;
    }
    $reject('build:'.$target,$cap,fn()=>$app->build($target));
    $reject('new:'.$target,$cap,fn()=>new $target);
}
// Direct method calls bypass constructor/resolution: their own admission must still precede effects.
$methodPlan=json_decode(file_get_contents(__DIR__.'/pending-method-edits.json'),true,flags:JSON_THROW_ON_ERROR);
foreach($methodPlan as $file=>[$cap,$methods]){
    $bytes=file_get_contents($stage.'/Modules/Government/src/'.$file);
    preg_match('/namespace ([^;]+);/',$bytes,$ns);preg_match('/final (?:readonly )?class (\w+)/',$bytes,$name);
    $class=$ns[1].'\\'.$name[1];$object=(new ReflectionClass($class))->newInstanceWithoutConstructor();
    foreach($methods as $method){
        $args=[];
        foreach((new ReflectionMethod($class,$method))->getParameters()as $param){
            if($param->isDefaultValueAvailable()){$args[]=$param->getDefaultValue();continue;}
            $type=$param->getType();$typeName=$type instanceof ReflectionNamedType?$type->getName():'';
            $args[]=match($typeName){'string'=>'probe','array'=>[],'int'=>1,'bool'=>false,'DateTimeImmutable'=>new DateTimeImmutable,
                'callable'=>static function()use(&$effects){++$effects['factory'];throw new LogicException('callback effect');},
                default=>(new ReflectionClass($typeName))->newInstanceWithoutConstructor()};
        }
        $reject('direct-method:'.$class.'::'.$method,$cap,fn()=>$object->$method(...$args));
    }
}
// Local constructors must also avoid bound foreign collaborators; named factories enforce lazy nulls.
$check($app->make(Government\Domain\Fsm\Guards\MinistryVettingGuard::class) instanceof Government\Domain\Fsm\Guards\MinistryVettingGuard,'actual lazy guard make');
$check($app->build(Government\Domain\Fsm\Guards\MinistryVettingGuard::class) instanceof Government\Domain\Fsm\Guards\MinistryVettingGuard,'actual lazy guard build');
$check($app->make(Government\Domain\Showcase\Services\AggregateSuppressor::class) instanceof Government\Domain\Showcase\Services\AggregateSuppressor,'actual lazy suppressor make');
$check($app->build(Government\Application\Ministry\GovernmentEvents::class) instanceof Government\Application\Ministry\GovernmentEvents,'actual auto event helper build');
$guard=new Government\Domain\Fsm\Guards\MinistryVettingGuard;
$policy=new Government\Domain\Fsm\Policies\MinistryVettingPolicy(tenant:$app->make(Platform\Contracts\TenantContext::class));
$app->instance(Government\Domain\Fsm\Guards\MinistryVettingGuard::class,$guard);
$app->instance(Government\Domain\Fsm\Policies\MinistryVettingPolicy::class,$policy);
$check($app->make(Government\Domain\Fsm\Guards\MinistryVettingGuard::class)===$guard,'local default guard');
$reject('direct-guard-creation','government.vetting.execute',fn()=>$guard->creation([]));
$reject('direct-guard-expiry','government.vetting.guard_expiry',fn()=>$guard->expiry('2027-01-01'));
$reject('direct-policy-creation','government.vetting.execute',fn()=>$policy->creation(null,[]));
$reject('direct-policy-reviewer','government.vetting.execute',fn()=>$policy->reviewer(null,[]));
$tenant=$app->make(Platform\Contracts\TenantContext::class);
$subject=['user_id'=>'actor','request_id'=>'r1','case_id'=>'case1','is_active'=>true,'expires_at'=>today()->subDay()->toDateString(),'basis_kind'=>'employment','basis_reference'=>'order-1','requested_until'=>'2027-10-09','basis_file_id'=>null,'prescreen_completed'=>true];
$payload=$subject+['_expected_request_id'=>'r1','basis_verified'=>true,'basis_verified_offline'=>true,'_closed_at'=>today()->toDateString()];
$registry=$app->make(Platform\Infrastructure\StateMachine\StateMachineRegistry::class);
$callbackCases=[];$local=0;$pending=0;
$tenant->runPlatform(function()use($registry,$subject,$payload,$check,$reject,&$callbackCases,&$local,&$pending):void{
    foreach($registry->subject('gov_vetting')['edges']as $name=>$edge){
        $p=$payload;
        if(str_contains($name,'hold'))$p['verdict']='hold';elseif(str_contains($name,'reject'))$p['verdict']='reject';else$p['verdict']='allow';
        if(str_contains($name,'resolved_allow'))$p['verdict']='allow';
        $check(($edge->guard)($subject,$p)===true,'local guard '.$name);++$local;$callbackCases[]=$name.':guard:local';
        $reviewer=in_array($name,['gov_vetting.request_changes','gov_vetting.approve','gov_vetting.reject','gov_vetting.revoke'],true);
        if($reviewer){$reject($name.':policy','government.vetting.execute',fn()=>($edge->policy)('reviewer',$subject));++$pending;}
        else{$actor=in_array($name,['gov_vetting.resubmit','gov_vetting.withdraw'],true)?'actor':null;$check(($edge->policy)($actor,$subject)===true,'local policy '.$name);++$local;}
        $callbackCases[]=$name.':policy:'.($reviewer?'pending':'local');
        $reject($name.':action','government.vetting.execute',fn()=>($edge->action)($subject,$p));++$pending;$callbackCases[]=$name.':action:pending';
    }
    $creation=$registry->creation('gov_vetting','gov_vetting.submit');
    $check($creation->from==='[*]'&&$creation->to==='submitted','actual creation factory/topology');
    foreach(['guard'=>fn()=>($creation->guard)([]),'policy'=>fn()=>($creation->policy)(null,[]),'action'=>fn()=>($creation->action)([],null)]as $name=>$fn){$reject('creation:'.$name,'government.vetting.execute',$fn);++$pending;$callbackCases[]='creation:'.$name.':pending';}
    $membership=$registry->subject('gov_membership');
    foreach($membership['edges']as $name=>$edge){
        $p=['_closed_at'=>$name==='gov_vetting.expire'?$subject['expires_at']:today()->toDateString()];
        $check(($edge->guard)($subject,$p)===true,'local membership guard '.$name);++$local;$callbackCases[]='membership:'.$name.':guard:local';
        if($name==='gov_vetting.expire'){$check(($edge->policy)(null)===true,'local expiry system policy');++$local;}else{$reject('membership:'.$name.':policy','government.vetting.execute',fn()=>($edge->policy)('reviewer',$subject));++$pending;}
        $callbackCases[]='membership:'.$name.':policy';$reject('membership:'.$name.':action','government.vetting.execute',fn()=>($edge->action)($subject,$p));++$pending;$callbackCases[]='membership:'.$name.':action:pending';
    }
    $check(($membership['carrier']->read)($subject)==='active','local carrier read');
    $check(($membership['carrier']->changes)('closed',['_closed_at'=>'2026-10-09'])===['is_active'=>false,'revoked_at'=>'2026-10-09'],'local carrier changes');
    $local+=2;$callbackCases[]='carrier:read:local';$callbackCases[]='carrier:changes:local';
});
$tenant->runPlatform(function()use($registry,$check,$subject,$payload):void{
    $edges=$registry->subject('gov_vetting')['edges'];
    $check(($edges['gov_vetting.approve']->guard)($subject,['basis_verified'=>true,'basis_verified_offline'=>false])===false,'independent approval documentary guard');
    $check(($edges['gov_vetting.resubmit']->guard)($subject,array_replace($payload,['basis_reference'=>' ']))===false,'independent blank basis');
    foreach(['prescreen_allow','prescreen_hold','prescreen_reject']as $verb){
        $p=array_replace($payload,['_expected_request_id'=>'stale','verdict'=>str_replace('prescreen_','',$verb),'case_id'=>'case1']);
        $check(($edges['gov_vetting.'.$verb]->guard)($subject,$p)===false,'independent stale prescreen '.$verb);
    }
    foreach(['prescreen_resolved_allow'=>'allow','prescreen_resolved_reject'=>'reject']as $verb=>$verdict){
        $check(($edges['gov_vetting.'.$verb]->guard)($subject,['request_id'=>'r1','case_id'=>'wrong','verdict'=>$verdict])===false,'independent wrong held case '.$verb);
    }
    $check(($edges['gov_vetting.resubmit']->policy)('different',$subject)===false,'independent applicant mismatch');
    $check(($edges['gov_vetting.start_prescreen']->policy)('actor',$subject)===false,'independent system actor rejected');
    $membership=$registry->subject('gov_membership')['edges'];
    $check(($membership['gov_vetting.expire']->guard)(array_replace($subject,['expires_at'=>today()->toDateString()]),['_closed_at'=>today()->toDateString()])===false,'independent today expiry excluded');
    $check(($membership['gov_vetting.revoke']->guard)($subject,['_closed_at'=>'1900-01-01'])===false,'independent revocation date mismatch');
});
$check($typedInvocations===0,'independent typed callback never executes for finite pending targets');
$check($local===25&&$pending===22&&count($callbackCases)===47,'every actual callback 25local22pending plus creation factory');
$settings=$app->make(Edufy\Kernel\Settings\LocalSettingsScopeRegistry::class);
foreach(['country','region']as $level){$fn=$settings->checkFor($level);$reject('settings:'.$level,'government.settings.school_reference',fn()=>$fn(null,'school',false));$check($fn(null,null,true)===false,'local missing geography id '.$level);}
$attachments=$app->make(Edufy\Kernel\Attachments\LocalAttachmentRegistry::class);
$visibility=$attachments->declaration(Government\Domain\Models\MinistryStaffVerification::class)['visibility'];
$reject('stored-visibility-factory','government.files.verification_visibility',$visibility);
$file=new Files\Contracts\FileData('file',null,'actor','local','key','name','text/plain',1,Files\Contracts\AttachmentKind::Document,Files\Contracts\ScanStatus::Pending,Files\Contracts\FileVisibility::Private,null,null,null,null,null);
$attachable=new Government\Infrastructure\Files\MinistryVerificationAttachable;
$reject('direct-visibility-canView','government.files.verification_visibility',fn()=>$attachable->canView($file,'actor'));
$reject('direct-visibility-canAttach','government.files.verification_visibility',fn()=>$attachable->canAttach($file,'actor'));
$check($attachable->canPublish($file,'actor')===false,'local visibility cannot publish');
$retention=new Government\Domain\Lifecycle\MinistryStaffRetentionPolicy;
$check($retention->model()===Government\Domain\Models\MinistryStaff::class&&$retention->mechanism()==='delete'&&$retention->guards()===['effective_retention','revoked_membership_only'],'local retention metadata');
$reject('direct-retention-purge','government.lifecycle.staff_retention',fn()=>$retention->purge(Carbon\CarbonImmutable::now()));
$reject('direct-staff-erasure','government.lifecycle.staff_erasure',fn()=>(new Government\Domain\Lifecycle\MinistryStaffErasureHandler)->erase('actor'));
$check((new Government\Domain\Lifecycle\GovShowcaseLifecycleVerdict)->erase('actor')->action==='retain','own pure aggregate retain verdict');
$check((new Government\Infrastructure\Vetting\MinistryVerificationRetainHandler)->erase('actor')->action==='retain','own pure verification retain verdict');
$suppressor=new Government\Domain\Showcase\Services\AggregateSuppressor;
$reject('direct-threshold','government.aggregate.settings',fn()=>$suppressor->effectiveThreshold());
$reject('direct-suppression','government.aggregate.settings',fn()=>$suppressor->suppressRow(5,['x'=>5],1,2));
$dependencyTrap=static function()use(&$effects){++$effects['foreign_dependency'];throw new LogicException('injected dependency effect');};
$injectedPolicy=new Government\Domain\Fsm\Policies\MinistryVettingPolicy(accounts:$dependencyTrap,tenant:$dependencyTrap);
$reject('independent-injected-policy-creation','government.vetting.execute',fn()=>$injectedPolicy->creation(null,[]));
$reject('independent-injected-policy-reviewer','government.vetting.execute',fn()=>$injectedPolicy->reviewer(null,[]));
$injectedVisibility=new Government\Infrastructure\Files\MinistryVerificationAttachable(policy:$dependencyTrap,tenant:$dependencyTrap);
$reject('independent-injected-visibility-view','government.files.verification_visibility',fn()=>$injectedVisibility->canView($file,'actor'));
$reject('independent-injected-visibility-attach','government.files.verification_visibility',fn()=>$injectedVisibility->canAttach($file,'actor'));
$injectedRetention=new Government\Domain\Lifecycle\MinistryStaffRetentionPolicy(retention:$dependencyTrap);
$reject('independent-injected-retention','government.lifecycle.staff_retention',fn()=>$injectedRetention->purge(Carbon\CarbonImmutable::now()));
$injectedGuard=new Government\Domain\Fsm\Guards\MinistryVettingGuard(settings:$dependencyTrap,accounts:$dependencyTrap);
$reject('injected-guard-creation','government.vetting.execute',fn()=>$injectedGuard->creation([]));
$reject('injected-guard-expiry','government.vetting.guard_expiry',fn()=>$injectedGuard->expiry('2027-01-01'));
$injectedSuppressor=new Government\Domain\Showcase\Services\AggregateSuppressor(settings:$dependencyTrap,tenant:$dependencyTrap);
$reject('injected-threshold','government.aggregate.settings',fn()=>$injectedSuppressor->effectiveThreshold());
$reject('injected-suppression','government.aggregate.settings',fn()=>$injectedSuppressor->suppressRow(5,['x'=>5],1,2));
$events=new Government\Application\Ministry\GovernmentEvents;
$reject('direct-event-publish','government.jurisdiction.change',fn()=>$events->schoolJurisdictionChanged('school','ministry','history','actor'));
$injectedEvents=new Government\Application\Ministry\GovernmentEvents(events:$dependencyTrap,registry:$dependencyTrap,tenant:$dependencyTrap);
$reject('injected-event-publish','government.jurisdiction.change',fn()=>$injectedEvents->schoolJurisdictionChanged('school','ministry','history','actor'));
$reject('perimeter-models','government.perimeter.discovery',fn()=>Government\Infrastructure\Isolation\GovernmentPerimeterModelList::models());
$check(Government\Infrastructure\Isolation\GovernmentPerimeterModelList::scanForViolations('nothing',[])===[],'pure explicit perimeter list');
$schema=$app->make(Government\Domain\Reporting\Schema\PayloadSchemaValidator::class);
$check($schema->assertValid([])===[],'actual contingent schema valid empty payload');
try{$schema->assertValid(['student_id'=>'personal']);throw new RuntimeException('invalid schema payload admitted');}catch(InvalidArgumentException){++$assertions;}
try{Government\Domain\Reporting\Schema\PayloadSchemaValidator::fromSchemaJson('{',new Opis\JsonSchema\Validator)->assertValid([]);throw new RuntimeException('malformed schema admitted');}catch(JsonException){++$assertions;}
$check($schema->schemaVersion()!=='','active schema version');
// Supplied disconnected connection: real event listener attaches once, no connection opened.
$connection=new Illuminate\Database\Connection(static function(){throw new LogicException('PDO forbidden');});
$before=$effects;
$app['events']->dispatch(new Illuminate\Database\Events\ConnectionEstablished($connection));
$app['events']->dispatch(new Illuminate\Database\Events\ConnectionEstablished($connection));
$property=new ReflectionProperty(Illuminate\Database\Connection::class,'beforeExecutingCallbacks');
$callbacks=$property->getValue($connection);$check(count($callbacks)===1,'idempotent supplied SQL guard');
$callbacks[0]('select 1');
try{$callbacks[0]('update org_schools set ministry_id = ?');throw new RuntimeException('denorm write admitted');}catch(LogicException $e){$check($e->getMessage()==='school-ministry-denorm-write-outside-service','G1 old guard remains denying foreign denorm');}
$check($effects===$before,'SQL guard no DB effects');
if($role==='scheduler'){
    $schedule=$app->make(Illuminate\Console\Scheduling\Schedule::class)->events();$check(count($schedule)===1&&$schedule[0]->expression==='0 0 * * *','actual daily expiry schedule '.json_encode(array_map(static fn($e)=>['command'=>$e->command??null,'expression'=>$e->expression],$schedule)));
    $reject('actual-scheduler-callback','government.membership.expire',fn()=>$schedule[0]->run($app));
}
$job=(new ReflectionClass(Government\Domain\Ministry\Jobs\ExpireMinistryMembershipsJob::class))->newInstanceWithoutConstructor();
$bus=$app->make(Illuminate\Contracts\Bus\Dispatcher::class);
$reject('independent-bus-dispatch-existing','government.queue.delivery',fn()=>$bus->dispatch($job));
$reject('independent-bus-sync-existing','government.queue.delivery',fn()=>$bus->dispatchSync($job));
$reject('independent-bus-now-existing','government.membership.expire',fn()=>$bus->dispatchNow($job));
$reject('job-direct-handle','government.membership.expire',fn()=>$job->handle());
$reject('job-serialize','government.membership.expire',fn()=>serialize($job));
$reject('job-unserialize','government.membership.expire',fn()=>$job->__unserialize([]));
$serialized='O:'.strlen($job::class).':"'.$job::class.'":0:{}';
$reject('job-native-unserialize','government.membership.expire',fn()=>unserialize($serialized));
$reject('job-dispatch','government.membership.expire',fn()=>Government\Domain\Ministry\Jobs\ExpireMinistryMembershipsJob::dispatch());
$reject('job-dispatch-sync','government.membership.expire',fn()=>Government\Domain\Ministry\Jobs\ExpireMinistryMembershipsJob::dispatchSync());
foreach(['queue.worker','queue.listener','queue.connection',Illuminate\Queue\QueueManager::class,Illuminate\Queue\Worker::class,Illuminate\Queue\Listener::class,Illuminate\Queue\SyncQueue::class]as $target){
    $reject('independent-worker-boundary:'.$target,'government.queue.delivery',fn()=>$app->make($target));
}
$reject('queue-resolution-before-payload','government.queue.delivery',fn()=>$app->make('queue'));
$check($foreign===[],'zero foreign autoload attempts');
$check(array_sum($effects)===0,'zero pending effects');
foreach(['Identity\\Domain\\Models\\User','Files\\FilesServiceProvider','SchoolOrg\\SchoolOrgServiceProvider','Platform\\PlatformServiceProvider','Analytics\\Domain\\Models\\SchoolAnalyticsDaily']as $class)$check($loader->findFile($class)===false,'foreign classmap/file absent '.$class);
foreach(['Identity','Files','SchoolOrg','Contingent','Analytics','Journal','Notifications','Platform']as $module)$check(!is_dir($stage.'/Modules/'.$module),'foreign executable module physically absent '.$module);
$historyBoundaries=[];
$filter=$app->make(Government\Domain\Showcase\Services\JurisdictionFilter::class);
foreach(['strict'=>true,'legacy-school-only'=>false]as $name=>$strict){
    $filter->strictInnerJoin=$strict;
    try{$filter->schoolInMinistryOn('11111111-1111-1111-1111-111111111111','22222222-2222-2222-2222-222222222222','2026-10-09');throw new RuntimeException('history query trap missing');}
    catch(LogicException $e){$check($e->getMessage()==='owner-query-boundary','active history query boundary '.$name);$historyBoundaries[]=$name;}
}
try{$filter->jurisdictionPairsForSchoolOn('22222222-2222-2222-2222-222222222222','2026-10-09');throw new RuntimeException('history pairs trap missing');}
catch(LogicException $e){$check($e->getMessage()==='owner-query-boundary','active history pairs query boundary');$historyBoundaries[]='pairs';}
$check($effects['db']===3&&$foreign===[],'only three explicit owner query trap attempts, no foreign autoload');
$effects['db']=0;
$snapshot=$app->compositionTrace->snapshot($app);
file_put_contents(__DIR__.'/adversarial-'.$role.'.json',json_encode(['status'=>'bounded_actual_government_role_pass','role'=>$role,'php'=>PHP_VERSION,'assertions'=>$assertions,'cases'=>$cases,'effects'=>$effects,'history_query_traps'=>$historyBoundaries,'foreign_autoload'=>$foreign,'callback_cases'=>$callbackCases,'snapshot'=>$snapshot],JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n");
echo json_encode(['role'=>$role,'php'=>PHP_VERSION,'assertions'=>$assertions,'pending_cases'=>count($cases),'callbacks'=>count($callbackCases),'local'=>$local,'pending'=>$pending,'effects'=>$effects,'foreign_autoload'=>$foreign])."\n";
