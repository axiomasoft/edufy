<?php
declare(strict_types=1);
require dirname(__DIR__,5)."/vendor/autoload.php";
use Illuminate\Container\Container;
final class NDStop extends RuntimeException {}
final class NDCorrectionDatabaseCategoryRegistry { public function __construct(public \Notifications\Application\Categories\ModuleIdentity|false|null $identity = null) {} }
final class NDCorrectionModuleIdentity { public function __construct(public \Platform\Contracts\ModuleCatalog|false|null $modules = null) {} }
final class NDCorrectionRegisterModuleCategories { public function __construct(public \Platform\Contracts\ModuleCatalog|false|null $modules = null, public \Notifications\Contracts\CategoryRegistry|false|null $registry = null) {} }
final class NDCorrectionTrustedNotificationProducer { public function __construct(public \Notifications\Application\Categories\ModuleIdentity|false|null $identity = null, public \Platform\Contracts\EventRegistry|false|null $events = null) {} }
final class NDCorrectionDigestJob { public function __construct(public \Notifications\Application\Digest\DeterministicJitter|false|null $jitter = null, public \Platform\Contracts\TenantContext|false|null $tenant = null, public \Notifications\Contracts\NotificationBus|false|null $notifications = null, public \Notifications\Contracts\PreferenceResolver|false|null $preferences = null, public \Notifications\Application\RecipientSettings|false|null $recipientSettings = null, public \Identity\Contracts\AccountReader|false|null $accounts = null, public \Notifications\Infrastructure\Policy\ChannelAllowlist|false|null $allowlist = null, public \Platform\Contracts\LifecycleSchoolDirectory|false|null $schools = null) {} }
final class NDCorrectionNotify { public function __construct(public \Notifications\Contracts\PreferenceResolver|false|null $preferences = null, public \Notifications\Infrastructure\Policy\ChannelAllowlist|false|null $allowlist = null, public \Platform\Contracts\TenantContext|false|null $tenant = null, public \Platform\Contracts\AuditPort|false|null $audit = null, public \Journal\Contracts\ParentVisibility|false|null $visibility = null, public array $drivers = [], public \Identity\Contracts\AccountReader|false|null $accounts = null, public \Notifications\Application\RecipientSettings|false|null $recipientSettings = null, public \Notifications\Contracts\NotificationProducer|false|null $producer = null) {} }
final class NDCorrectionRecipientSettings { public function __construct(public \Platform\Contracts\SettingsPort|false|null $settings = null, public \Platform\Contracts\TenantContext|false|null $tenant = null, public \Identity\Contracts\SchoolMembershipReader|false|null $memberships = null) {} }
final class NDCorrectionResolveCrisisRecipients { public function __construct(public \Platform\Contracts\SettingsPort|false|null $settings = null) {} }
final class NDCorrectionResolveRecipients { public function __construct(public \Identity\Contracts\ParentRelationshipReader|false|null $parents = null, public \Journal\Contracts\NotificationAudienceReader|false|null $audience = null, public \Journal\Contracts\ParentVisibility|false|null $visibility = null, public \Notifications\Application\ResolveCrisisRecipients|false|null $crisisRoles = null, public \Identity\Contracts\CrisisStakeholderReader|false|null $crisisStakeholders = null, public \Clubs\Contracts\ClubVettingAudienceReader|false|null $clubVetting = null, public \Identity\Contracts\AccountReader|false|null $accounts = null, public \Identity\Contracts\SchoolMembershipReader|false|null $memberships = null) {} }
final class NDCorrectionNotificationErasureHandler { public function __construct(public \Platform\Contracts\DataLifecycleRegistry|false|null $registry = null) {} }
final class NDCorrectionNotificationRetentionPolicy { public function __construct(public \Platform\Contracts\PartitionRetentionPort|false|null $partitions = null, public \Platform\Contracts\RetentionDays|false|null $retention = null, public \Platform\Contracts\TenantContext|false|null $tenant = null) {} }
final class NDCorrectionRouteDomainEventListener { public function __construct(public \Notifications\Application\Routing\EventRoutingRegistry|false|null $routing = null, public \Notifications\Application\Routing\ResolveRecipients|false|null $recipients = null, public \Notifications\Contracts\NotificationBus|false|null $notifications = null, public \Journal\Contracts\NotificationAudienceReader|false|null $audience = null) {} }
final class NDCorrectionChannelAllowlist { public function __construct(public \Platform\Contracts\SettingsPort|false|null $settings = null) {} }
final class NDCorrectionTransferNotifier { public function __construct(public \Illuminate\Contracts\Container\Container|false|null $container = null) {} }
final class NDCorrectionRelayNotificationDeliveryIntentsCommand { public function handle(\Notifications\Contracts\NotificationBus|false|null $notifications = null): int { if (isset($GLOBALS["ND_named_expected"]) && $notifications !== $GLOBALS["ND_named_expected"]) throw new LogicException("Named identity lost"); throw new NDStop("body_admission"); } }
final class NDCorrectionSendDigestCommand { public function handle(\Notifications\Application\Digest\DigestJob|false|null $job = null): int { if (isset($GLOBALS["ND_named_expected"]) && $job !== $GLOBALS["ND_named_expected"]) throw new LogicException("Named identity lost"); throw new NDStop("body_admission"); } }
$rows=[]; $effects=0; $autoload=[]; spl_autoload_register(function(string $class) use (&$autoload): void { $autoload[]=$class; }, true, true);
$map=json_decode(file_get_contents(__DIR__."/parameter-map.json"),true,512,JSON_THROW_ON_ERROR);
foreach ($map['signatures'] as $sig) {
    $class=$sig['fixture_class'];
    foreach (['unbound','bound','contextual'] as $mode) {
        $c=new Container; $effects=0; $before=count($autoload);
        foreach ($sig['fixture_parameters'] as $p) { if ($p['existing_fqn']==='array') continue;
            $factory=function() use (&$effects): never { ++$effects; throw new NDStop('early_resolution'); };
            if ($mode==='bound') $c->bind($p['existing_fqn'],$factory);
            if ($mode==='contextual') $c->when($class)->needs($p['existing_fqn'])->give($factory);
        }
        if ($sig['method']==='__construct') {
            $o=$c->build($class);
            foreach ($sig['fixture_parameters'] as $p) if ($o->{$p['name']}!==($p['existing_fqn']==='array'?[]:null)) throw new LogicException('Lost lazy default');
            $rows[]=['case'=>$class.'.build.'.$mode,'effects'=>$effects,'autoload_attempts'=>array_slice($autoload,$before),'default_values_preserved'=>true];
        } else {
            try {$c->call([new $class,'handle']); throw new LogicException('No admission');} catch(NDStop $e) {
                if ($e->getMessage()!=='body_admission') throw $e;
                $rows[]=['case'=>$class.'.BoundMethod.'.$mode,'effects'=>$effects,'autoload_attempts'=>array_slice($autoload,$before),'envelope'=>$e->getMessage()];
            }
        }
        if ($effects!==0 || array_filter(array_slice($autoload,$before), fn(string $f): bool => in_array(explode(chr(92), $f)[0], ['Identity','Journal','Clubs','Platform','Notifications'], true))) throw new LogicException('Eager real-type resolution/foreign autoload: '.json_encode(end($rows)));
    }
}
// Exact named real collaborator and array injection in actual proposed constructor shapes.
$c=new Container; $jitter=new Notifications\Application\Digest\DeterministicJitter;
$o=$c->make(NDCorrectionDigestJob::class,['jitter'=>$jitter]);
if ($o->jitter!==$jitter) throw new LogicException('Lost named jitter');
$rows[]=['case'=>'DigestJob.named_real_jitter','identity_preserved'=>true];
$drivers=['inapp'=>new Notifications\Infrastructure\Channels\InAppChannelDriver];
$o=$c->make(NDCorrectionNotify::class,['drivers'=>$drivers]);
if ($o->drivers!==$drivers) throw new LogicException('Lost named driver map');
$rows[]=['case'=>'Notify.named_real_driver_map','identity_preserved'=>true];
$container=new Container; $o=$c->make(NDCorrectionTransferNotifier::class,['container'=>$container]);
if ($o->container!==$container) throw new LogicException('Lost named real container');
$rows[]=['case'=>'TransferNotifier.named_real_container','identity_preserved'=>true];
// Actual real command collaborator, supplied without invoking its original constructor.
$job=(new ReflectionClass(Notifications\Application\Digest\DigestJob::class))->newInstanceWithoutConstructor();
$GLOBALS['ND_named_expected']=$job;
try {$c->call([new NDCorrectionSendDigestCommand,'handle'],['job'=>$job]);} catch(NDStop $e) { if($e->getMessage()!=='body_admission') throw $e; $rows[]=['case'=>'SendDigestCommand.named_actual_DigestJob','identity_accepted'=>true]; }
unset($GLOBALS['ND_named_expected']);
$operations=json_decode(file_get_contents(__DIR__."/capability-map.json"),true,512,JSON_THROW_ON_ERROR);
$capabilities=[]; foreach($operations['capabilities'] as $entry) $capabilities[$entry['capability']]=['available'=>false,'owner'=>$entry['owner'],'reason'=>$entry['reason']];
$manifest=new App\Runtime\CompositionManifest(new App\Runtime\RuntimeSelection(['runtime'=>'notifications','composition'=>['capabilities'=>$capabilities]]));
class_exists(App\Runtime\CapabilityUnavailable::class);
$expected=[]; foreach($operations['capabilities'] as $op) $expected[$op['capability']]=$op['expected'];
$defaultMap=json_decode(file_get_contents(__DIR__."/default-map.json"),true,512,JSON_THROW_ON_ERROR);
foreach($defaultMap['defaults'] as $entry) {
    foreach(['exact','alias','contextual'] as $mode) {
        $c=new Container; $effects=0; $before=count($autoload); $target=$entry['target']; $lookup=$target;
        $factory=function() use (&$effects): never {++$effects; throw new LogicException('Foreign/default factory ran');};
        $c->bind($target,$factory);
        if($mode==='alias') {$lookup='nd.alias'; $c->alias($target,$lookup);}
        if($mode==='contextual') { $host='NDGuardContext'.str_replace('-', '', $entry['id']); eval('final class '.$host.' { public function __construct(public '.chr(92).$target.' $dependency) {} }'); $c->when($host)->needs($target)->give($factory); }
        $c->beforeResolving(function(string $abstract) use ($target,$entry,$manifest): void {if($abstract===$target) $manifest->requireCapability($entry['capability']);});
        $c->beforeResolving('NDNeverKnownTypedCallback',function(): never {throw new LogicException('Typed callback ran');});
        try {if($mode==='contextual') $c->build($host); else $c->make($lookup); throw new LogicException('No unavailable');} catch(App\Runtime\CapabilityUnavailable $e) {
            if($e->operation!==$entry['capability']) throw new LogicException('Wrong operation');
            if($e->envelope()!==$expected[$entry['capability']]) throw new LogicException('Wrong envelope');
            if($effects!==0 || count($autoload)!==$before) throw new LogicException('Effect before admission');
            $rows[]=['case'=>$entry['id'].'.guard.'.$mode,'effects'=>$effects,'autoload_attempts'=>[],'envelope'=>$e->envelope(),'contextual_rule'=> $mode==='contextual'?'real contextual NamedType host build reaches target global gate before contextual factory':null];
        }
    }
}
echo json_encode(['status'=>'exact_real_type_signature_mechanism_only_not_owner_execution' ,'php'=>PHP_VERSION,'case_count'=>count($rows),'cases'=>$rows,'database'=>false,'network'=>false,'provider_invoked'=>false],JSON_THROW_ON_ERROR).PHP_EOL;
