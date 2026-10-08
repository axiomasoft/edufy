<?php
// Independent nonproduction review proof. No Composer/product autoloader.
$parserPath = $argv[2] ?? __DIR__.'/parser-under-review.php';
require $parserPath;
$root = dirname(__DIR__, 5);
$out = $argv[1];
$calls = 0;
spl_autoload_register($trap = static function (string $class) use (&$calls): void {
    ++$calls;
    throw new LogicException('review-foreign-autoload:'.$class);
});
$id = 'files.retention.attachment-holds';
$reader = 'Files\\Infrastructure\\Lifecycle\\AttachmentRetentionHoldReader';
$provider = 'Files\\FilesServiceProvider';
$retention = <<<'CODE'
$this->app->make(\Edufy\Kernel\Lifecycle\RetentionReaderRegistrar::class)->register(
    id: 'files.retention.attachment-holds',
    readerClass: \Files\Infrastructure\Lifecycle\AttachmentRetentionHoldReader::class,
    factory: fn () => $this->app->make(\Files\Infrastructure\Lifecycle\AttachmentRetentionHoldReader::class),
);
CODE;
$sql = '$this->app->make(\\Platform\\Contracts\\TenantSqlOwnerExemptions::class)->register(exemption: new \\Files\\Infrastructure\\Tenancy\\FilesTenantSqlExemption);';
$wrap = static fn (string $body): string => "<?php\nnamespace Files;\nclass FilesServiceProvider { public function boot() {\n".$body."\n} }\n";
$fixtures = [];
foreach (['retention'=>$retention, 'sql'=>$sql] as $kind=>$statement) {
    $fixtures[$kind.'-direct'] = [$wrap($statement), true];
    $fixtures[$kind.'-brace-after-trivia'] = [$wrap("if (false) { ; }\n".$statement), true];
    $fixtures[$kind.'-alternative-if-second-statement'] = [$wrap("if (false):\nnull;\n".$statement."\nendif;"), false];
    $fixtures[$kind.'-alternative-elseif'] = [$wrap("if (true): null; elseif (false): null;\n".$statement."\nendif;"), false];
    $fixtures[$kind.'-alternative-foreach'] = [$wrap("foreach ([] as \$v):\nnull;\n".$statement."\nendforeach;"), false];
    $fixtures[$kind.'-alternative-while'] = [$wrap("while (false):\nnull;\n".$statement."\nendwhile;"), false];
    $fixtures[$kind.'-alternative-for'] = [$wrap("for (\$i=0; \$i<0; ++\$i):\nnull;\n".$statement."\nendfor;"), false];
    $fixtures[$kind.'-alternative-switch'] = [$wrap("switch (0): case 1: null;\n".$statement."\nbreak; endswitch;"), false];
    $fixtures[$kind.'-conditional-provider-alternative'] = ["<?php\nnamespace Files;\nif (false):\nclass FilesServiceProvider { public function boot() {\n".$statement."\n} }\nendif;", false];
    $fixtures[$kind.'-conditional-provider-braced'] = ["<?php\nnamespace Files;\nif (false) { class FilesServiceProvider { public function boot() {\n".$statement."\n} } }", false];
    $fixtures[$kind.'-alternative-declare-provider'] = ["<?php\nnamespace Files;\ndeclare(ticks=1):\nclass FilesServiceProvider { public function boot() {\n".$statement."\n} }\nenddeclare;", false];
    $fixtures[$kind.'-qualified-lookalike-shadow'] = [str_replace('\\Edufy\\Kernel\\Lifecycle\\RetentionReaderRegistrar', '\\Unrelated\\RetentionReaderRegistrar', str_replace('\\Platform\\Contracts\\TenantSqlOwnerExemptions','\\Unrelated\\TenantSqlOwnerExemptions',$wrap($statement))), false];
}
$fixtures['retention-unreachable-goto-label'] = [$wrap("goto done;\n".$retention."\ndone:;"), true]; // Direct source statement, not execution proof.
$fixtures['retention-wrong-id'] = [str_replace($id, 'other.id', $wrap($retention)), false];
$fixtures['retention-wrong-class'] = [str_replace('AttachmentRetentionHoldReader', 'WrongReader', $wrap($retention)), false];
$fixtures['retention-matching-id-and-other-id'] = [$wrap($retention."\n".str_replace($id, 'other.id', $retention)), true];
$fixtures['retention-double-matching-id'] = [$wrap($retention."\n".$retention), false];
$fixtures['retention-after-function-declaration'] = [$wrap("function unrelated() { return null; }\n".$retention), true];
$fixtures['retention-closure-return-union'] = [$wrap(str_replace('fn () => $this->app->make(\\Files\\Infrastructure\\Lifecycle\\AttachmentRetentionHoldReader::class)', 'function (): A|B { throw new \\LogicException; }', $retention)), false];
$fixtures['retention-same-line-nested-capture'] = [$wrap(str_replace('fn () => $this->app->make(\\Files\\Infrastructure\\Lifecycle\\AttachmentRetentionHoldReader::class)', 'static function () { $nested = static fn () => null; return null; }', str_replace("\n", ' ', $retention))), false];
$fixtures['retention-nested-quote-string'] = [$wrap('$v = "{$array["key"]}";'."\n".$retention), true];
$fixtures['retention-sql-looking-string'] = [$wrap('$str = '.var_export($sql, true).';'."\n".$retention), true];
if (isset($argv[2])) {
    $terminals = 'endif endfor endforeach endwhile endswitch enddeclare';
    $fixtures['recheck-opaque-constant-terminal-words'] = [$wrap('$x = '.var_export($terminals,true).';'."\n".$retention), true];
    $fixtures['recheck-opaque-comment-terminal-words'] = [$wrap('/* '.$terminals.' */'."\n".$retention), true];
    $fixtures['recheck-opaque-nowdoc-terminal-words'] = [$wrap("\$x = <<<'TEXT'\n".$terminals."\nTEXT;\n".$retention), true];
    $fixtures['recheck-opaque-interpolated-terminal-words'] = [$wrap('$x = "{$values[$key]} '.$terminals.'";'."\n".$retention), true];
    $fixtures['recheck-opaque-backtick-terminal-words'] = [$wrap('$x = `'.$terminals.'`;'."\n".$retention), true];
    $fixtures['recheck-declare-direct-boot-body'] = [$wrap("declare(ticks=1):\nnull;\n".$retention."\nenddeclare;"), false];
    $fixtures['recheck-declare-other-method-whole-file'] = [$wrap($retention)."class Elsewhere { public function other() { declare(ticks=1): null; enddeclare; } }", false];
    $fixtures['recheck-braced-declare-before-direct'] = [$wrap("declare(ticks=1) { null; }\n".$retention), true];
}
$cases = [];
foreach ($fixtures as $name=>[$bytes, $expected]) {
    $path = $out.'/'.$name.'.php';
    file_put_contents($path, $bytes);
    $entry = ['fixture_sha256'=>hash('sha256', $bytes), 'expected_witness'=>$expected];
    try {
        $parser = new BoundedWitnessParser($bytes);
        if (str_starts_with($name, 'sql-')) {
            $witnesses = $parser->extract($provider);
            $matching = array_values(array_filter($witnesses, static fn ($w): bool => $w['exemption']==='Files\\Infrastructure\\Tenancy\\FilesTenantSqlExemption'));
            if (count($matching)!==1) throw new LogicException('sql-witness-count');
            $entry['witness'] = $matching[0];
        } else $entry['witness'] = $parser->exact($provider, $id, $reader);
        $entry['actual_witness'] = true;
    } catch (Throwable $e) {
        $entry['actual_witness'] = false;
        $entry['rejection'] = $e->getMessage();
        $entry['exception'] = $e::class;
    }
    $entry['expected_met'] = $entry['actual_witness']===$expected;
    $cases[$name] = $entry;
}
$actual = [];
foreach (['Files','Contingent'] as $owner) {
    $bytes = file_get_contents($root.'/Modules/'.$owner.'/src/'.$owner.'ServiceProvider.php');
    $w = (new BoundedWitnessParser($bytes))->extract($owner.'\\'.$owner.'ServiceProvider');
    $actual[$owner] = ['source_sha256'=>hash('sha256',$bytes), 'witnesses'=>$w];
}
$reflectionBytes = <<<'CODE'
<?php
namespace ReviewFiles;
class Capture { public array $items=[]; public function register($id,$readerClass,$factory) { $this->items[$id]=$factory; } }
class FixtureApp { public Capture $capture; public function __construct() { $this->capture=new Capture; } public function make($name) { return $this->capture; } }
class Provider { public FixtureApp $app; public function __construct() { $this->app=new FixtureApp; } public function boot() {
$this->app->make(\Edufy\Kernel\Lifecycle\RetentionReaderRegistrar::class)->register(
id: 'right.id', readerClass: \Files\Infrastructure\Lifecycle\AttachmentRetentionHoldReader::class,
factory: fn () => $this->app->make(\Files\Infrastructure\Lifecycle\AttachmentRetentionHoldReader::class),
);
$this->app->make(\Edufy\Kernel\Lifecycle\RetentionReaderRegistrar::class)->register(
id: 'other.id', readerClass: \Files\Infrastructure\Lifecycle\AttachmentRetentionHoldReader::class,
factory: fn () => $this->app->make(\Files\Infrastructure\Lifecycle\AttachmentRetentionHoldReader::class),
);
} }
CODE;
$path = $out.'/review-reflection.php';
file_put_contents($path,$reflectionBytes);
require $path;
$fixture = new ReviewFiles\Provider;
$fixture->boot();
$witness = (new BoundedWitnessParser($reflectionBytes))->exact('ReviewFiles\\Provider', 'right.id', $reader);
$reflection = [];
foreach (['right.id'=>true, 'other.id'=>false] as $key=>$expected) {
    try {
        BoundedWitnessParser::bind($witness,$fixture->app->capture->items[$key],$path,hash('sha256',$reflectionBytes));
        $accepted = true; $reason = null;
    } catch (Throwable $e) { $accepted = false; $reason = $e->getMessage(); }
    $reflection[$key] = ['expected_accept'=>$expected, 'actual_accept'=>$accepted, 'reason'=>$reason, 'expected_met'=>$accepted===$expected];
}
$report = ['php'=>PHP_VERSION,'parser_sha256'=>hash_file('sha256',$parserPath),
    'cases'=>$cases,'actual_product_byte_witnesses'=>$actual,'reflection'=>$reflection,
    'foreign_autoload_calls'=>$calls,'fixture_only_execution'=>'ReviewFiles inert capture provider; actual owners tokenized only',
    'limitations'=>'Parser detail proof; no runtime SQL commit/provenance/loader implementation exercised'];
echo json_encode($report, JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n";
