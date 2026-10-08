<?php

declare(strict_types=1);

// Bounded in-memory owner proof; this is not a final artifact/matrix bootstrap.
$repository = '/app';
$stage = '/app/plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/school/probe-tree';
$role = $argv[1] ?? 'http';
require $stage.'/vendor/composer/ClassLoader.php';
$loader = new Composer\Autoload\ClassLoader;
foreach (require $repository.'/vendor/composer/autoload_psr4.php' as $prefix => $paths) {
    foreach ($paths as $path) {
        $mapped = $stage.substr($path, strlen($repository));
        if (is_dir($mapped) && str_starts_with($path, $repository.'/vendor/')) {
            $loader->addPsr4($prefix, $mapped);
        }
    }
}
$loader->addPsr4('SchoolOrg\\', $stage.'/Modules/SchoolOrg/src');
foreach (['SchoolOrg','Contingent','Timetable','Journal','Analytics'] as $module) { $loader->addPsr4($module.'\\', $stage.'/Modules/'.$module.'/src'); $loader->addPsr4($module.'\\Database\\Factories\\', $stage.'/Modules/'.$module.'/database/factories'); }
$loader->addPsr4('App\\Runtime\\', $stage.'/app/Runtime');
$loader->addClassMap(['Composer\\InstalledVersions' => $stage.'/vendor/composer/InstalledVersions.php']);
$kernel = json_decode(file_get_contents($repository.'/architecture/manifests/kernel.json'), true, flags: JSON_THROW_ON_ERROR);
foreach ($kernel['files'] as $entry) {
    $loader->addClassMap([$entry['class'] => $stage.'/'.$entry['source']['path']]);
}
foreach (json_decode(file_get_contents($repository.'/architecture/manifests/contracts.json'), true, flags: JSON_THROW_ON_ERROR)['contracts'] as $entry) {
    if (in_array('school', $entry['consumers'], true)) {
        $loader->addClassMap([$entry['class'] => $stage.'/'.$entry['source']['path']]);
    }
}
foreach (require $repository.'/vendor/composer/autoload_classmap.php' as $class => $file) {
    $mapped = $stage.substr($file, strlen($repository));
    if (is_file($mapped)) { $loader->addClassMap([$class => $mapped]); }
}
$loader->register();
foreach (require $repository.'/vendor/composer/autoload_files.php' as $file) {
    $mapped = $stage.substr($file, strlen($repository));
    if (is_file($mapped)) {
        require_once $mapped;
    }
}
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
$files = json_decode(file_get_contents('/app/plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/school/probe-tree-receipt.json'), true, flags: JSON_THROW_ON_ERROR)['files'];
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
if (($argv[2] ?? null) === 'foreign-interface-gap') {
    try { $app->make(Identity\Contracts\SchoolPermissionReader::class); } catch (LogicException $error) { echo json_encode(['status' => 'known_pending_declaration_admission_gap', 'message' => $error->getMessage(), 'foreign_autoload_attempts' => $foreignAttempts]), "\n"; exit(1); }
    throw new RuntimeException('Expected unresolved foreign interface challenge');
}
$witness=static function()use(&$effects):never{$effects['constructor']++;throw new LogicException('Collaborator resolved before admission');};
// Actual metadata consists of real models, policies and original NamedTransition objects.
$fsm=$app->make(Platform\Infrastructure\StateMachine\StateMachineRegistry::class);
$snapshot=$fsm->snapshot();$check(count($snapshot['subjects'])===11,'eleven actual FSM subjects');
$baseline=json_decode(file_get_contents('/app/plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/school/topology-baseline.json'),true,flags:JSON_THROW_ON_ERROR);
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
$machineOperations=json_decode(file_get_contents('/app/plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/school/fsm-lazy-ledger.json'),true,flags:JSON_THROW_ON_ERROR);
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
// Controlled connection attachment never creates a PDO/DB connection or executes SQL.
$check($app->make('db')->getConnections()===[],'zero boot connection objects');$connection=new Illuminate\Database\Connection(null);$app['events']->dispatch(new Illuminate\Database\Events\ConnectionEstablished($connection));$callbacks=(new ReflectionProperty($connection,'beforeExecutingCallbacks'))->getValue($connection);$check(count($callbacks)===2,'actual Journal and Contingent guards attach on supplied connection');
$console=new App\Runtime\RuntimeConsoleApplication($app,$app['events'],$app->version());
foreach($records as$record){if($record['kind']!=='command'||!str_starts_with($record['id'],'school.command.'))continue;$check($console->has($record['target'])===($role==='console'),'owner command role '.$record['target']);if($role==='console'&&$record['capability']!==null){$command=$console->find($record['target']);$input=[];foreach($command->getDefinition()->getArguments()as$argument){if($argument->isRequired())$input[$argument->getName()]='school';}$unavailable('command.'.$record['target'],$record['capability'],fn()=>$command->run(new Symfony\Component\Console\Input\ArrayInput($input),new Symfony\Component\Console\Output\BufferedOutput));}}
$check(count($migrations)===($role==='console'?6:1),'owner migrations console only plus package technical migration');
$trace=$app->compositionTrace->snapshot($app);$check($trace['schedules']===[],'school schedules explicitly pending checkpoint');
foreach(['Identity','Files','Government','AiCore','Moderation','Billing','Showcase','Notifications','Platform']as$foreign){$check(!is_dir($stage.'/Modules/'.$foreign),'foreign source absent '.$foreign);}
$check($effects===array_fill_keys(array_keys($effects),0)&&$foreignAttempts===[],'all admission effects/autoload zero');
$result=['status'=>'bounded_school_checkpoint_passed_full_source_pending','process'=>$role,'checks'=>$checks,'cases'=>$cases,'effects'=>$effects,'foreign_autoload_attempts'=>$foreignAttempts,'trace'=>$trace,'php'=>PHP_VERSION,'laravel'=>$app->version(),'scope_limits'=>['whole source gate pending','declaration ports pending','full S3 pending','root schedules pending','production final artifact/cold-cached matrix pending','local SQL guard execution untested']];file_put_contents(__DIR__.'/probe-'.$role.'.json',json_encode($result,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n");echo json_encode(['status'=>$result['status'],'process'=>$role,'checks'=>$checks,'cases'=>count($cases)]),"\n";
