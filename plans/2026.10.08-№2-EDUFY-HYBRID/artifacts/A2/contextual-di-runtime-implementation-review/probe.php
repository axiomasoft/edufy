<?php
declare(strict_types=1);
$root=dirname(__DIR__,5);
$base=$root.'/storage/hybrid/contextual-di-runtime-implementation-review/fixture';
require $base.'/vendor/autoload.php';
require $base.'/bootstrap/runtime.php';
require $base.'/tests/Unit/Runtime/ContextualAdmissionTest.php';
use App\Runtime\RuntimeApplication;
use App\Runtime\RuntimeSelection;
use App\Runtime\CapabilityUnavailable;
$receipt=json_decode(file_get_contents($base.'/receipt.json'),true,flags:JSON_THROW_ON_ERROR);
$fresh=static function() use($base,$receipt):RuntimeApplication {
 $app=new RuntimeApplication($base,new RuntimeSelection($receipt));
 $app->instance('config',new Illuminate\Config\Repository([]));return $app;
};
$cases=[];
$observe=static function(string $name,callable $fn)use(&$cases):void {
 try{$cases[$name]=['result'=>'returned','value'=>$fn()];}
 catch(Throwable $e){$cases[$name]=['result'=>'threw','class'=>$e::class,'reason'=>$e->getMessage()];}
};
$observe('positive_events_factory',static function()use($fresh){$app=$fresh();return $app->make('events') instanceof Illuminate\Events\Dispatcher;});
$observe('positive_scoped_reuse',static function()use($fresh){$app=$fresh();$a=$app->make(Illuminate\Log\Context\Repository::class);return $a===$app->make(Illuminate\Log\Context\Repository::class);});
$observe('direct_recorded_instance_negative_control',static function()use($fresh){$app=$fresh();$app->instance('events',new stdClass);return 'missing_denial';});
$observe('instance_via_existing_alias',static function()use($fresh){$app=$fresh();$app->alias('events','review.events');$foreign=new stdClass;$app->instance('review.events',$foreign);$app->assertDIIntegrity();return ['replacement_returned'=>$app->make('review.events')===$foreign,'original_recipe_unchanged'=>$app->make('events') instanceof Illuminate\Events\Dispatcher];});
$observe('shared_cached_instance_substitution',static function()use($fresh){$app=$fresh();$legit=$app->make('events');$foreign=new stdClass;$p=new ReflectionProperty($app,'instances');$instances=$p->getValue($app);$instances['events']=$foreign;$p->setValue($app,$instances);$app->assertDIIntegrity();return ['replacement_returned'=>$app->make('events')===$foreign,'original_cached_identity_lost'=>$foreign!==$legit];});
$observe('instance_substitution_before_factory_first_call',static function()use($fresh){$app=$fresh();$foreign=new stdClass;$p=new ReflectionProperty($app,'instances');$instances=$p->getValue($app);$instances['events']=$foreign;$p->setValue($app,$instances);return $app->make('events')===$foreign;});
$observe('contextual_target_cached_instance_bypass',static function()use($fresh){$app=$fresh();$app->register(RuntimeAdmissionTests\FixtureProvider::class);$foreign=new RuntimeAdmissionTests\DefaultTarget('replacement');$app->instance(RuntimeAdmissionTests\DefaultTarget::class,$foreign);return $app->make(RuntimeAdmissionTests\DefaultTarget::class)===$foreign;});
$observe('ordinary_alias_retarget',static function()use($fresh){$app=$fresh();$app->alias('events','review.events');$foreign=new stdClass;$app->instance('review.foreign',$foreign);$app->alias('review.foreign','review.events');$app->assertDIIntegrity();return $app->make('review.events')===$foreign;});
$observe('ordinary_alias_indirect_cycle_install',static function()use($fresh){$app=$fresh();$app->alias('events','review.one');$app->alias('review.one','review.two');$app->alias('review.two','review.one');$aliases=(new ReflectionProperty($app,'aliases'))->getValue($app);return ['cycle_present'=>$aliases['review.one']==='review.two'&&$aliases['review.two']==='review.one','make_omitted_to_avoid_unbounded_recursion'=>true];});
$observe('binding_row_extra_key_mutation',static function()use($fresh){$app=$fresh();$p=new ReflectionProperty($app,'bindings');$table=$p->getValue($app);$table['events']['untrusted']='extra';$p->setValue($app,$table);$app->assertDIIntegrity();return $app->make('events') instanceof Illuminate\Events\Dispatcher;});
$observe('binding_closure_swap_negative_control',static function()use($fresh){$app=$fresh();$p=new ReflectionProperty($app,'bindings');$table=$p->getValue($app);$table['events']['concrete']=static function(){throw new LogicException('foreign_effect');};$p->setValue($app,$table);return $app->make('events');});
$observe('direct_original_closure_negative_control',static function()use($fresh){$app=$fresh();return $app->build($app->getBindings()['events']['concrete']);});
$observe('unknown_metadata_before_autoload_negative_control',static function()use($fresh){$app=$fresh();return $app->build(RuntimeAdmissionTests\UnknownAttributeTarget::class);});
$observe('raw_contextual_negative_control',static function()use($fresh){$app=$fresh();$app->addContextualBinding(RuntimeAdmissionTests\DefaultTarget::class,'$value',static fn()=>'foreign');});
$observe('conditional_existing_early_noop_negative_control',static function()use($fresh){$app=$fresh();$app->singletonIf('events',static fn()=>'foreign');});
$observe('extender_whole_table_mutation_negative_control',static function()use($fresh){$app=$fresh();$p=new ReflectionProperty($app,'extenders');$p->setValue($app,[]);return $app->make('events');});
$observe('beforeResolving_original_closure_theft_negative_control',static function()use($fresh){$app=$fresh();$app->beforeResolving('events',static function()use($app){$app->build($app->getBindings()['events']['concrete']);});return $app->make('events');});
echo json_encode(['php'=>PHP_VERSION,'fixture_only'=>true,'actual_current_runtime_sha256'=>hash_file('sha256',$root.'/app/Runtime/RuntimeApplication.php'),'fixture_runtime_sha256'=>hash_file('sha256',$base.'/app/Runtime/RuntimeApplication.php'),'cases'=>$cases],JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT).PHP_EOL;
