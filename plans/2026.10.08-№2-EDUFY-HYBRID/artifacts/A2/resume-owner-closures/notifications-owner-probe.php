<?php
declare(strict_types=1);
$root=dirname(__DIR__,5);
if(!is_dir($root.'/Modules/Notifications'))throw new RuntimeException('Wrong project root');
$foreign=[];$orm=[];$allowed=0;
$map=require $root.'/vendor/composer/autoload_psr4.php';
spl_autoload_register(static function(string$class)use($root,$map,&$foreign,&$orm,&$allowed){
    if(str_starts_with($class,'Notifications\\Domain\\Models\\')){$orm[]=$class;throw new RuntimeException('ORM_BOUNDARY');}
    $exact=['Contingent\\Contracts\\TransferNotifier'=>$root.'/packages/contracts/school/src/TransferNotifier.php'];
    if(isset($exact[$class])){require$exact[$class];++$allowed;return;}
    if(str_starts_with($class,'App\\Runtime\\')){if(!in_array($class,['App\\Runtime\\RuntimeSelection','App\\Runtime\\CompositionManifest','App\\Runtime\\CapabilityUnavailable'],true))throw new RuntimeException('Unadmitted runtime class '.$class);require$root.'/app/Runtime/'.substr($class,12).'.php';++$allowed;return;}
    if(str_starts_with($class,'Notifications\\')){
        $name=substr($class,14);$p=$root.'/Modules/Notifications/src/'.str_replace('\\','/',$name).'.php';
        if(!is_file($p)&&str_starts_with($name,'Contracts\\'))$p=$root.'/packages/contracts/notifications/src/'.substr($name,10).'.php';
        if(!is_file($p))throw new RuntimeException('Missing owner class '.$class);require$p;++$allowed;return;
    }
    if(str_starts_with($class,'Platform\\')){$p=$root.'/packages/kernel/src/'.str_replace('\\','/',$class).'.php';if(is_file($p)){require$p;++$allowed;return;}}
    $prefix=explode('\\',$class)[0];if(is_dir($root.'/Modules/'.$prefix)){$foreign[]=$class;throw new RuntimeException('FOREIGN_AUTOLOAD');}
    foreach($map as$namespace=>$dirs){if(!str_starts_with($class,$namespace))continue;foreach($dirs as$dir){if(!str_starts_with($dir,$root.'/vendor/'))continue;$p=$dir.'/'.str_replace('\\','/',substr($class,strlen($namespace))).'.php';if(is_file($p)){require$p;++$allowed;return;}}}
});
$container=new Illuminate\Container\Container;
function app(?string$abstract=null):mixed{global$container;return$abstract===null?$container:$container->make($abstract);}
$evidence=$root.'/plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/resume-owner-closures';
$capabilities=json_decode(file_get_contents($evidence.'/notifications-capabilities-proposal.json'),true,flags:JSON_THROW_ON_ERROR);
$selection=new App\Runtime\RuntimeSelection(['runtime'=>'notifications','process'=>'http','composition'=>['capabilities'=>$capabilities,'profiles'=>['notifications'=>['modules'=>['Notifications'],'processes'=>['http'=>[]]]]]]);
$container->instance(App\Runtime\CompositionManifest::class,new App\Runtime\CompositionManifest($selection));
$at=new DateTimeImmutable('2026-10-09T00:00:00Z');$id='00000000-0000-4000-8000-000000000001';$school='00000000-0000-4000-8000-000000000002';$category=new Notifications\Contracts\CategoryKey('enrollment');$event=new Platform\Contracts\EventEnvelopeData($id,'enrollment.closed',1,$at,$school,['type'=>'system','id'=>null],['student_id'=>$id,'user_id'=>$id]);$definition=new Notifications\Contracts\CategoryDefinition($category,[Notifications\Contracts\NotificationChannel::InApp],'probe');
$methods=[
 ['Notifications\\Application\\Notify','notify',[$id,$category,[],$school],'notifications.delivery.send'],
 ['Notifications\\Application\\Notify','notifyRecipients',[[$id],[],$school],'notifications.delivery.transfer'],
 ['Notifications\\Application\\Notify','deferParentNotification',[$id,$school,$category,[],$at,'mark',$id],'notifications.delivery.parent'],
 ['Notifications\\Application\\Notify','enqueueDigest',[$id,$school,$id,$at,$at,$at,[]],'notifications.digest.enqueue'],
 ['Notifications\\Application\\Notify','sweepDigestIntents',[],'notifications.digest.relay'],
 ['Notifications\\Infrastructure\\TransferNotifier','notifyRecipients',[[$id],[],$school],'notifications.delivery.transfer'],
 ['Notifications\\Application\\Digest\\DigestJob','run',[$at],'notifications.digest.prepare'],
 ['Notifications\\Application\\Routing\\ResolveRecipients','resolve',[$event,['audience'=>'user','category'=>'enrollment']],'notifications.recipients.resolve'],
 ['Notifications\\Application\\Routing\\ResolveRecipients','potentialParentIds',[$event,['audience'=>'student','category'=>'enrollment']],'notifications.recipients.school_audience'],
 ['Notifications\\Infrastructure\\Listeners\\RouteDomainEventListener','handle',[$event],'notifications.events.route'],
 ['Notifications\\Application\\Categories\\RegisterModuleCategories','register',[],'notifications.categories.synchronize'],
 ['Notifications\\Application\\Categories\\ModuleIdentity','caller',[],'notifications.categories.producer_identity'],
 ['Notifications\\Application\\Categories\\ModuleIdentity','shortFor',['Contingent'],'notifications.categories.producer_identity'],
 ['Notifications\\Application\\Categories\\DatabaseCategoryRegistry','register',[$definition],'notifications.categories.synchronize'],
 ['Notifications\\Application\\RecipientSettings','resolve',['ntf.digest_jitter',$id],'notifications.settings.recipient'],
 ['Notifications\\Application\\RecipientSettings','integer',['ntf.digest_jitter',$id],'notifications.settings.recipient'],
 ['Notifications\\Application\\ResolveCrisisRecipients','resolve',[],'notifications.settings.crisis'],
 ['Notifications\\Infrastructure\\Erasure\\NotificationErasureHandler','erase',[$id],'notifications.lifecycle.erase'],
 ['Notifications\\Infrastructure\\Detectors\\DigestFlagWriterDetector','violatingFiles',[],'notifications.detectors.source_audit'],
];
$results=[];
foreach($methods as[$class,$method,$args,$expected])foreach(['new','build']as$mode){$before=count($foreign);$beforeOrm=count($orm);$object=$mode==='new'?new$class:$container->build($class);try{$object->$method(...$args);throw new RuntimeException('Unavailable body succeeded');}catch(App\Runtime\CapabilityUnavailable$e){if($e->operation!==$expected||$e->envelope()['error']['reason']!==$capabilities[$expected]['reason'])throw new RuntimeException('Wrong unavailable envelope');}if(count($foreign)!==$before||count($orm)!==$beforeOrm)throw new RuntimeException('Effects before admission');$results[]=['class'=>$class,'method'=>$method,'construction'=>$mode,'operation'=>$expected,'foreign'=>0,'orm'=>0];}
foreach(['Notifications\\Presentation\\Console\\SendDigestCommand'=>'notifications.digest.prepare','Notifications\\Presentation\\Console\\RelayNotificationDeliveryIntentsCommand'=>'notifications.digest.relay']as$class=>$expected){$object=new$class;try{$container->call([$object,'handle']);throw new RuntimeException('Command succeeded');}catch(App\Runtime\CapabilityUnavailable$e){if($e->operation!==$expected)throw new RuntimeException('Wrong command unavailable');}$results[]=['class'=>$class,'method'=>'handle','construction'=>'BoundMethod','operation'=>$expected];}
$recipients=new Notifications\Application\Routing\ResolveRecipients;
foreach(['user','user_if_present','club_vetting','crisis','billing','school_admin','enrollment_decision']as$audience)if($recipients->potentialParentIds($event,['audience'=>$audience])!==[])throw new RuntimeException('Local audience branch changed');
$producer=new Notifications\Application\Categories\TrustedNotificationProducer;try{$producer->forEvent($event,static function(){throw new RuntimeException('Unauthorized operation ran');});throw new RuntimeException('Unauthorized producer succeeded');}catch(LogicException$e){if(!str_contains($e->getMessage(),'Only the domain-event adapter'))throw$e;}
$notification=new Notifications\Contracts\NotificationData($id,$at,$id,'enrollment',[],$school);$delivery=new Notifications\Contracts\NotificationDeliveryData($notification,'delivery-key');
foreach(['Push','Email','Sms']as$name){$channel=constant(Notifications\Contracts\NotificationChannel::class.'::'.$name);$driver=new Notifications\Infrastructure\Channels\UnconfiguredChannelDriver($channel);if($driver->channel()!==$channel)throw new RuntimeException('Channel identity changed');try{$driver->deliver($delivery);throw new RuntimeException('External driver succeeded');}catch(App\Runtime\CapabilityUnavailable$e){if($e->operation!=='notifications.channels.'.$channel->value)throw new RuntimeException('Wrong channel capability');}}
if((new Notifications\Infrastructure\Channels\InAppChannelDriver)->deliver($delivery)!=='delivery-key')throw new RuntimeException('Local InApp changed');
$policy = new Notifications\Infrastructure\Lifecycle\NotificationRetentionPolicy;
if ($policy->model() !== Notifications\Domain\Models\Notification::class || $policy->mechanism() !== 'detach-drop' || $policy->settingKey() !== 'ntf.retention_days' || $policy->guards() !== ['effective_retention', 'crisis_retention_floor']) throw new RuntimeException('Retention metadata changed');
foreach (['new', 'build'] as $mode) {
    $policy = $mode === 'new' ? new Notifications\Infrastructure\Lifecycle\NotificationRetentionPolicy : $container->build(Notifications\Infrastructure\Lifecycle\NotificationRetentionPolicy::class);
    try { $policy->purge(new Carbon\CarbonImmutable('2026-10-09T00:00:00Z')); throw new RuntimeException('Purge succeeded'); }
    catch (App\Runtime\CapabilityUnavailable $e) { if ($e->operation !== 'notifications.lifecycle.purge') throw new RuntimeException('Wrong purge capability'); }
    $results[] = ['class' => $policy::class, 'method' => 'purge', 'construction' => $mode, 'operation' => 'notifications.lifecycle.purge'];
}
$localRegistry = new class implements Notifications\Contracts\CategoryRegistry {
    public bool $crisis = false;
    public function register(Notifications\Contracts\CategoryDefinition $definition): void { throw new RuntimeException('Registry write attempted'); }
    public function definition(Notifications\Contracts\NotificationCategory|Notifications\Contracts\CategoryKey $category): Notifications\Contracts\CategoryDefinition {
        return new Notifications\Contracts\CategoryDefinition(new Notifications\Contracts\CategoryKey('enrollment'), [Notifications\Contracts\NotificationChannel::InApp], 'bounded metadata fixture', isCrisisFloor: $this->crisis);
    }
    public function assertEmitter(Notifications\Contracts\NotificationCategory|Notifications\Contracts\CategoryKey $category, string $moduleShort): void { throw new RuntimeException('Unexpected emitter query'); }
};
$container->instance(Notifications\Contracts\CategoryRegistry::class, $localRegistry);
$allowlist = new Notifications\Infrastructure\Policy\ChannelAllowlist;
if ($allowlist->allows($category, Notifications\Contracts\NotificationChannel::Push, $school) !== false) throw new RuntimeException('Local disallowed channel branch changed');
$localRegistry->crisis = true;
if ($allowlist->allows($category, Notifications\Contracts\NotificationChannel::InApp, $school) !== true) throw new RuntimeException('Local crisis InApp branch changed');
$localRegistry->crisis = false;
try { $allowlist->allows($category, Notifications\Contracts\NotificationChannel::InApp, $school); throw new RuntimeException('Settings branch succeeded'); }
catch (App\Runtime\CapabilityUnavailable $e) { if ($e->operation !== 'notifications.settings.channel') throw new RuntimeException('Wrong settings branch'); }
if ($foreign !== [] || $orm !== []) throw new RuntimeException('Probe crossed foreign/ORM boundary');
echo json_encode(['php'=>PHP_VERSION,'result'=>'bounded_owner_guards_pass','cases'=>$results,'local_parent_branches'=>7,'producer_caller_denial'=>true,'retention_metadata_preserved'=>true,'allowlist_local_branches'=>2,'external_channels'=>3,'inapp_key_preserved'=>true,'foreign_autoload'=>$foreign,'orm_attempts'=>$orm,'allowed_declaration_loads'=>$allowed,'product_boot'=>false],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR)."\n";
