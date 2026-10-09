<?php
declare(strict_types=1);
require dirname(__DIR__,5).'/vendor/autoload.php';
use Illuminate\Container\Container;
final class NDRPrimitiveEarlyEffect extends RuntimeException {}
final readonly class NDRNotify {
 public function __construct(private \Notifications\Contracts\PreferenceResolver|false|null $preferences=null,private \Notifications\Infrastructure\Policy\ChannelAllowlist|false|null $allowlist=null,private \Platform\Contracts\TenantContext|false|null $tenant=null,private \Platform\Contracts\AuditPort|false|null $audit=null,private \Journal\Contracts\ParentVisibility|false|null $visibility=null,private array $drivers=[],private \Identity\Contracts\AccountReader|false|null $accounts=null,private \Notifications\Application\RecipientSettings|false|null $recipientSettings=null,private \Notifications\Contracts\NotificationProducer|false|null $producer=null) {}
 public function admit(): void {$GLOBALS['ndr_body']++;$GLOBALS['ndr_manifest']->requireCapability('notifications.delivery.send');}
}
final readonly class NDRTransfer {
 public function __construct(private \Illuminate\Contracts\Container\Container|false|null $container=null) {}
 public function admit(): void {$GLOBALS['ndr_body']++;$GLOBALS['ndr_manifest']->requireCapability('notifications.delivery.transfer');}
}
$capabilities=[];
foreach(json_decode(file_get_contents(dirname(__DIR__).'/notifications-detail-correction/capability-map.json'),true,512,JSON_THROW_ON_ERROR)['capabilities'] as $entry) $capabilities[$entry['capability']]=['available'=>false,'owner'=>$entry['owner'],'reason'=>$entry['reason']];
$GLOBALS['ndr_manifest']=new App\Runtime\CompositionManifest(new App\Runtime\RuntimeSelection(['runtime'=>'notifications','composition'=>['capabilities'=>$capabilities]]));
class_exists(App\Runtime\CapabilityUnavailable::class);
$rows=[];$foreign=[];
spl_autoload_register(function(string $name) use (&$foreign):void {if(in_array(explode(chr(92),$name)[0],['Identity','Journal','Clubs','Platform','Notifications'],true))$foreign[]=$name;},true,true);
function runCase(string $id,string $shape,string $mode,bool $guard,bool $expectedEarly):void {
 global $rows,$foreign;
 $c=new Container;$effects=0;$before=count($foreign);$GLOBALS['ndr_body']=0;
 $class=$shape==='notify'?NDRNotify::class:NDRTransfer::class;
 $factory=function()use(&$effects):never {++$effects;throw new NDRPrimitiveEarlyEffect('contextual_parameter_factory_before_admission');};
 if($mode==='typed')$c->when($class)->needs(Identity\Contracts\AccountReader::class)->give($factory);
 if($mode==='drivers')$c->when($class)->needs('$drivers')->give($factory);
 if($mode==='accounts')$c->when($class)->needs('$accounts')->give($factory);
 if($mode==='container')$c->when($class)->needs('$container')->give($factory);
 $cap=$shape==='notify'?'notifications.delivery.send':'notifications.delivery.transfer';
 if($guard)$c->beforeResolving(function(string $abstract)use($class,$cap):void {if($abstract===$class)$GLOBALS['ndr_manifest']->requireCapability($cap);});
 $outcome=null;$identity=null;
 try {
  if($mode==='supplied_makeWith') {$o=$c->makeWith($class,['container'=>$c]);$identity=(new ReflectionProperty($o,'container'))->getValue($o)===$c;}
  elseif($mode==='supplied_new') {$o=new NDRTransfer(container:$c);$identity=(new ReflectionProperty($o,'container'))->getValue($o)===$c;}
  elseif($guard)$o=$c->makeWith($class,[]);
  else $o=$c->build($class);
  $o->admit();throw new LogicException('Missing expected denial');
 }catch(NDRPrimitiveEarlyEffect $e){$outcome='early_contextual_parameter_factory';}
 catch(App\Runtime\CapabilityUnavailable $e){if($e->operation!==$cap)throw new LogicException('Wrong capability');$outcome=$e->envelope();}
 if($effects!==($expectedEarly?1:0)||($expectedEarly&&$GLOBALS['ndr_body']!==0)||(!$expectedEarly&&$GLOBALS['ndr_body']!==($guard?0:1))||count($foreign)!==$before||($identity===false))throw new LogicException('Unexpected mechanism result '.$id);
 $rows[]=['case'=>$id,'contextual_key'=>$mode,'resolution_factory_effects'=>$effects,'body_admission_calls'=>$GLOBALS['ndr_body'],'foreign_autoload'=>array_slice($foreign,$before),'outcome'=>$outcome,'named_real_identity_preserved'=>$identity,'regression_counterexample'=>$expectedEarly];
}
runCase('Notify.build.unbound','notify','unbound',false,false);
runCase('Notify.build.typed_contextual','notify','typed',false,false);
runCase('Notify.build.contextual_dollar_drivers','notify','drivers',false,true);
runCase('Notify.build.contextual_dollar_accounts','notify','accounts',false,true);
runCase('Notify.makeWith.guarded_dollar_drivers','notify','drivers',true,false);
runCase('Notify.makeWith.guarded_dollar_accounts','notify','accounts',true,false);
runCase('Transfer.build.contextual_dollar_container','transfer','container',false,true);
runCase('Transfer.makeWith.named_real_container','transfer','supplied_makeWith',false,false);
runCase('Transfer.direct_new.named_real_container','transfer','supplied_new',false,false);
echo json_encode(['status'=>'MAJOR_ND_R1_primitive_contextual_factories_bypass_lazy_defaults','php'=>PHP_VERSION,'case_count'=>count($rows),'cases'=>$rows,'owner_execution_cases'=>0,'db'=>false,'network'=>false,'provider_invoked'=>false],JSON_THROW_ON_ERROR).PHP_EOL;
