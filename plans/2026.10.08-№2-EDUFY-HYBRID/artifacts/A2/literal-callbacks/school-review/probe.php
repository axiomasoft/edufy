<?php

declare(strict_types=1);

// Bounded in-memory owner proof; this is not a final artifact/matrix bootstrap.
$repository = dirname(__DIR__, 6);
$stage = $repository.'/storage/hybrid/school-contracts/probe-tree';
$role = $argv[1] ?? 'http';
require $stage.'/vendor/autoload.php';
$kernel = json_decode(file_get_contents($repository.'/architecture/manifests/kernel.json'), true, flags: JSON_THROW_ON_ERROR);
require $stage.'/bootstrap/runtime.php';
$effects = ['constructor' => 0, 'callback' => 0, 'serialize' => 0, 'unserialize' => 0, 'failed' => 0, 'db' => 0, 'network' => 0, 'dispatch' => 0];
$foreignAttempts = [];
$exactTechnical = array_fill_keys(array_column($kernel['files'], 'class'), true);
foreach (json_decode(file_get_contents($repository.'/architecture/manifests/contracts.json'), true, flags: JSON_THROW_ON_ERROR)['contracts'] as $entry) { if (in_array('school', $entry['consumers'], true)) { $exactTechnical[$entry['class']] = true; } }
spl_autoload_register(static function (string $class) use (&$foreignAttempts, $exactTechnical): void {
    if (isset($exactTechnical[$class])) { return; }
    if (preg_match('/^(Identity|Government|Messenger|Files|Moderation|AiCore|Notifications|Billing|Showcase|Platform)\\\\/', $class)) {
        $foreignAttempts[] = $class;
        throw new LogicException('Foreign autoload attempted: '.$class);
    }
}, true, true);
$records = [];
foreach (['framework', 'kernel', 'school'] as $name) {
    foreach (json_decode(file_get_contents($repository.'/architecture/composition/'.$name.'.json'), true, flags: JSON_THROW_ON_ERROR)['records'] as $record) {
        $records[$record['id']] = $record;
    }
}
$active = array_keys(array_filter($records, static fn (array $r): bool => in_array($role, $r['processes'], true) && in_array($r['disposition'], ['active', 'pending_capability'], true)));
$providers = array_values(array_map(static fn (array $r): string => $r['target'], array_filter($records, static fn (array $r): bool => $r['kind'] === 'provider')));
$capabilities = json_decode(file_get_contents($repository.'/architecture/composition/school.json'), true, flags: JSON_THROW_ON_ERROR)['capabilities'];
$files = json_decode(file_get_contents(__DIR__.'/probe-tree-receipt.json'), true, flags: JSON_THROW_ON_ERROR)['files'];
$selection = new App\Runtime\RuntimeSelection(['runtime' => 'school', 'process' => $role, 'base_path' => $stage,
    'storage_root' => $stage.'/storage', 'cache_root' => $stage.'/storage/never-created-cache', 'context' => 'serve',
    'composition' => ['records' => $records, 'capabilities' => $capabilities,
        'profiles' => ['school' => ['modules' => ['SchoolOrg','Contingent','Timetable','Journal','Analytics'], 'processes' => [$role => ['providers' => $providers, 'records' => $active]]]]],
    'artifact' => ['files' => $files]]);
$app = new App\Runtime\RuntimeApplication($stage, $selection);
$app->instance('config', new Illuminate\Config\Repository(['app' => ['env' => 'testing', 'debug' => true, 'key' => 'test-key', 'providers' => []],
    'cache' => ['default' => 'array', 'stores' => ['array' => ['driver' => 'array']]],
    'view' => ['paths' => [], 'compiled' => $stage.'/storage/framework/views'], 'database' => ['default' => 'forbidden', 'connections' => []]]));
Illuminate\Support\Facades\Facade::setFacadeApplication($app);
$app['config']->set('az-guard', array_replace(require $stage.'/config/az-guard.php', require $stage.'/Modules/SchoolOrg/config/az-guard.php'));
$app['config']->set('auth', ['defaults' => ['guard' => 'web'], 'guards' => ['web' => ['driver' => 'principal']], 'providers' => []]);
foreach ([Illuminate\Auth\AuthServiceProvider::class, Illuminate\Cache\CacheServiceProvider::class,
    Illuminate\Database\DatabaseServiceProvider::class, Illuminate\Database\MigrationServiceProvider::class,
    Illuminate\Filesystem\FilesystemServiceProvider::class, Illuminate\View\ViewServiceProvider::class,
    Illuminate\Translation\TranslationServiceProvider::class, Illuminate\Hashing\HashServiceProvider::class,
    Edufy\Kernel\KernelServiceProvider::class, SchoolOrg\SchoolOrgServiceProvider::class, Contingent\ContingentServiceProvider::class, Timetable\TimetableServiceProvider::class, Journal\JournalServiceProvider::class, Analytics\AnalyticsServiceProvider::class,
    AzGuard\AzGuardServiceProvider::class, AzGuard\Context\AzGuardContextServiceProvider::class] as $provider) {
    $app->register($provider);
}
$app->boot();
// Resolving real migration metadata is safe: no repository/schema execution.
$migrations = $app->make('migrator')->paths();
Illuminate\Database\Eloquent\Model::setConnectionResolver(new class($effects) implements Illuminate\Database\ConnectionResolverInterface {
    private array $counts;
    public function __construct(array &$counts) { $this->counts = &$counts; }
    public function connection($name = null) { $this->counts['db']++; throw new LogicException('DB effect forbidden.'); }
    public function getDefaultConnection() { return 'forbidden'; }
    public function setDefaultConnection($name) { throw new LogicException('DB mutation forbidden.'); }
});
$checks=0;$cases=[];
$resolveWithoutEvents=fn(string $class)=>(new ReflectionMethod($app,'resolve'))->invoke($app,$class,[],false);
$check=static function(bool $ok,string $name)use(&$checks):void{$checks++;if(!$ok){throw new RuntimeException('FAIL '.$name);}};
$unavailable=static function(string $id,string $operation,callable $invoke)use(&$cases,&$effects,&$foreignAttempts,$capabilities,$check):void{
    $before=$effects;
    try{$invoke();}catch(App\Runtime\CapabilityUnavailable $e){
        $expected=['error'=>['code'=>'capability_unavailable','operation'=>$operation,'owner'=>$capabilities[$operation]['owner'],'reason'=>$capabilities[$operation]['reason']]];
        $check($e->envelope()===$expected,$id.' exact envelope');$check($effects===$before&&$foreignAttempts===[],$id.' zero effects/autoload');
        $cases[$id]=['envelope'=>$e->envelope(),'effects'=>$effects,'foreign_autoload_attempts'=>$foreignAttempts];return;
    }$check(false,$id.' unavailable required');
};
$witness=static function()use(&$effects):never{$effects['constructor']++;throw new LogicException('Collaborator resolved before admission');};

$independentMembership = new Contingent\Infrastructure\SchoolMembershipEloquentReader(parentLinks:$witness, classes:$witness, tenant:$witness);
$unavailable('independent.membership.named.schoolIds','school.identity.parent_relationships',fn()=>$independentMembership->schoolIds('actor'));
$unavailable('independent.membership.named.inSchool','school.identity.parent_relationships',fn()=>$independentMembership->inSchool('actor','10000000-0000-0000-0000-000000000001'));
$independentCrisis = new Contingent\Infrastructure\CrisisStakeholderEloquentReader(parents:$witness,tenant:$witness);
$unavailable('independent.crisis.named.allMixed','school.identity.parent_relationships',fn()=>$independentCrisis->recipientUserIds('student',['director','homeroom_teacher','legal_representative']));
foreach ([false,true] as $student) { foreach ([false,true] as $parent) { foreach ([[],['unknown_position']] as $positions) { foreach ([[],['class']] as $homeroom) {
 $data=new Identity\Contracts\SchoolMembershipData(student:$student,parent:$parent,positions:$positions,homeroomClassIds:$homeroom);
 $check($data->hasMembership()===($student||$parent||$positions!==[]),'independent DTO complete scalar truth table');
}}}}

// Actual metadata consists of real models, policies and original NamedTransition objects.
$fsm=$app->make(Platform\Infrastructure\StateMachine\StateMachineRegistry::class);
$snapshot=$fsm->snapshot();$check(count($snapshot['subjects'])===11,'eleven actual FSM subjects');
$baseline=json_decode(file_get_contents($repository.'/plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/school/topology-baseline.json'),true,flags:JSON_THROW_ON_ERROR);
$subjects=['expulsion'=>'Expulsion','class_transfer'=>'ClassTransfer','class_group_membership'=>'ClassGroupMembership','transfer'=>'Transfer','leave'=>'Leave','leave_episode'=>'LeaveEpisode','promotion'=>'Promotion','education_form'=>'EducationForm','attestation'=>'Attestation','vetting'=>'Vetting','submission'=>'Submission'];
foreach($subjects as $subject=>$name){
    foreach($fsm->subject($subject)['edges'] as $edge){
        $expected=$baseline[$name.'Machine']['edges'][$edge->name];
        $check($edge instanceof Platform\Contracts\NamedTransition,'real edge '.$edge->name);
        $check($edge->from===$expected['from']&&(is_string($edge->to)?$edge->to:$expected['to'])===$expected['to'],'original topology '.$edge->name);
    }
}
foreach($snapshot['creations'] as $subject=>$names){foreach($names as $edge=>$descriptor){
    $transition=$fsm->creation($subject,$edge);$check($transition instanceof Platform\Contracts\NamedCreationTransition&&$transition->name===$edge,'real creation '.$edge);
}}
$check(count($app->make(Edufy\Kernel\Lifecycle\LocalLifecycleRegistry::class)->snapshot()['erasures'])===5,'five real lifecycle contours');
$check(count($app->make(Edufy\Kernel\Attachments\LocalAttachmentRegistry::class)->snapshot())===6,'six deferred attachment declarations');
$settings=$app->make(Edufy\Kernel\Settings\LocalSettingsScopeRegistry::class);$check(count($settings->snapshot()['checks'])===4,'four real local school settings authorizers');
$check($settings->checkFor('class')(null,null,true)===true&&$settings->checkFor('class_subject')(null,null,true)===true,'existing platform short-circuit callbacks active');
foreach($app->make(Edufy\Kernel\Attachments\LocalAttachmentRegistry::class)->snapshot() as $model=>$callbacks){foreach($app->make(Edufy\Kernel\Attachments\LocalAttachmentRegistry::class)->declaration($model)as$kind=>$callback){if($callback!==null){$unavailable('attachment.'.$model.'.'.$kind,$kind==='named_file_references'?'school.files.named_references':'school.files.attachments',$callback);}}}
// Each Contingent machine's pending collaborators remain lazy even for injected closures.
$machineOperations=json_decode(file_get_contents($repository.'/plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/school/fsm-lazy-ledger.json'),true,flags:JSON_THROW_ON_ERROR);
foreach($machineOperations as $entry){
    $name=basename($entry['file'],'.php');$class='Contingent\\Domain\\Fsm\\'.$name;
    foreach(['make','resolve_false','build','new','injected']as$mode){
        $params=array_fill(0,(new ReflectionMethod($class,'__construct'))->getNumberOfParameters(),$witness);
        $machine=match($mode){'make'=>$app->make($class),'resolve_false'=>$resolveWithoutEvents($class),'build'=>$app->build($class),'new'=>new $class,'injected'=>new $class(...$params)};
        $check($effects['constructor']===0,$mode.' ctor pure '.$class);
        if($name==='EnrollmentMachine'){$edge=$machine->transition();$callback=$edge->policy;$args=['actor',[]];}
        else{$edges=$machine->transitions();$edge=$edges[0];$callback=$name==='VettingMachine'?$edge->action:$edge->policy;$args=$name==='VettingMachine'?[[],[]]:['actor',[]];}
        $unavailable('machine.'.$mode.'.'.$name,$entry['operation'],fn()=>$callback(...$args));
    }
}
// Journal admission precedes even the injected resolve() callback, then query/dependency work.
foreach(['make','resolve_false','build','new','injected']as$mode){
    $class=Journal\Domain\Fsm\SubmissionMachine::class;$machine=match($mode){'make'=>$app->make($class),'resolve_false'=>$resolveWithoutEvents($class),'build'=>$app->build($class),'new'=>new $class,'injected'=>new $class($witness,$witness)};
    $edges=$machine->transitions($witness);
    foreach($edges as$edge){if(str_starts_with($edge->name,'submission.review')){$unavailable('submission.'.$mode.'.'.$edge->name,'school.journal.submission.policy',fn()=>($edge->policy)('actor',[]));}if($edge->name==='submission.return'){$unavailable('submission.'.$mode.'.return','school.journal.submission.events',fn()=>($edge->action)([]));}}
    // Pure original guards/policies do not resolve the supplied witness.
    $check(($edges[0]->guard)(['submitted_at'=>'now'])===true&&($edges[0]->policy)('student',['student_id'=>'student'])===true,'submission local guard/policy active '.$mode);
}
$form=(new Contingent\Domain\Fsm\EducationFormMachine)->transitions();$check(($form[0]->guard)(['education_form'=>'distance'],['education_form'=>'full_time'])===true,'local education form guard retained');
$vetting=(new Contingent\Domain\Fsm\VettingMachine)->transitions();$check(($vetting[0]->policy)(null,[])===true,'local vetting system policy retained');$check(($vetting[1]->guard)([],['verdict'=>'allow'])===true,'local prescreen guard retained');
$guard=new Contingent\Domain\Fsm\Guards\VettingGuard($witness,$witness);$check($guard->hasPrescreenVerdict(['verdict'=>'hold'],'hold')&&$guard->hasCaseId(['case_id'=>'case'])&&$guard->matchesHeldCase(['case_id'=>'case'],['case_id'=>'case']),'pure injected vetting guard methods active');$unavailable('vetting.fast_track','school.contingent.vetting.fast_track',fn()=>$guard->canFastTrack([]));
// Real moved school authorization registrations fail before the unavailable Identity declarations load.
foreach([AzGuard\Contracts\PermissionLayer::class,Identity\Contracts\SchoolPermissionReader::class,SchoolOrg\Infrastructure\Authorization\MembershipRoleSource::class]as$abstract){if ($abstract !== Identity\Contracts\SchoolPermissionReader::class) { $unavailable('authorization.make.'.$abstract,'school.identity_account_validation',fn()=>$app->make($abstract)); }$unavailable('authorization.resolve_false.'.$abstract,'school.identity_account_validation',fn()=>$resolveWithoutEvents($abstract));}
foreach([SchoolOrg\Infrastructure\Authorization\MembershipRoleSource::class=>['roles'=>['actor'],'activeStaffUserIds'=>[]],SchoolOrg\Infrastructure\Authorization\MembershipPermissionLayer::class=>['cacheDiscriminator'=>['app']]]as$class=>$methods){foreach(['build','new','injected']as$mode){$params=array_fill(0,(new ReflectionMethod($class,'__construct'))->getNumberOfParameters(),$witness);$object=match($mode){'build'=>$app->build($class),'new'=>new $class,'injected'=>new $class(...$params)};foreach($methods as$method=>$args){$unavailable('authorization.'.$mode.'.'.$class.'::'.$method,'school.identity_account_validation',fn()=>$object->$method(...$args));}}}
foreach(['SchoolOrg\\Contracts\\SchoolOnboarder','SchoolOrg\\Application\\Onboarding\\EnsureSchool']as$class){foreach(['make','resolve_false','build','new','injected']as$mode){if(in_array($mode,['build','new','injected'],true)&&interface_exists($class))continue;$params=array_fill(0,4,$witness);$object=match($mode){'make'=>$app->make($class),'resolve_false'=>$resolveWithoutEvents($class),'build'=>$app->build($class),'new'=>new $class,'injected'=>new $class(...$params)};$unavailable('onboarding.'.$mode.'.'.$class,'school.onboarding.create',fn()=>$object->ensure('actor','country','region','school-key'));$unavailable('onboarding.call.'.$mode.'.'.$class,'school.onboarding.create',fn()=>$app->call([$object,'ensure'],['actorId'=>'actor','countryCode'=>'country','regionCode'=>'region','schoolKey'=>'school-key']));}}
$app->alias(SchoolOrg\Contracts\SchoolOnboarder::class,'school-onboarder-probe');$unavailable('onboarding.alias','school.onboarding.create',fn()=>$app->make('school-onboarder-probe')->ensure('actor','country','region','school-key'));
// Exact seven declaration closure: default Container paths and real owning callers.
$unavailable('permission.default_make_fixed','school.identity_account_validation',fn()=>$app->make(Identity\Contracts\SchoolPermissionReader::class));
foreach(['build','new','injected'] as $mode){
 $class=SchoolOrg\Infrastructure\Authorization\MembershipPermissionReader::class;
 $object=match($mode){'build'=>$app->build($class),'new'=>new $class,'injected'=>new $class($witness,$witness,$witness)};
 $unavailable('permission.'.$mode.'.roleFor','school.identity_account_validation',fn()=>$object->roleFor('actor','app.review'));
 $unavailable('permission.'.$mode.'.actorIdsFor','school.identity_account_validation',fn()=>$object->actorIdsFor('app.review'));
}
$cap='school.identity.parent_relationships';
foreach([
 Identity\Contracts\SchoolMembershipReader::class=>Contingent\Infrastructure\SchoolMembershipEloquentReader::class,
 Identity\Contracts\CrisisStakeholderReader::class=>Contingent\Infrastructure\CrisisStakeholderEloquentReader::class,
] as $abstract=>$class){
 foreach(['make','resolve_false','build','new','injected'] as $mode){
  $params=array_fill(0,(new ReflectionMethod($class,'__construct'))->getNumberOfParameters(),$witness);
  $object=match($mode){'make'=>$app->make($abstract),'resolve_false'=>$resolveWithoutEvents($abstract),'build'=>$app->build($class),'new'=>new $class,'injected'=>new $class(...$params)};
  $check($object instanceof $class,'actual local binding '.$abstract.' '.$mode);
  if($abstract===Identity\Contracts\SchoolMembershipReader::class){
   $unavailable('membership.'.$mode.'.schoolIds',$cap,fn()=>$object->schoolIds('actor'));
   $unavailable('membership.'.$mode.'.inSchool',$cap,fn()=>$object->inSchool('actor','10000000-0000-0000-0000-000000000001'));
  }else{
   foreach([['legal_representative'],['director','legal_representative'],['homeroom_teacher','legal_representative']] as $roles){$unavailable('crisis.'.$mode.'.'.implode('+',$roles),$cap,fn()=>$object->recipientUserIds('student',$roles));}
  }
 }
}
$app->alias(Identity\Contracts\SchoolMembershipReader::class,'school-membership-contract-probe');
$unavailable('membership.actual_alias',$cap,fn()=>$app->make('school-membership-contract-probe')->schoolIds('actor'));
$tenant=$app->make(Platform\Contracts\TenantContext::class);$school='10000000-0000-0000-0000-000000000001';
$nested=$app->make(Journal\Contracts\DisputeResolver::class);
$unavailable('membership.actual_nested_dispute',$cap,fn()=>$tenant->runForSchool($school,fn()=>$nested->authorize('actor','grader','class')));
// The sole membership DTO retains its derived, non-wire-ready semantics.
foreach([[false,false,[],[],false],[true,false,[],[],true],[false,true,[],[],true],[false,false,['unknown_position'],[],true],[false,false,[],['class'],false]] as [$student,$parent,$positions,$homeroom,$expected]){
 $data=new Identity\Contracts\SchoolMembershipData($student,$parent,$positions,$homeroom);$check($data->hasMembership()===$expected,'membership DTO truth table '.json_encode([$student,$parent,$positions,$homeroom]));
}
$closure=json_decode(file_get_contents(__DIR__.'/proposed-closure.json'),true,flags:JSON_THROW_ON_ERROR);
foreach($closure['exports'] as $entry){$class=$entry['class'];$reflection=new ReflectionClass($class);$check($reflection->getFileName()===$stage.'/'.$entry['destination'],'sole exact declaration '.$class);}

// Controlled connection attachment never creates a PDO/DB connection or executes SQL.
$check($app->make('db')->getConnections()===[],'zero boot connection objects');$connection=new Illuminate\Database\Connection(null);$app['events']->dispatch(new Illuminate\Database\Events\ConnectionEstablished($connection));$callbacks=(new ReflectionProperty($connection,'beforeExecutingCallbacks'))->getValue($connection);$check(count($callbacks)===2,'actual Journal and Contingent guards attach on supplied connection');
$console=new App\Runtime\RuntimeConsoleApplication($app,$app['events'],$app->version());
foreach($records as$record){if($record['kind']!=='command'||!str_starts_with($record['id'],'school.command.'))continue;$check($console->has($record['target'])===($role==='console'),'owner command role '.$record['target']);if($role==='console'&&$record['capability']!==null){$command=$console->find($record['target']);$input=[];foreach($command->getDefinition()->getArguments()as$argument){if($argument->isRequired())$input[$argument->getName()]='school';}$unavailable('command.'.$record['target'],$record['capability'],fn()=>$command->run(new Symfony\Component\Console\Input\ArrayInput($input),new Symfony\Component\Console\Output\BufferedOutput));}}
$check(count($migrations)===($role==='console'?6:1),'owner migrations console only plus package technical migration');
$trace=$app->compositionTrace->snapshot($app);$check($trace['schedules']===[],'school schedules explicitly pending checkpoint');
foreach(['Identity','Files','Government','AiCore','Moderation','Billing','Showcase','Notifications','Platform']as$foreign){$check(!is_dir($stage.'/Modules/'.$foreign),'foreign source absent '.$foreign);}
$check($effects===array_fill_keys(array_keys($effects),0)&&$foreignAttempts===[],'all admission effects/autoload zero');
// Local operation witnesses stop before connection acquisition; no PDO, SQL or business data.
$localBoundaries=0;$localCases=[];
$originalDb=$app->make('db');$originalResolver=Illuminate\Database\Eloquent\Model::getConnectionResolver();
$trap=new class($app,$app->make('db.factory'),$localBoundaries) extends Illuminate\Database\DatabaseManager {
 private int $boundaries;
 public function __construct($app,$factory,int &$boundaries){parent::__construct($app,$factory);$this->boundaries=&$boundaries;}
 public function connection($name=null){$this->boundaries++;throw new LogicException('LOCAL_DB_BOUNDARY');}
};
$app->instance('db',$trap);Illuminate\Support\Facades\DB::clearResolvedInstance('db');Illuminate\Database\Eloquent\Model::setConnectionResolver($trap);
$local=static function(string $id,callable $invoke)use(&$localCases,&$localBoundaries,&$foreignAttempts,$check):void{
 $before=$localBoundaries;
 try{$invoke();}catch(LogicException $error){$check($error->getMessage()==='LOCAL_DB_BOUNDARY'&&$localBoundaries===$before+1&&$foreignAttempts===[],$id.' actual local DB boundary, zero foreign autoload');$localCases[$id]=['boundary'=>'connection acquisition stopped before SQL','foreign_autoload_attempts'=>$foreignAttempts];return;}
 $check(false,$id.' actual local query required');
};
try{
 $membership=$app->make(Identity\Contracts\SchoolMembershipReader::class);
 foreach(['activeStaffUserIds','adminDirectorStaffUserIds']as$method){$local('membership.local.'.$method,fn()=>$tenant->runForSchool($school,fn()=>$membership->$method()));}
 $crisis=$app->make(Identity\Contracts\CrisisStakeholderReader::class);
 foreach(['director','homeroom_teacher']as$roleName){$local('crisis.local.'.$roleName,fn()=>$tenant->runForSchool($school,fn()=>$crisis->recipientUserIds('student',[$roleName])));}
 foreach([
 Platform\Contracts\LifecycleSchoolDirectory::class=>SchoolOrg\Infrastructure\Erasure\SchoolLifecycleDirectory::class,
 AiCore\Contracts\HomeworkIntegrityScan::class=>Journal\Infrastructure\Ai\HomeworkIntegrityScanAdapter::class,
 AiCore\Contracts\DictatedBehaviorNotePort::class=>Journal\Infrastructure\Dictation\DictatedBehaviorNoteWriter::class,
 ]as$abstract=>$class){
  foreach(['make','resolve_false','build','new']as$mode){
   $object=match($mode){'make'=>$app->make($abstract),'resolve_false'=>$resolveWithoutEvents($abstract),'build'=>$app->build($class),'new'=>$abstract===AiCore\Contracts\HomeworkIntegrityScan::class?new $class($tenant):new $class};
   $check($object instanceof $class,'actual closed binding '.$abstract.' '.$mode);
   if($abstract===Platform\Contracts\LifecycleSchoolDirectory::class){$generator=$object->schoolIds();$check($generator instanceof Generator,'directory pure generator creation '.$mode);$local('directory.'.$mode.'.iterate',fn()=>$generator->rewind());}
   elseif($abstract===AiCore\Contracts\HomeworkIntegrityScan::class){foreach(['returnedSubmissionIdsMissingMark','brokenAiConfirmedMarkIds','aiConfirmedMarksWithTask','returnedSubmissionsWithTask']as$method){$local('homework.'.$mode.'.'.$method,fn()=>$tenant->runForSchool($school,fn()=>$object->$method()));}}
   else{$local('dictation.'.$mode.'.insert',fn()=>$tenant->runForSchool($school,fn()=>$object->insert($school,'student','author','praise','text','task')));}
  }
 }
}finally{$app->instance('db',$originalDb);Illuminate\Support\Facades\DB::clearResolvedInstance('db');Illuminate\Database\Eloquent\Model::setConnectionResolver($originalResolver);}
$check($originalDb->getConnections()===[],'zero actual database connections after local witnesses');

$result=['status'=>'bounded_school_checkpoint_passed_full_source_pending','process'=>$role,'checks'=>$checks,'cases'=>$cases,'effects'=>$effects,'foreign_autoload_attempts'=>$foreignAttempts,'local_boundary_cases'=>$localCases,'local_boundary_count'=>$localBoundaries,'trace'=>$trace,'php'=>PHP_VERSION,'laravel'=>$app->version(),'scope_limits'=>['whole source gate pending','other declaration ports pending','full S3 pending','root schedules pending','production final artifact/cold-cached matrix pending','local SQL guard execution untested']];file_put_contents(__DIR__.'/probe-'.$role.'.json',json_encode($result,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n");echo json_encode(['status'=>$result['status'],'process'=>$role,'checks'=>$checks,'cases'=>count($cases)]),"\n";
