#!/usr/bin/env python3
"""Readonly correction source/evidence/schema checks; no application imports."""
from pathlib import Path
import hashlib
import json
from jsonschema import Draft202012Validator

ROOT=Path('/home/vostrikov/projects/edufy')
PLAN=ROOT/'plans/2026.10.08-№2-EDUFY-HYBRID'
OUT=PLAN/'artifacts/A2/source-expression-availability-detail-correction'
OLD=PLAN/'artifacts/A2/source-expression-availability-detail'
REVIEW=PLAN/'artifacts/A2/source-expression-availability-detail-review'
PEER=PLAN/'artifacts/A2/contextual-di-executable-expression-recheck'
def sha(path):return hashlib.sha256(path.read_bytes()).hexdigest()
def read(path):return json.loads(path.read_bytes())
def write(name,obj):(OUT/name).write_text(json.dumps(obj,ensure_ascii=False,indent=2)+'\n')
def fragment(path,needle,occurrence=0):
    data=(ROOT/path).read_bytes();needle=needle.encode();pos=-1
    for _ in range(occurrence+1):pos=data.index(needle,pos+1)
    return dict(path=path,sha256=sha(ROOT/path),byte_span=[pos,pos+len(needle)],source_bytes=needle.decode(),derivation='readonly source inspection; no new AST claim')

indexed={}
for directory,count in [(OLD,28),(REVIEW,12)]:
    index=read(directory/'evidence-index.json')['files'];assert len(index)==count
    assert all(sha(ROOT/path)==expected for path,expected in index.items())
    indexed[directory.name]=count
assert sha(PLAN/'execution/A2-source-expression-availability-detail-review.md')=='645b764d63b6714530cbecf22a4ba5150cfff99452e032451711fd6fbaab7e7f'
assert sha(REVIEW/'terminal-result.json')=='ad7a600216ff28b20e04d702aff82dda95846d30e7a35b0af25190dc004de197'
before=dict(read(OUT/'inputs-before.json'),**read(OUT/'additional-helpers-input-before.json'));after={path:sha(ROOT/path) for path in before};differences=[path for path in before if before[path]!=after[path]]
write('inputs-after.json',after);assert not differences,differences
rows=read(OUT/'sites26-correction.json');old_rows=read(OLD/'sites26.json');analysis=read(PEER/'technical-stage-analysis.json')
assert len(rows)==26 and all(row['original']==old['original'] and row['member_id']==old['member_id'] for row,old in zip(rows,old_rows))
assert sum(row['prior_inventory']=='preserved11' for row in rows)==11
assert sum(row['prior_inventory']=='new15' for row in rows)==15
five=['E01','E04','E08','E11','E13']
assert all(row['proposed_treatment']=='indispensable_prerequisite_not_implemented' for row in rows if row['label'] in five)
for row in rows:
    old=row['original'];data=(ROOT/old['path']).read_bytes();lo,hi=old['call_span']
    assert sha(ROOT/old['path'])==old['sha256'] and data[lo:hi].decode()==old['source_bytes']
C='vendor/laravel/framework/src/Illuminate/Container/Container.php'
A='vendor/laravel/framework/src/Illuminate/Foundation/Application.php'
CFG='vendor/laravel/framework/src/Illuminate/Foundation/Bootstrap/LoadConfiguration.php'
RCFG='app/Runtime/LoadRuntimeConfiguration.php'
DET='vendor/laravel/framework/src/Illuminate/Foundation/EnvironmentDetector.php'
fragments=[
 fragment('bootstrap/app.php','$app = new RuntimeApplication(dirname(__DIR__), $selection);'),
 fragment('bootstrap/app.php','$builder = (new ApplicationBuilder($app))'),
 fragment(A,'public static function configure(?string $basePath = null)'),
 fragment(A,'static::inferBasePath()'),fragment(A,'new static::$applicationBuilder(new static($basePath))'),
 fragment(C,'public function bindMethod($method, $callback)'),
 fragment(C,'call_user_func($this->methodBindings[$method], $instance, $this)'),
 fragment(C,'return static::$instance ??= new static;'),
 fragment(C,'public static function setInstance(?ContainerContract $container = null)'),
 fragment(C,'return static::$instance = $container;'),fragment(C,'protected static $instance;'),
 fragment(A,'static::setInstance($this)'),fragment(RCFG,'parent::bootstrap($app);'),
 fragment(CFG,'protected static ?Closure $alwaysUseConfig = null;'),
 fragment(CFG,'public static function alwaysUse(?Closure $alwaysUseConfig): void'),
 fragment(CFG,'static::$alwaysUseConfig = $alwaysUseConfig;'),
 fragment(CFG,'if (static::$alwaysUseConfig !== null)'),fragment(CFG,"$app->detectEnvironment(fn () => $config->get('app.env', 'production'));"),
 fragment(CFG,'$app->resolveEnvironmentUsing($app->environment(...));'),
 fragment(A,"return $this['env'] = (new EnvironmentDetector)->detect($callback, $args);"),
 fragment(DET,'return $callback();'),fragment(C,'$this->bind($offset, $value instanceof Closure ? $value : fn () => $value);'),
 fragment(C,'fn () => $value'),fragment(C,'call_user_func($this->environmentResolver, $environments)'),
 fragment(A,'public function environment(...$environments)'),fragment('app/Runtime/RuntimeApplication.php','public function offsetSet($offset, $value): void { $this->sourceDI->deny(); }'),
 fragment('vendor/laravel/framework/src/Illuminate/Foundation/helpers.php','function app($abstract = null, array $parameters = [])'),
 fragment('vendor/laravel/framework/src/Illuminate/Foundation/helpers.php','Container::getInstance()',0),
 fragment('vendor/laravel/framework/src/Illuminate/Foundation/helpers.php','Container::getInstance()',1),
]
write('essential-route-source-fragments.json',fragments)
offset={key:row for key,row in analysis['di']['registrations'].items() if row['enclosing_symbol'].endswith('Container::offsetSet')}
assert len(offset)==1 and next(iter(offset.values()))['closure_witness'] is None
write('intrinsic-env-source-anchor.json',dict(existing_registration=offset,current_witness=None,
    source_scalar_leaf=fragment(C,'fn () => $value'),
    mandatory_prerequisite='fresh AST ternary-branch/implicit capture proof + runtime string/once-only source-value frame + original parent wrapper identity',
    persisted_recipe_addition=None,availability_now='unproved; full integration held'))
leases=read(OUT/'proposed-exact-leases.json');groups=[leases[key] for key in ['runtime_one_writer','source_one_writer','compiler_one_writer','generated_sequential_root_only']]
assert sum(map(len,groups))==len(set().union(*[set(group) for group in groups]))
for group in groups:
    for path,prior in group.items():
        assert (not (ROOT/path).exists()) if prior is None else sha(ROOT/path)==prior,(path,prior)
schema=read(OUT/'proposed-relation.schema.json');origin=read(OUT/'proposed-origin.schema.json')
Draft202012Validator.check_schema(schema);Draft202012Validator.check_schema(origin)
assert schema['$defs']['origin']==origin['$defs']['origin']
assert len(schema['oneOf'])==13
assert all(variant['additionalProperties'] is False and variant['properties']['contract']['additionalProperties'] is False for variant in schema['oneOf'][1:])
validator=Draft202012Validator(schema)
for bridge in read(OLD/'retained-bridges.json'):validator.validate(bridge['descriptor'])
source14=read(PLAN/'execution/A2-contextual-di-source-lease.json')['paths']
source14hashes={path:sha(ROOT/path) for path in source14};assert len(source14hashes)==14
write('current-source14.json',source14hashes)
recipes=read(ROOT/'architecture/composition/runtime-di-bindings.json')
assert len(recipes['recipes'])==18 and sum(row['replaces'] is not None for row in recipes['recipes'])==2
seed=read(OUT/'staging-seed.json')
assert len(seed['mandatory_seed_files'])==192 and all(sha(ROOT/path)==expected for path,expected in seed['mandatory_seed_files'].items())
write('check-result.json',dict(status='CORRECTION_DETAIL_CHECKS_PASS_FULLCHAIN_HELD',original_index_hashes=28,review_index_hashes=12,
    immutable_inputs=len(before),immutable_differences=differences,original26_preserved=True,preserved11=11,new15=15,
    indispensable_routes=five,source_fragments=len(fragments),current_source14=source14hashes,
    recipe_count=18,replacements=2,closed_schema_variants=12,legacy_bridge_shapes=2,proposed_paths=sum(map(len,groups)),staging_seed_paths=192,
    new_AST_checks=0,new_consumer_checks=0,new_runtime_checks=0,product_native_boots=0,resources_created=[],
    missing_executed_prerequisites=['intrinsic env source-value/strict bound resolver implementation','fresh final expanded stage/newsite/ordinary entrypoint coverage','actual final runtime positives/negatives','genuine privatefresh outer direct/staged/reused positives'],
    next_dependency='Independent significant correction recheck; exact prerequisite tasks only; full integration remains held until actual checks pass'))
print(json.dumps(dict(status='CORRECTION_DETAIL_CHECKS_PASS_FULLCHAIN_HELD',protected_inputs=len(before),original28_review12=True,source_fragments=len(fragments),proposed_paths=sum(map(len,groups)))))
