<?php

declare(strict_types=1);

require __DIR__.'/token-scan.php';

$checks = 0;
function verify(bool $condition, string $message): void
{
    global $checks;
    $checks++;
    if (! $condition) {
        throw new RuntimeException($message);
    }
}

$fixture = <<<'PHP'
<?php
namespace Consumer {
use Owner\Contracts\{Port as RemotePort, Payload, function helper, const FLAG};
use Owner\Domain\Entity as ForeignEntity, Owner\Traits\Scoped;
use Owner\Attributes\Guard as ProtectedCommand;
#[ProtectedCommand('read')]
final class Example extends ForeignEntity implements RemotePort {
    use Scoped;
    public function __construct(private RemotePort $port) {}
    public function handle(Payload|\Owner\Contracts\Other $input): RemotePort {
        // use Fake\Ignored; new Fake\Ignored;
        $callback = function () use ($input) { return new Payload; };
        $this->port->execute(input: $input, callback: $callback);
        app(RemotePort::class);
        \Owner\Domain\Factory::create();
        $literal = 'Owner\\Domain\\StringTarget';
        $notClass = 'Owner namespace prose';
        $instance = new $literal;
        $instance::work();
        $label = $instance::class;
        return $this->port;
    }
}
}
namespace Second {
use function Owner\helper as helper_alias;
use Owner\Contracts\Port as P;
function second(P $value): P { return $value; }
}
PHP;
$scan = scanPhp('inline-fixture.php', $fixture);
$imports = array_column($scan['imports'], null, 'alias');
$refs = array_column($scan['references'], 'name');
verify($imports['RemotePort']['name'] === 'Owner\Contracts\Port', 'group-use alias');
verify($imports['Payload']['name'] === 'Owner\Contracts\Payload', 'group-use member');
verify($imports['helper']['kind'] === 'function', 'group-use function does not become a class alias');
verify($imports['FLAG']['kind'] === 'const', 'group-use constant');
verify($imports['ForeignEntity']['name'] === 'Owner\Domain\Entity', 'comma imports');
verify(! isset($imports['input']), 'closure use is not import');
verify(! in_array('Fake\Ignored', $refs, true), 'comments do not create references');
verify(in_array('Owner\Contracts\Other', $refs, true), 'fully qualified union type');
verify(in_array('Owner\Domain\StringTarget', $refs, true), 'escaped class string');
verify(in_array('Owner\Contracts\Port', $refs, true), 'aliased type and class constant');
verify(count(array_filter($scan['references'], fn ($r) => $r['name'] === 'Owner\Attributes\Guard' && $r['kind'] === 'attribute')) === 1, 'attribute alias');
verify(count(array_filter($scan['references'], fn ($r) => $r['name'] === 'Owner\Traits\Scoped' && $r['kind'] === 'trait_use')) === 1, 'trait use');
verify(in_array('Consumer\Example', array_column($scan['declarations'], 'name'), true), 'braced namespace declaration');
verify($imports['P']['name'] === 'Owner\Contracts\Port', 'namespace change resets alias table');
$calls = array_values(array_filter($scan['calls'], fn ($r) => $r['name'] === 'execute'));
verify(count($calls) === 1 && $calls[0]['receiver'] === '$this->port->', 'typed property receiver');
verify(str_contains($calls[0]['arguments'], 'callback : $callback'), 'balanced arguments retained');
verify(count(array_filter($scan['typed_symbols'], fn ($r) => $r['variable'] === '$port' && $r['name'] === 'Owner\Contracts\Port')) === 1, 'promoted property type');
verify(array_column($scan['dynamic_operations'], 'kind') === ['dynamic_new', 'dynamic_static_access', 'dynamic_class_name'], 'dynamic call versus class-name observation');
$functionNames = array_column($scan['calls'], 'name');
verify(! in_array('handle', $functionNames, true) && ! in_array('second', $functionNames, true), 'declarations not calls');
verify($scan['sha256'] === hash('sha256', $fixture), 'source digest');
verify($calls[0]['line'] === 13, 'exact source line');
$plain = scanPhp('semicolon-fixture.php', '<?php namespace One; use Foreign\Port as P; function first(P $p): P { return $p; } namespace Two; use Other\Port as P; function next(P $p): P { return $p; }');
verify(in_array('Foreign\Port', array_column($plain['references'], 'name'), true), 'semicolon namespace type');
verify(in_array('Other\Port', array_column($plain['references'], 'name'), true), 'semicolon namespace alias reset');
$expression = scanPhp('dynamic-expression-fixture.php', "<?php\n\$table = (new (\$policy->model()))->getTable();\n\$other = new (\$factory->choose(\$key))(argument: \$data);\nFactory::new();\n");
verify(count($expression['dynamic_operations']) === 2, 'parenthesized new targets discovered');
verify($expression['dynamic_operations'][0] === ['kind' => 'dynamic_new_expression', 'line' => 2, 'end_line' => 2, 'expression' => 'new ( $policy -> model ( ) )'], 'exact parenthesized new target and source line');
verify($expression['dynamic_operations'][1]['expression'] === 'new ( $factory -> choose ( $key ) ) ( argument : $data )', 'parenthesized new constructor arguments remain balanced');
echo json_encode(['status' => 'PASS', 'checks' => $checks, 'method' => 'offline in-memory PHP token fixtures; no autoload or Laravel'], JSON_THROW_ON_ERROR)."\n";
