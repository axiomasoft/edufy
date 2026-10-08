<?php

declare(strict_types=1);
$root=dirname(__DIR__,5);$scratch=$root.'/storage/hybrid/academy-implementation-review';$stage=$scratch.'/probe-tree';$role=$argv[1]??'http';$mutation=$argv[2]??'';
$loader=require $stage.'/vendor/autoload.php';require $stage.'/bootstrap/runtime.php';
$roles=['http','worker','scheduler','console'];if(!in_array($role,$roles,true))throw new LogicException('invalid fixture role');
$records=[];$capabilities=[];
foreach(['framework','kernel','academy']as $name){$data=json_decode(file_get_contents($scratch.'/fragments/'.$name.'.json'),true,flags:JSON_THROW_ON_ERROR);foreach($data['records']as $r)$records[$r['id']]=$r;$capabilities=array_replace($capabilities,$data['capabilities']??[]);}
if($mutation==='callback-stale')$records['academy.attachment.ClubStaffVerification']['callbacks']['visibility']['sha256']=str_repeat('0',64);
if($mutation==='callback-missing')unset($records['academy.attachment.ClubStaffVerification']['callbacks']['visibility']);
if($mutation==='role-removed')$records['academy.attachment.ClubStaffVerification']['processes']=['console'];
$tree=json_decode(file_get_contents(__DIR__.'/probe-tree-receipt.json'),true,flags:JSON_THROW_ON_ERROR);$exact=[];
foreach(json_decode(file_get_contents($root.'/architecture/manifests/kernel.json'),true,flags:JSON_THROW_ON_ERROR)['files']as $e)$exact[$e['class']]=true;
foreach(json_decode(file_get_contents($root.'/architecture/manifests/contracts.json'),true,flags:JSON_THROW_ON_ERROR)['contracts']as $e)if(in_array('academy',$e['consumers'],true))$exact[$e['class']]=true;
$foreign=[];spl_autoload_register(static function(string $class)use(&$foreign,$exact):void{
 if(isset($exact[$class]))return;
 if(preg_match('/^(Identity|Files|SchoolOrg|Contingent|Journal|Notifications|Platform|Government|Commerce|Social)\\\\/',$class)){$foreign[]=$class;throw new LogicException('foreign-autoload:'.$class);}
},true,true);
$active=array_keys(array_filter($records,static fn($r)=>in_array($role,$r['processes'],true)&&in_array($r['disposition'],['active','pending_capability'],true)));
$providers=array_values(array_map(static fn($r)=>$r['target'],array_filter($records,static fn($r)=>$r['kind']==='provider')));
$selection=new App\Runtime\RuntimeSelection(['runtime'=>'academy','process'=>$role,'base_path'=>$stage,'storage_root'=>$stage.'/storage','cache_root'=>$stage.'/storage/uncreated-cache','context'=>'serve','composition'=>['records'=>$records,'capabilities'=>$capabilities,'profiles'=>['academy'=>['modules'=>['Clubs'],'processes'=>[$role=>['providers'=>$providers,'records'=>$active]]]]],'artifact'=>['files'=>$tree['files']]]);
$app=new App\Runtime\RuntimeApplication($stage,$selection);
$app->instance('config',new Illuminate\Config\Repository(['app'=>['env'=>'testing','debug'=>true,'timezone'=>'UTC','key'=>'probe-key','providers'=>[]],'cache'=>['default'=>'array','stores'=>['array'=>['driver'=>'array']]],'view'=>['paths'=>[],'compiled'=>$stage.'/storage/framework/views'],'database'=>['default'=>'forbidden','connections'=>[]]]));
Illuminate\Support\Facades\Facade::setFacadeApplication($app);$app['config']->set('auth',require $stage.'/config/auth.php');$app->singleton(Illuminate\Contracts\Console\Kernel::class,App\Runtime\RuntimeConsoleKernel::class);
$effects=['dependency'=>0,'closure'=>0,'db'=>0,'ddl'=>0,'network'=>0,'dispatch'=>0];$assertions=0;$cases=[];$callbacks=[];$localTraps=[];
$check=static function(bool $value,string $label)use(&$assertions):void{++$assertions;if(!$value)throw new RuntimeException('FAIL '.$label);};
$reject=static function(string $label,string $cap,Closure $fn)use(&$effects,$check,$capabilities,&$cases):void{
 $before=$effects;try{$fn();throw new RuntimeException('not rejected '.$label);}catch(App\Runtime\CapabilityUnavailable $e){$entry=$capabilities[$cap];$check($e->envelope()===['error'=>['code'=>'capability_unavailable','operation'=>$cap,'owner'=>$entry['owner'],'reason'=>$entry['reason']]],'envelope '.$label);$check($before===$effects,'before effects '.$label);$cases[$label]=['capability'=>$cap,'outcome'=>$e->envelope()];}
};
$trap=static function(string $label,Closure $fn,string $kind='db')use(&$effects,$check,&$localTraps):void{
 $before=$effects;try{$fn();throw new RuntimeException('local effect trap missed '.$label);}catch(LogicException $e){$check($e->getMessage()==='owner-'.$kind.'-trap','exact local trap '.$label);$check($effects[$kind]===$before[$kind]+1,'one expected local trap '.$label);$localTraps[]=['case'=>$label,'effect'=>$kind];}
};
$registration=[Illuminate\Foundation\Providers\FoundationServiceProvider::class,Illuminate\Bus\BusServiceProvider::class,Illuminate\Auth\AuthServiceProvider::class,Illuminate\Cache\CacheServiceProvider::class,Illuminate\Database\DatabaseServiceProvider::class,Illuminate\Database\MigrationServiceProvider::class,Illuminate\Filesystem\FilesystemServiceProvider::class,Illuminate\View\ViewServiceProvider::class,Illuminate\Translation\TranslationServiceProvider::class,Illuminate\Hashing\HashServiceProvider::class,Edufy\Kernel\KernelServiceProvider::class,Clubs\ClubsServiceProvider::class];
try{foreach($registration as $provider)$app->register($provider);$existingConnection=new Illuminate\Database\Connection(static function(){throw new LogicException('PDO forbidden');});$manager=$app->make('db');$managerConnections=new ReflectionProperty($manager,'connections');$managerConnections->setValue($manager,['already-created'=>$existingConnection]);$app->boot();if($mutation!=='')throw new RuntimeException('mutation-not-rejected');}catch(Throwable $e){if($mutation==='')throw $e;$check($e->getMessage()!=='mutation-not-rejected','mutant rejects');$check($foreign===[],'mutant zero foreign autoload');echo json_encode(['mutation'=>$mutation,'rejection'=>$e->getMessage(),'assertions'=>$assertions,'effects'=>$effects,'foreign'=>$foreign])."\n";exit;}
$check($app->getLoadedProviders()[Clubs\ClubsServiceProvider::class]??false,'real owner provider');$check(count($app['router']->getRoutes())===0,'no invented routes');$check($app->make('db')->getConnections()===['already-created'=>$existingConnection],'boot creates no connections');$bootConnectionCallbacks=(new ReflectionProperty($existingConnection,'beforeExecutingCallbacks'))->getValue($existingConnection);$check(count($bootConnectionCallbacks)===1,'already created connection guarded at boot');$managerConnections->setValue($manager,[]);$check($app->resolved(Illuminate\Console\Scheduling\Schedule::class)===($role==='scheduler'),'scheduler only');$check(!$app->resolved('migrator'),'no boot migrate connection');
if($role==='console')$check(in_array($stage.'/Modules/Clubs/database/migrations',$app->make('migrator')->paths(),true),'actual console migration path');
else $check(!in_array($stage.'/Modules/Clubs/database/migrations',$app->make('migrator')->paths(),true),'migration paths absent outside console');
$ownBindings=[];
foreach($records as $record){if($record['kind']!=='binding'||!str_starts_with($record['id'],'academy.binding.'))continue;$binding=$app->getBindings()[$record['abstract']]??null;$check(is_array($binding),'actual binding '.$record['abstract']);$captures=$binding['concrete'] instanceof Closure?(new ReflectionFunction($binding['concrete']))->getStaticVariables():[];$check(($captures['concrete']??$binding['concrete'])===$record['concrete'],'actual binding concrete '.$record['abstract']);$check($binding['shared']===($record['lifetime']==='scoped'),'actual original binding scope '.$record['abstract']);$ownBindings[$record['abstract']]=['concrete'=>$record['concrete'],'shared'=>$binding['shared'],'lifetime'=>$record['lifetime']];}
$check(count($ownBindings)===7,'all seven actual bindings');

$bootEffects=$effects;
Illuminate\Database\Eloquent\Model::setConnectionResolver(new class($effects)implements Illuminate\Database\ConnectionResolverInterface{
 private array $effects;public function __construct(array &$effects){$this->effects=&$effects;}public function connection($name=null){++$this->effects['db'];throw new LogicException('owner-db-trap');}public function getDefaultConnection(){return 'forbidden';}public function setDefaultConnection($name){throw new LogicException('mutation');}
});
$foreignDependencies=['Platform\\Contracts\\StateMachinePort','Platform\\Contracts\\SettingsPort','Platform\\Contracts\\EventBus','Platform\\Contracts\\EventRegistry','Platform\\Contracts\\AuditPort','Platform\\Contracts\\LifecycleSchoolDirectory','Identity\\Contracts\\ParentRelationshipReader','Identity\\Contracts\\StudentAgeReader','Identity\\Contracts\\SchoolMembershipReader','SchoolOrg\\Contracts\\SchoolReader','SchoolOrg\\Contracts\\ScheduleSource','Journal\\Contracts\\StudentLessonReader','Contingent\\Contracts\\TeachingSanctionReader','Contingent\\Contracts\\SanctionGate','Contingent\\Contracts\\PrescreenPort','Contingent\\Contracts\\ApprovedStaffVerificationReader','Files\\Contracts\\ReplaceAttachments'];
foreach($foreignDependencies as $abstract)$app->bind($abstract,static function()use(&$effects){++$effects['dependency'];throw new LogicException('dependency trap');});
$dependencyClosure=static function()use(&$effects){++$effects['closure'];throw new LogicException('closure trap');};
$signatures=json_decode(file_get_contents(__DIR__.'/../academy-detail-recheck/actual-signature-map.json'),true,flags:JSON_THROW_ON_ERROR);
$constructorClasses=[];
foreach($signatures['paths']as $entry){$params=null;foreach($entry['public_methods']as $method)if($method['method']==='__construct')$params=$method['parameters'];if($params===null)continue;
 $bytes=file_get_contents($stage.'/'.$entry['path']);preg_match('/namespace ([^;]+);/',$bytes,$namespace);preg_match('/final (?:readonly )?class (\w+)/',$bytes,$className);$class=$namespace[1].'\\'.$className[1];$constructorClasses[$class]=$params;$pending=Clubs\Infrastructure\Composition\AcademyOperations::pending();
 if(isset($pending[$class]))$reject('make '.$class,$pending[$class],fn()=>$app->make($class));else $check($app->make($class) instanceof $class,'default make '.$class);
 $check($app->build($class) instanceof $class,'default public build '.$class);$check(new $class instanceof $class,'direct default new '.$class);
 $named=[];foreach($params as $param)$named[$param['name']]=$dependencyClosure;
 $check(new $class(...$named) instanceof $class,'supplied named new '.$class);
 if(isset($pending[$class]))$reject('makeWith named '.$class,$pending[$class],fn()=>$app->makeWith($class,$named));else $check($app->makeWith($class,$named) instanceof $class,'makeWith named '.$class);
}
$check(count($constructorClasses)===18,'all 18 constructor targets');
foreach(Clubs\Infrastructure\Composition\AcademyOperations::pending()as $target=>$cap)$reject('exact resolution '.$target,$cap,fn()=>$app->make($target));
// Actual methods and injected methods, including public build/new bypasses.
$methods=json_decode(file_get_contents(__DIR__.'/pending-method-plan.json'),true,flags:JSON_THROW_ON_ERROR);
foreach($methods as $path=>[$cap,$names]){
 $bytes=file_get_contents($stage.'/Modules/Clubs/src/'.$path);preg_match('/namespace ([^;]+);/',$bytes,$namespace);preg_match('/final (?:readonly )?class (\w+)/',$bytes,$className);$class=$namespace[1].'\\'.$className[1];
 if($class==='Clubs\\Infrastructure\\Notifications\\RegisterCategories')continue;
 $named=[];foreach($constructorClasses[$class]??[]as $param)$named[$param['name']]=$dependencyClosure;
 foreach(['default'=>new $class,'injected'=>new $class(...$named),'build'=>$app->build($class)]as $route=>$object)foreach($names as $method){$args=[];foreach((new ReflectionMethod($class,$method))->getParameters()as $p){if($p->isDefaultValueAvailable()){$args[]=$p->getDefaultValue();continue;}$type=$p->getType();$name=$type instanceof ReflectionNamedType?$type->getName():'';$args[]=match($name){'array'=>[],'string'=>'probe','DateTimeImmutable'=>new DateTimeImmutable('2026-10-09'),default=>(new ReflectionClass($name))->newInstanceWithoutConstructor()};}$reject($route.' '.$class.'::'.$method,$cap,fn()=>$object->$method(...$args));}
}
// Actual named common/local instances and type validation through the rewritten owner.
$tenant=$app->make(Platform\Contracts\TenantContext::class);
$namedPolicy=new Clubs\Domain\Fsm\Policies\ClubVettingPolicy(tenant:$tenant,container:$app);
$check($namedPolicy->system(null,[])===true,'real named tenant/container injection');
$reject('real named container reviewerIds','academy.vetting.review_authority',fn()=>$namedPolicy->reviewerIds(null));
$namedMember=new Clubs\Domain\Fsm\Policies\ClubMembershipPolicy(leadership:$app->make(Clubs\Contracts\ClubLeadership::class),parents:$dependencyClosure,settings:$dependencyClosure);
$trap('real named local leadership injection',fn()=>$namedMember->leader('leader',['club_id'=>'club']));
$wrongMember=new Clubs\Domain\Fsm\Policies\ClubMembershipPolicy(leadership:fn()=>new stdClass);
try{$wrongMember->leader('leader',['club_id'=>'club']);throw new RuntimeException('wrong collaborator accepted');}catch(LogicException $e){$check($e->getMessage()==='Academy collaborator does not implement Clubs\\Contracts\\ClubLeadership','rewritten collaborator result type validated');}
try{new Clubs\Domain\Fsm\Policies\ClubVettingPolicy(container:new stdClass);throw new RuntimeException('wrong named argument accepted');}catch(TypeError){$check(true,'actual constructor rejects wrong named object type');}
$categorySpy=new class($effects)implements Notifications\Contracts\CategoryRegistry{
 private array $effects;public function __construct(array &$effects){$this->effects=&$effects;}
 public function register(Notifications\Contracts\CategoryDefinition $definition):void{++$this->effects['dispatch'];throw new LogicException('category execution trap');}
 public function definition(Notifications\Contracts\NotificationCategory|Notifications\Contracts\CategoryKey $category):Notifications\Contracts\CategoryDefinition{throw new LogicException('category execution trap');}
 public function assertEmitter(Notifications\Contracts\NotificationCategory|Notifications\Contracts\CategoryKey $category,string $moduleShort):void{throw new LogicException('category execution trap');}
};
$category=new Clubs\Infrastructure\Notifications\RegisterCategories;
$reject('direct real category helper','academy.events.notifications_category',fn()=>$category->register($categorySpy));
$reject('named BoundMethod category helper','academy.events.notifications_category',fn()=>$app->call([$category,'register'],['registry'=>$categorySpy]));
// Let the outer capability pass in fixture-only manifests; finer admission still precedes effects.
$originalManifest=$app->make(App\Runtime\CompositionManifest::class);
$withAvailable=static function(array $names,Closure $fn)use($app,$selection,$originalManifest):void{
 $receipt=$selection->receipt;foreach($names as $cap)$receipt['composition']['capabilities'][$cap]['available']=true;
 $app->instance(App\Runtime\CompositionManifest::class,new App\Runtime\CompositionManifest(new App\Runtime\RuntimeSelection($receipt)));
 try{$fn();}finally{$app->instance(App\Runtime\CompositionManifest::class,$originalManifest);}
};
$withAvailable(['academy.vetting.execute'],function()use($reject):void{
 $process=new Clubs\Application\Vetting\ClubVettingProcessHandler;
 $reject('finer prescreen','academy.vetting.prescreen',fn()=>$process->startPrescreen('verification'));
 $reject('finer files replacement','academy.files.replacement',fn()=>$process->submitAction([],null));
 $reject('finer teacher sanctions','academy.vetting.school_sanctions',fn()=>$process->fastTrackAction([],null));
});
$withAvailable(['academy.membership.execute'],fn()=>$reject('finer parent approval','academy.membership.parent_relationship',fn()=>(new Clubs\Application\Membership\ClubMembershipWriter)->recordParentApproval('membership','parent')));
$withAvailable(['academy.membership.parent_relationship'],fn()=>$reject('finer self enrollment settings','academy.membership.settings',fn()=>(new Clubs\Domain\Fsm\Policies\ClubMembershipPolicy)->request('actor',['student_id'=>'student'])));
$withAvailable(['academy.membership.settings'],fn()=>$reject('finer activate parent admission','academy.membership.parent_relationship',fn()=>(new Clubs\Domain\Fsm\Guards\ClubMembershipGuard)->activate(['club_id'=>'club'])));

// Real lazy commands remain active and registered; BoundMethod must enter admission first.
$commandRecords=array_values(array_filter($app->composition->records('command',false),fn($r)=>str_starts_with($r['id'],'academy.command.')));
if(in_array($role,['scheduler','console'],true)){
 $kernel=$app->make(Illuminate\Contracts\Console\Kernel::class);(new ReflectionMethod($kernel,'commands'))->invoke($kernel);$console=(new ReflectionMethod($kernel,'getArtisan'))->invoke($kernel);$console->setAutoExit(false);$console->setCatchExceptions(false);
 foreach($commandRecords as $record){$command=$console->get($record['target']);$check($command::class===$record['class'],'real command not substitute');$input=['command'=>$record['target']];foreach($command->getDefinition()->getArguments()as $arg)if($arg->isRequired()&&$arg->getName()!=='command')$input[$arg->getName()]='probe';$reject('actual LoaderRun '.$record['target'],$record['capability'],fn()=>$console->run(new Symfony\Component\Console\Input\ArrayInput($input),new Symfony\Component\Console\Output\BufferedOutput));}
}else $check(count(array_filter($app->composition->records('command'),fn($r)=>str_starts_with($r['id'],'academy.command.')))===0,'http worker no commands');
foreach($commandRecords as $record){$object=new $record['class'];$reject('BoundMethod default '.$record['target'],$record['capability'],fn()=>$app->call([$object,'handle']));$named=[];foreach((new ReflectionMethod($object,'handle'))->getParameters()as $p)$named[$p->getName()]=$dependencyClosure;$reject('BoundMethod named '.$record['target'],$record['capability'],fn()=>$app->call([$object,'handle'],$named));$reject('direct handle named '.$record['target'],$record['capability'],fn()=>$object->handle(...$named));}
if($role==='scheduler'){$events=$app->make(Illuminate\Console\Scheduling\Schedule::class)->events();$check(count($events)===1&&$events[0]->expression==='* * * * *'&&$events[0]->withoutOverlapping,'actual expiry schedule and mutex');$reject('actual scheduler EventRun','academy.vetting.expire_holds',fn()=>$events[0]->run($app));}
// All stored instances, including every factory. Invalid/local and pending paths have separate outcomes.
$registry=$app->make(Platform\Infrastructure\StateMachine\StateMachineRegistry::class);$uuid='11111111-1111-4111-8111-111111111111';$subject=['id'=>$uuid,'club_id'=>$uuid,'club_staff_id'=>$uuid,'student_id'=>'student','user_id'=>'actor','school_id'=>null,'request_id'=>'generation','case_id'=>'case','review_notes'=>'reason'];$payload=['club_id'=>$uuid,'user_id'=>$uuid,'student_id'=>'student','verdict'=>'allow','request_id'=>'generation','case_id'=>'case','_expected_request_id'=>'generation','review_notes'=>'reason'];
foreach(['club','club_vetting']as $subjectType){$edges=$registry->subject($subjectType)['edges'];foreach($registry->snapshot()['creations'][$subjectType]??[]as $name=>$factory){$edges[$name]=$registry->creation($subjectType,$name);$check($edges[$name]->name===$name,'actual factory '.$name);}
 foreach($edges as $name=>$edge){foreach(['guard','policy','action']as $slot){$fn=$edge->$slot;$id=$subjectType.':'.$name.':'.$slot;$before=$effects;
  if($slot==='action'){$cap=$subjectType==='club'?'academy.membership.execute':'academy.vetting.execute';$reject('callback '.$id,$cap,fn()=>in_array($name,['club_vetting.submit','club_vetting.fast_track_from_existing','club.request'],true)?$fn($payload,'actor'):$fn($subject,$payload));$outcome='pending';}
  elseif($subjectType==='club'){
   if($slot==='guard'){$check($fn($subject,$payload)===false,'stored real backtrace denial '.$name);$outcome='local-pure-denial';}
   elseif($name==='club.request'){$reject('callback '.$id,'academy.membership.parent_relationship',fn()=>$fn('actor',$payload));$outcome='branch-pending';}
   elseif(in_array($name,['club.withdraw','club.leave'],true)){$check($fn('student',$subject)===true,'self applicant '.$name);$reject('callback parent '.$id,'academy.membership.parent_relationship',fn()=>$fn('parent',$subject));$check($fn(null,$subject)===false,'null applicant '.$name);$outcome='local-self-and-parent-pending';}
   elseif($name==='club.close_by_process'){$check($fn(null,$subject)===true&&$fn('actor',$subject)===false,'close null actor');$outcome='local-pure';}
   else{$check($fn(null,$subject)===false,'leader invalid actor denial '.$name);$trap('local vetted leader '.$name,fn()=>$fn('leader',$subject));$outcome='local-SQL';}
  }else{
   if($slot==='guard'){
    if($name==='club_vetting.approve'){$reject('callback '.$id,'academy.vetting.school_sanctions',fn()=>$fn($subject));$outcome='pending';}
    elseif($name==='club_vetting.fast_track_from_existing'){$reject('callback '.$id,'academy.vetting.school_sanctions',fn()=>$fn($payload));$check($fn([])===false,'invalid fast track local');$outcome='invalid-local-and-valid-pending';}
    else{$p=$payload;if(str_contains($name,'hold'))$p['verdict']='hold';elseif(str_contains($name,'reject'))$p['verdict']='reject';$result=str_contains($name,'.submit')?$fn($p):$fn($subject,$p);$check($result===true,'valid local guard '.$name);if(in_array($name,['club_vetting.prescreen_allow','club_vetting.prescreen_hold','club_vetting.prescreen_reject','club_vetting.prescreen_resolved_allow','club_vetting.prescreen_resolved_reject'],true)){$bad=$p;$bad['_expected_request_id']='stale';$bad['request_id']='stale';$bad['case_id']='wrong';$check($fn($subject,$bad)===false,'negative generation case guard '.$name);}elseif($name==='club_vetting.revoke')$check($fn($subject,[])===false,'negative reason guard');elseif($name==='club_vetting.submit')$check($fn([])===false,'invalid creation UUID');$outcome='local-pure';}
   }elseif(in_array($name,['club_vetting.request_changes','club_vetting.approve','club_vetting.reject','club_vetting.revoke'],true)){$reject('callback '.$id,'academy.vetting.review_authority',fn()=>$fn('reviewer',$subject));$outcome='pending';}
   elseif(in_array($name,['club_vetting.resubmit','club_vetting.withdraw'],true)){$check($fn(null,$subject)===false,'applicant null denial '.$name);$trap('local applicant '.$name,fn()=>$fn('actor',$subject));$outcome='local-SQL';}
   elseif(in_array($name,['club_vetting.submit','club_vetting.fast_track_from_existing'],true)){$check($fn(null,$payload)===false,'creation null denial '.$name);$p=$payload;$p['user_id']='actor';$trap('local creation ownership '.$name,fn()=>$fn('actor',$p));$outcome='local-SQL';}
   else{$check($fn(null,$subject)===true&&$fn('system',$subject)===true&&$fn('actor',$subject)===false,'system actor policy '.$name);$outcome='local-pure';}
  }
  $reflection=new ReflectionFunction($fn);$callbacks[$id]=['subject'=>$subjectType,'edge'=>$name,'role'=>$slot,'from'=>$edge->from,'to'=>$edge->to,'outcome'=>$outcome,'path'=>str_replace($stage.'/','',$reflection->getFileName()),'line'=>$reflection->getStartLine(),'sha256'=>hash_file('sha256',$reflection->getFileName())];
 }
 }
}
$check(count($callbacks)===63,'all 63 actual callbacks');
$guard=new Clubs\Domain\Fsm\Guards\ClubMembershipGuard(settings:$dependencyClosure,parents:$dependencyClosure,minor:$dependencyClosure);$check($guard->request([])===false,'request invalid local');$trap('request valid local duplicate rule',fn()=>$guard->request(['club_id'=>$uuid,'student_id'=>'student']));$reject('direct activate prequery','academy.membership.settings',fn()=>$guard->activate($subject));$check($guard->activate([])===false,'activate invalid local');
$calendar=new Clubs\Application\Materialization\CalendarFilter(calendar:$dependencyClosure);$check($calendar->skips('2026-10-09',false)===false,'calendar false local');$reject('calendar true pending','academy.sessions.calendar',fn()=>$calendar->skips('2026-10-09',true));
$audience=new Clubs\Infrastructure\Vetting\ClubVettingAudienceReaderImpl(policy:$dependencyClosure);foreach([['submitted',null],['prescreen',null],['prescreen_hold',null],['in_review',null],['changes_requested',null],['approved','approved'],['rejected','rejected'],['rejected','revoked'],['withdrawn','withdrawn']]as [$status,$kind]){if(in_array($status,['submitted','in_review','approved'],true)||$kind==='revoked')$reject('audience '.$status.'/'.($kind??'null'),'academy.vetting.review_authority',fn()=>$audience->recipientIds($uuid,$status,$kind));else $trap('audience local '.$status.'/'.($kind??'null'),fn()=>$audience->recipientIds($uuid,$status,$kind));}
try{$audience->recipientIds($uuid,'approved',null);throw new RuntimeException('invalid audience accepted');}catch(LogicException){$check(true,'invalid audience local');}
$attendance=new Clubs\Application\Sessions\MarkAttendance(policy:$dependencyClosure,events:$dependencyClosure,registry:$dependencyClosure,tenant:$dependencyClosure);try{$attendance->mark('session','student','invalid','actor');throw new RuntimeException('invalid attendance accepted');}catch(LogicException){$check(true,'invalid attendance local');}$reject('valid attendance direct','academy.sessions.attendance',fn()=>$attendance->mark('session','student','present','actor'));
$check(!is_subclass_of(Clubs\Application\Materialization\MaterializeClubSessionsJob::class,Illuminate\Contracts\Queue\ShouldQueue::class),'materialization is ordinary readonly service');
// Actual attachment factory and canPublish local branch.
$visibility=$app->make(Edufy\Kernel\Attachments\LocalAttachmentRegistry::class)->declaration(Clubs\Domain\Models\ClubStaffVerification::class)['visibility'];$reject('actual attachment visibility factory','academy.files.verification_visibility',$visibility);
$file=new Files\Contracts\FileData('file',null,'actor','local','key','name','text/plain',1,Files\Contracts\AttachmentKind::Document,Files\Contracts\ScanStatus::Pending,Files\Contracts\FileVisibility::Private,null,null,null,null,null);
$attachable=new Clubs\Infrastructure\Files\ClubVerificationAttachable(policy:$dependencyClosure);$check($attachable->canPublish($file,'actor')===false,'publish local false');$reject('canView','academy.files.verification_visibility',fn()=>$attachable->canView($file,'actor'));$reject('canAttach','academy.files.verification_visibility',fn()=>$attachable->canAttach($file,'actor'));
$listener=new Clubs\Infrastructure\Listeners\SchoolEnrollmentClosedListener(memberships:$dependencyClosure);$event=new Platform\Contracts\EventEnvelopeData('event','contingent.school_enrollment.closed',1,new DateTimeImmutable('2026-10-09'),$uuid,['type'=>'system','id'=>null],['student_id'=>'student']);$reject('direct real consumer handler held registration','academy.events.school_enrollment_closed',fn()=>$listener->handle($event));
foreach([['wrong',1,$uuid,['student_id'=>'student']],['contingent.school_enrollment.closed',2,$uuid,['student_id'=>'student']],['contingent.school_enrollment.closed',1,null,['student_id'=>'student']],['contingent.school_enrollment.closed',1,$uuid,[]]]as [$name,$version,$school,$data]){try{$listener->handle(new Platform\Contracts\EventEnvelopeData('event',$name,$version,new DateTimeImmutable('2026-10-09'),$school,['type'=>'system','id'=>null],$data));throw new RuntimeException('invalid event admitted');}catch(LogicException){$check(true,'local invalid event');}}
// Real supplied connection, including already-created manager connections; no PDO.
$connection=new Illuminate\Database\Connection(static function(){throw new LogicException('PDO forbidden');});$app['events']->dispatch(new Illuminate\Database\Events\ConnectionEstablished($connection));$app['events']->dispatch(new Illuminate\Database\Events\ConnectionEstablished($connection));$property=new ReflectionProperty(Illuminate\Database\Connection::class,'beforeExecutingCallbacks');$connectionCallbacks=$property->getValue($connection);$check(count($connectionCallbacks)===1,'once per supplied connection');$connectionCallbacks[0]('select 1');try{$connectionCallbacks[0]('update org_club_members set status = ?',[], $connection);throw new RuntimeException('raw membership write admitted');}catch(LogicException $e){$check($e->getMessage()==='club-membership-write-outside-service','raw membership write denied');}
$realDb=Illuminate\Support\Facades\DB::getFacadeRoot();
$localDbTrap=new class($effects){private array $effects;public function __construct(array &$effects){$this->effects=&$effects;}public function __call($name,$arguments){++$this->effects['db'];throw new LogicException('owner-db-trap');}};
Illuminate\Support\Facades\DB::swap($localDbTrap);
foreach([[Clubs\Domain\Detectors\DoubleActiveMembershipDetector::class,'ids'],[Clubs\Domain\Detectors\StatusFlagMismatchDetector::class,'memberIds'],[Clubs\Domain\Detectors\StatusFlagMismatchDetector::class,'staffIds'],[Clubs\Domain\Detectors\WrongVerificationPointerDetector::class,'staffIds'],[Clubs\Domain\Detectors\DuplicateSessionDetector::class,'sessionIds'],[Clubs\Domain\Detectors\OverlappingScheduleDetector::class,'scheduleIds']]as [$class,$method])$trap('local detector '.$class.'::'.$method,fn()=>(new $class)->$method());
Illuminate\Support\Facades\DB::swap($realDb);
$retention=$app->make(Edufy\Kernel\Lifecycle\LocalLifecycleRegistry::class)->snapshot();$check(count($retention['erasures'])===2&&count($retention['erasures']['org_clubs']['models'])===6&&count($retention['erasures']['org_club_staff_verifications']['models'])===1,'two contours seven local models');
$check((new Clubs\Infrastructure\Erasure\ClubRetainHandler)->erase('actor')->action==='retain','actual local club retention');$check((new Clubs\Infrastructure\Vetting\ClubVerificationRetainHandler)->erase('actor')->action==='retain','actual local verification retention');
$attendancePolicy=new Clubs\Policies\ClubAttendancePolicy(tenant:$tenant,leadership:$app->make(Clubs\Contracts\ClubLeadership::class),memberships:$dependencyClosure,schools:$dependencyClosure);
$schoolSession=new Clubs\Domain\Models\ClubSession;$schoolSession->setRawAttributes(['club_id'=>$uuid,'school_id'=>$uuid]);$reject('school attendance policy prequery','academy.sessions.attendance',fn()=>$attendancePolicy->authorize('actor',$schoolSession,'student'));
$externalSession=new Clubs\Domain\Models\ClubSession;$externalSession->setRawAttributes(['club_id'=>$uuid,'school_id'=>null]);$trap('external attendance local query retained',fn()=>$attendancePolicy->authorize('actor',$externalSession,'student'));

// Migrations are invoked directly: 14 pending bodies and four separately counted local DDL traps.
$ddlTrap=new class($effects){private array $effects;public function __construct(array &$effects){$this->effects=&$effects;}public function __call($name,$args){++$this->effects['ddl'];throw new LogicException('owner-ddl-trap');}};Illuminate\Support\Facades\Schema::swap($ddlTrap);Illuminate\Support\Facades\DB::swap($ddlTrap);
$pendingMigrationBodies=0;$localMigrationBodies=0;foreach(glob($stage.'/Modules/Clubs/database/migrations/*.php')as $path){$migration=require $path;$local=str_contains($path,'020010')||str_contains($path,'030000');foreach(['up','down']as $method){if($local){$trap('own migration '.basename($path).' '.$method,fn()=>$migration->$method(),'ddl');++$localMigrationBodies;}else{$reject('cross owner migration '.basename($path).' '.$method,'academy.migrations.cross_owner_fk',fn()=>$migration->$method());++$pendingMigrationBodies;}}}
$check($pendingMigrationBodies===14&&$localMigrationBodies===4,'all actual nine migration pairs');
$check($foreign===[],'zero foreign autoload');$check($effects['dependency']===0&&$effects['closure']===0&&$effects['network']===0&&$effects['dispatch']===0,'zero pending foreign effects');$check($effects['db']===count(array_filter($localTraps,fn($x)=>$x['effect']==='db'))&&$effects['ddl']===4,'only explicitly expected local traps');
foreach(['Identity\\Domain\\Models\\User','SchoolOrg\\Domain\\Models\\School','Files\\FilesServiceProvider','Contingent\\ContingentServiceProvider','Platform\\PlatformServiceProvider','Notifications\\NotificationsServiceProvider']as $class)$check($loader->findFile($class)===false,'foreign physical class absent '.$class);
$result=['status'=>'bounded_actual_academy_owner_role_pass','role'=>$role,'php'=>PHP_VERSION,'assertions'=>$assertions,'cases'=>$cases,'callbacks'=>$callbacks,'effects'=>$effects,'boot_effects'=>$bootEffects,'own_bindings'=>$ownBindings,'local_effect_traps'=>$localTraps,'foreign_autoload'=>$foreign,'pending_migration_bodies'=>$pendingMigrationBodies,'local_migration_bodies'=>$localMigrationBodies,'snapshot'=>$app->compositionTrace->snapshot($app),'limits'=>['event schema/consumer registration API HELD','framework migrate/preconnection integration HELD','no SQL/DDL business success claim','source closure and 112 boot matrix pending']];
file_put_contents($scratch.'/probe-'.$role.'.json',json_encode($result,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n");echo json_encode(['role'=>$role,'assertions'=>$assertions,'pending_cases'=>count($cases),'callbacks'=>count($callbacks),'effects'=>$effects,'foreign_autoload'=>$foreign])."\n";
