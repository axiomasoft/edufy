<?php
require __DIR__.'/witness-parser.php';
$root=dirname(__DIR__,5); // /plans/plan/artifacts/A2/task -> root
$out=$argv[1] ?? $root.'/storage/hybrid/registry-final-detail';
if (!is_dir($out)) throw new LogicException('output-directory');
$checks=[]; $rejections=[]; $effects=['application_boot'=>0,'owner_construction'=>0,'owner_methods'=>0,'db'=>0,'product_autoload'=>0];
spl_autoload_register($sentinel=static function($class) use (&$effects) { ++$effects['product_autoload']; throw new LogicException('foreign-autoload:'.$class); });
function check($name,$fn) { global $checks; $value=$fn(); if ($value!==true) throw new LogicException('check-failed:'.$name); $checks[$name]='PASS'; }
function rejected($name,$fn,$reason=null) { $GLOBALS['current_rejection']=$name; check($name, function() use($fn,$reason) { try { $fn(); } catch (Throwable $e) { global $rejections; $rejections[$GLOBALS['current_rejection']]=$e->getMessage(); if ($reason!==null && !str_starts_with($e->getMessage(),$reason)) throw new LogicException('wrong-rejection:'.$e->getMessage().' expected '.$reason); return true; } return false; }); }
$provider='Files\\FilesServiceProvider'; $reader='Files\\Infrastructure\\Lifecycle\\AttachmentRetentionHoldReader'; $id='files.retention.attachment-holds';
$call= <<<'CODE'
$this->app->make(RetentionReaderRegistrar::class)->register(
 id: 'files.retention.attachment-holds',
 readerClass: AttachmentRetentionHoldReader::class,
 factory: fn () => $this->app->make(AttachmentRetentionHoldReader::class),
);
CODE;
$prefix= <<<'CODE'
<?php
namespace Files;
use Edufy\Kernel\Lifecycle\RetentionReaderRegistrar;
use Files\Infrastructure\Lifecycle\AttachmentRetentionHoldReader;
final class FilesServiceProvider {
public function boot(): void {
CODE;
$wrap=fn($c,$p=null)=>($p??$prefix)."\n".$c."\n}\n}\n";
$exact=fn($s)=>(new BoundedWitnessParser($s))->exact($provider,$id,$reader);
$actual=[];
foreach (['Files','Contingent'] as $owner) {
 $path=$root.'/Modules/'.$owner.'/src/'.$owner.'ServiceProvider.php'; $bytes=file_get_contents($path);
 $w=(new BoundedWitnessParser($bytes))->extract($owner.'\\'.$owner.'ServiceProvider');
 $actual[$owner]=['path'=>substr($path,strlen($root)+1),'sha256'=>hash('sha256',$bytes),'witnesses'=>$w];
 check('actual-'.$owner.'-sql',fn()=>count(array_filter($w,fn($x)=>$x['exemption']===$owner.'\\Infrastructure\\Tenancy\\'.$owner.'TenantSqlExemption'))===1);
 foreach ($w as $x) check('actual-'.$owner.'-span-'.$x['call']['from'],fn()=>str_starts_with(substr($bytes,$x['call']['from'],$x['call']['to']-$x['call']['from']),'$this->app->make(') && str_ends_with(substr($bytes,$x['call']['from'],$x['call']['to']-$x['call']['from']),');'));
}
check('actual-Files-reader',fn()=> $exact(file_get_contents($root.'/Modules/Files/src/FilesServiceProvider.php'))['readerClass']===$reader);
check('baseline-full-spans',function() use($exact,$wrap,$call) { $s=$wrap($call); $w=$exact($s); return substr($s,$w['call']['from'],$w['call']['to']-$w['call']['from'])===$call && substr($s,$w['factory']['from'],$w['factory']['to']-$w['factory']['from'])==='fn () => $this->app->make(AttachmentRetentionHoldReader::class)'; });
check('alias-first-qualified-segment',fn()=> $exact($wrap(str_replace(['RetentionReaderRegistrar::class','AttachmentRetentionHoldReader::class'],['K\\RetentionReaderRegistrar::class','R\\AttachmentRetentionHoldReader::class'],$call),str_replace(['use Edufy\\Kernel\\Lifecycle\\RetentionReaderRegistrar;','use Files\\Infrastructure\\Lifecycle\\AttachmentRetentionHoldReader;'],['use Edufy\\Kernel\\Lifecycle as K;','use Files\\Infrastructure\\Lifecycle as R;'],$prefix)))['readerClass']===$reader);
check('fqns',fn()=> $exact($wrap(str_replace(['RetentionReaderRegistrar::class','AttachmentRetentionHoldReader::class'],['\\Edufy\\Kernel\\Lifecycle\\RetentionReaderRegistrar::class','\\'.$reader.'::class'],$call)))['readerClass']===$reader);
check('namespace-relative',fn()=> $exact($wrap(str_replace('AttachmentRetentionHoldReader::class','namespace\\Infrastructure\\Lifecycle\\AttachmentRetentionHoldReader::class',$call)))['readerClass']===$reader);
check('comma-import-alias',fn()=> $exact($wrap(str_replace(['RetentionReaderRegistrar::class','AttachmentRetentionHoldReader::class'],['Reg::class','Read::class'],$call),str_replace("use Edufy\\Kernel\\Lifecycle\\RetentionReaderRegistrar;\nuse Files\\Infrastructure\\Lifecycle\\AttachmentRetentionHoldReader;",'use Edufy\\Kernel\\Lifecycle\\RetentionReaderRegistrar as Reg, Files\\Infrastructure\\Lifecycle\\AttachmentRetentionHoldReader as Read;',$prefix)))['readerClass']===$reader);
check('argument-order',fn()=> $exact($wrap(str_replace(" id: 'files.retention.attachment-holds',\n readerClass: AttachmentRetentionHoldReader::class,\n factory: fn () => \$this->app->make(AttachmentRetentionHoldReader::class),"," factory: fn () => \$this->app->make(AttachmentRetentionHoldReader::class),\n readerClass: AttachmentRetentionHoldReader::class,\n id: 'files.retention.attachment-holds',",$call)))['readerClass']===$reader);
check('trivia',fn()=> $exact($wrap(str_replace('->',' /* ->register(fake) */ -> ',$call)))['readerClass']===$reader);
foreach (['function () { return null; }','static function () { return null; }','function () use ($x, &$y) { return null; }','static function () use (&$x, $y,): AttachmentRetentionHoldReader { $a = "{$x}"; return null; }'] as $n=>$factory) check('closure-'.$n,fn()=> $exact($wrap(str_replace('fn () => $this->app->make(AttachmentRetentionHoldReader::class)',$factory,$call)))['readerClass']===$reader);
$neg=[
 'duplicate-id'=>str_replace(" id: 'files.retention.attachment-holds',"," id: 'files.retention.attachment-holds', id: 'files.retention.attachment-holds',",$call),
 'duplicate-factory'=>str_replace(' factory:',' factory: fn () => $this->app->make(AttachmentRetentionHoldReader::class), factory:',$call),
 'unknown-argument'=>str_replace(' readerClass:',' unknown:',$call),
 'unpack'=>str_replace(" id: 'files.retention.attachment-holds',"," ...$".'args,',$call),
 'positional'=>str_replace("id: 'files.retention.attachment-holds'","'files.retention.attachment-holds'",$call),
 'dynamic-id'=>str_replace("'files.retention.attachment-holds'",'$id',$call),
 'escaped-id'=>str_replace("'files.retention.attachment-holds'","'files\\x2eretention.attachment-holds'",$call),
 'dynamic-reader'=>str_replace('readerClass: AttachmentRetentionHoldReader::class','readerClass: $reader',$call),
 'wrong-reader'=>str_replace('AttachmentRetentionHoldReader::class','OtherReader::class',$call),
 'wrong-factory-reader'=>str_replace('make(AttachmentRetentionHoldReader::class)','make(OtherReader::class)',$call),
 'wrong-id'=>str_replace('files.retention.attachment-holds','files.other',$call),
 'variable-factory'=>str_replace('fn () => $this->app->make(AttachmentRetentionHoldReader::class)','$factory',$call),
 'factory-operator-suffix'=>str_replace('make(AttachmentRetentionHoldReader::class),','make(AttachmentRetentionHoldReader::class) ?? null,',$call),
 'factory-ternary'=>str_replace('make(AttachmentRetentionHoldReader::class),','make(AttachmentRetentionHoldReader::class) ? null : null,',$call),
 'factory-extra-argument'=>str_replace('make(AttachmentRetentionHoldReader::class),','make(AttachmentRetentionHoldReader::class, []),',$call),
 'arrow-static'=>str_replace('factory: fn','factory: static fn',$call),
 'arrow-parameters'=>str_replace('fn ()','fn ($x)',$call),
 'factory-parenthesized'=>str_replace('factory: fn () => $this->app->make(AttachmentRetentionHoldReader::class),','factory: (fn () => $this->app->make(AttachmentRetentionHoldReader::class)),',$call),
 'closure-suffix'=>str_replace('fn () => $this->app->make(AttachmentRetentionHoldReader::class)','function () { return null; } ?? null',$call),
 'call-suffix'=>str_replace("\n);","\n)->extra();",$call),
 'factory-nested-producer'=>str_replace('fn () => $this->app->make(AttachmentRetentionHoldReader::class)','fn () => producer(fn () => null)',$call),
 'nested-condition'=>'if (true) { '.$call.' }',
 'nested-closure'=>'$f = function () { '.$call.' };',
 'nested-class'=>'$f = new class { public function boot() { '.$call.' } };',
 'nested-function'=>'function hidden() { '.$call.' }',
 'expression-context'=>'$x = '.$call,
 'comment-lookalike'=>'/* '.$call.' */',
 'string-lookalike'=>'$x = '.var_export($call,true).';',
 'heredoc-lookalike'=>"\$x = <<<'TEXT'\n".$call."\nTEXT;",
 'other-method'=>"}\npublic function other() {\n".$call,
 'wrong-registrar'=>str_replace('RetentionReaderRegistrar::class','OtherRegistrar::class',$call),
 'duplicate-call'=>$call."\n".$call,
];
foreach ($neg as $n=>$c) rejected($n,fn()=> $exact($wrap($c)));
foreach ([
 'group-import'=>str_replace('use Edufy\\Kernel\\Lifecycle\\RetentionReaderRegistrar;','use Edufy\\Kernel\\Lifecycle\\{RetentionReaderRegistrar};',$prefix),
 'function-import'=>str_replace('use Edufy\\Kernel\\Lifecycle\\RetentionReaderRegistrar;','use function Edufy\\Kernel\\Lifecycle\\RetentionReaderRegistrar;',$prefix),
 'const-import'=>str_replace('use Edufy\\Kernel\\Lifecycle\\RetentionReaderRegistrar;','use const Edufy\\Kernel\\Lifecycle\\RetentionReaderRegistrar;',$prefix),
 'alias-shadow'=>str_replace('use Edufy\\Kernel\\Lifecycle\\RetentionReaderRegistrar;','use Foreign\\RetentionReaderRegistrar;',$prefix),
 'duplicate-alias'=>str_replace('use Edufy\\Kernel\\Lifecycle\\RetentionReaderRegistrar;','use Edufy\\Kernel\\Lifecycle\\RetentionReaderRegistrar; use Foreign\\Other as retentionreaderregistrar;',$prefix),
] as $n=>$p) rejected($n,fn()=> $exact($wrap($call,$p)));
rejected('braced-namespace',fn()=> $exact(str_replace('namespace Files;','namespace Files {',$wrap($call)).'}'),'expected:;');
rejected('late-import',fn()=> $exact($wrap($call).'use Foreign\\Other;'),'late-import');
check('trait-use-is-not-import',fn()=> $exact(str_replace('final class FilesServiceProvider {','final class FilesServiceProvider { use AnyTrait;',$wrap($call)))['readerClass']===$reader);
check('lookalikes-alongside-real-call',fn()=> $exact($wrap('/* fn () => null; */ $x = "fn () => null;";'."\n".$call))['readerClass']===$reader);
check('interpolation-opaque',fn()=> $exact($wrap('$x = "{$values[$key]} fn () => null;";'."\n".$call))['readerClass']===$reader);
$flat=str_replace("\n",' ',$call);
rejected('same-line-competing-arrow',fn()=> $exact($wrap('$other = fn () => null; '.$flat)),'factory-line-ambiguity');
rejected('same-line-nested-arrow',fn()=> $exact($wrap(str_replace('fn () => $this->app->make(AttachmentRetentionHoldReader::class)','function () { $x = fn () => null; return null; }',$flat))),'factory-line-ambiguity');
rejected('same-line-nested-closure',fn()=> $exact($wrap(str_replace('fn () => $this->app->make(AttachmentRetentionHoldReader::class)','function () { $x = function () {}; return null; }',$flat))),'factory-line-ambiguity');
$sql='$this->app->make(\\Platform\\Contracts\\TenantSqlOwnerExemptions::class)->register(exemption: new \\Files\\Infrastructure\\Tenancy\\FilesTenantSqlExemption());';
check('sql-empty-parentheses',fn()=>count((new BoundedWitnessParser($wrap($sql)))->extract($provider))===1);
foreach(['sql-constructor-args'=>str_replace('Exemption()','Exemption(1)',$sql),'sql-dynamic'=>str_replace('new \\Files\\Infrastructure\\Tenancy\\FilesTenantSqlExemption()','$value',$sql),'sql-positional'=>str_replace('exemption: ','',$sql),'sql-unpack'=>str_replace('exemption: new \\Files\\Infrastructure\\Tenancy\\FilesTenantSqlExemption()','...$args',$sql),'sql-duplicate'=>str_replace('Exemption());','Exemption(), exemption: new \\Files\\Infrastructure\\Tenancy\\FilesTenantSqlExemption());',$sql),'sql-suffix'=>str_replace(');',')->x();',$sql)] as $n=>$s) rejected($n,fn()=>(new BoundedWitnessParser($wrap($s)))->extract($provider));
// Only generated task fixture is executed; no provider/application classes are loaded.
$fixture=$out.'/reflection-fixture.php'; $s=$wrap($call."\nreturn null;");
$s=str_replace('public function boot(): void','public function boot()',$s);
$s=str_replace('final class FilesServiceProvider {', <<<'CODE'
final class CaptureRegistry { public ?\Closure $factory = null; public function register($id,$readerClass,$factory) { $this->factory=$factory; } }
final class FixtureApp { public CaptureRegistry $registry; public function __construct() { $this->registry=new CaptureRegistry; } public function make($class) { return $this->registry; } }
final class FilesServiceProvider { public FixtureApp $app; public function __construct() { $this->app=new FixtureApp; }
CODE,$s);
file_put_contents($fixture,$s); require $fixture;
$obj=new Files\FilesServiceProvider; $obj->boot(); $w=$exact($s); $sha=hash_file('sha256',$fixture);
check('reflection-exact-call',function() use($w,$obj,$fixture,$sha) { BoundedWitnessParser::bind($w,$obj->app->registry->factory,$fixture,$sha); return true; });
rejected('reflection-foreign-file',fn()=>BoundedWitnessParser::bind($w,static fn()=>null,$fixture,$sha),'reflection-source');
rejected('reflection-eval',fn()=>BoundedWitnessParser::bind($w,eval('return static fn()=>null;'),$fixture,$sha),'reflection-source');
rejected('reflection-internal',fn()=>BoundedWitnessParser::bind($w,Closure::fromCallable('strlen'),$fixture,$sha),'reflection-source');
$wrong=$w; ++$wrong['factory']['line']; rejected('reflection-wrong-span',fn()=>BoundedWitnessParser::bind($wrong,$obj->app->registry->factory,$fixture,$sha),'reflection-span');
rejected('reflection-stale-fullhash',fn()=>BoundedWitnessParser::bind($w,$obj->app->registry->factory,$fixture,str_repeat('0',64)),'reflection-source');
check('exact-rejection-reasons',fn()=> json_decode(file_get_contents(__DIR__.'/expected-rejections.json'),true,flags: JSON_THROW_ON_ERROR)===$rejections);
check('no-product-autoload',fn()=> $effects['product_autoload']===0);
spl_autoload_unregister($sentinel);
$report=['php'=>PHP_VERSION,'checks'=>$checks,'count'=>count($checks),'rejections'=>$rejections,'actual'=>$actual,'effects'=>$effects,'fixture_sha256'=>$sha,'limits'=>'Nonproduction token grammar/reflection proof only; generated fixture runs with inert registrar, no owner boot/DB, no runtime authority/admission/commit implementation.'];
echo json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n";
