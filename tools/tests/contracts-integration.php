<?php

declare(strict_types=1);

// Focused P4 integration regressions: changed schema/source rules and their actual owner contracts only.
require __DIR__.'/../bin/lib/workspace.php';
require __DIR__.'/../bin/lib/contract-source.php';
require __DIR__.'/../bin/lib/wire-autoload.php';

use Edufy\Wire\Contracts\ContractCatalog;

use function EdufyTools\contractClientOperations;
use function EdufyTools\contractOwnerSchemaFiles;
use function EdufyTools\contractSchemaHasBackslashes;
use function EdufyTools\encodeJson;
use function EdufyTools\readJson;
use function EdufyTools\root;
use function EdufyTools\services;

$passed = 0;
$expect = static function (bool $condition, string $name) use (&$passed): void {
    if (! $condition) {
        throw new RuntimeException('FAIL '.$name);
    }
    $passed++;
    echo 'PASS '.$name.PHP_EOL;
};
$contracts = root().'/contracts';
$catalog = new ContractCatalog($contracts);
$validator = $catalog->validator();
foreach (['identity' => ['identity.principals.exchange'], 'platform' => ['platform.policy_intents.acquire', 'platform.policy_intents.read']] as $owner => $ids) {
    $operations = $catalog->operations($owner);
    foreach ($ids as $id) {
        $operation = $operations[$id];
        foreach (['request' => $operation->requestSchemaId, 'response' => $operation->responseSchemaId] as $side => $schemaId) {
            $schema = readJson($contracts.'/'.substr($schemaId, strlen('https://contracts.edufy.internal/')));
            $expect(! contractSchemaHasBackslashes($schema), $id.' '.$side.' permits schema regex escapes');
            $expect($validator->validate($operation->examples[$side], $schemaId) === [], $id.' '.$side.' example still validates');
        }
    }
}
$expect(! contractSchemaHasBackslashes(['patternProperties' => ['^key\\.[a-z]+$' => ['type' => 'string']]]), 'patternProperties keys are regexes');
foreach ([
    ['title' => 'Domain\\Model'],
    ['properties' => ['actor' => ['const' => 'Identity\\Domain\\Actor']]],
    ['properties' => ['pattern' => ['const' => 'Domain\\Model']]],
    ['enum' => [['pattern' => 'Domain\\Model']]],
    ['examples' => [['pattern' => 'Domain\\Model']]],
    ['properties' => ['Domain\\Model' => ['type' => 'string']]],
    ['$defs' => ['actor' => ['enum' => ['Domain\\Model']]]],
] as $i => $schema) {
    $expect(contractSchemaHasBackslashes($schema), 'PHP names/backslashes remain forbidden outside regex keywords '.$i);
}

$errors = [];
$err = static function (string $message) use (&$errors): void {
    $errors[] = $message;
};
$used = contractOwnerSchemaFiles($contracts, 'moderation', ['sanctions.snapshot.response.schema.json', 'sanctions.changes.response.schema.json'], $err);
$expect($errors === [] && isset($used['sanctions.projection-record.schema.json']) && count($used) === 3, 'moderation projection record is a checked reachable schema');
$record = [
    'sanction_id' => '01920000-0000-7000-8000-000000000001', 'user_id' => '01920000-0000-7000-8000-000000000002',
    'school_id' => '01920000-0000-7000-8000-000000000003', 'scope' => 'school', 'kind' => 'teaching_suspension',
    'sanction_status' => 'active', 'sanction_revision' => 1, 'deleted' => false,
];
$moderation = $catalog->operations('moderation');
foreach (['moderation.sanctions.snapshot', 'moderation.sanctions.changes'] as $id) {
    $operation = $moderation[$id];
    $response = json_decode(json_encode($operation->examples['response']), true);
    $field = str_ends_with($id, '.snapshot') ? 'records' : 'changes';
    $entry = $field === 'records' ? $record : ['position' => '1', 'record' => $record];
    $response['data'][$field] = [$entry];
    $expect($validator->validate($response, $operation->responseSchemaId) === [], $id.' resolves nonempty projection records');
    if ($field === 'records') {
        $response['data'][$field][0]['unexpected'] = true;
    } else {
        $response['data'][$field][0]['record']['sanction_revision'] = 0;
    }
    $expect($validator->validate($response, $operation->responseSchemaId) !== [], $id.' still rejects invalid projection records');
}

$directory = sys_get_temp_dir().'/edufy-contract-source-'.bin2hex(random_bytes(6));
mkdir($directory.'/owner/http/v1', 0777, true);
$base = 'https://contracts.edufy.internal/owner/http/v1/';
$put = static function (string $name, array $body) use ($directory, $base): void {
    file_put_contents($directory.'/owner/http/v1/'.$name, encodeJson([
        '$schema' => 'https://json-schema.org/draft/2020-12/schema', '$id' => $base.$name,
    ] + $body));
};
try {
    $put('root.schema.json', ['$ref' => 'child.schema.json#/$defs/item', 'examples' => [['$ref' => $base.'orphan.schema.json']]]);
    $put('child.schema.json', ['$defs' => ['item' => ['$ref' => $base.'root.schema.json']]]);
    $put('orphan.schema.json', []);
    $errors = [];
    $used = contractOwnerSchemaFiles($directory, 'owner', ['root.schema.json'], $err);
    $expect($errors === [] && count($used) === 2 && ! isset($used['orphan.schema.json']), 'reference cycles terminate; examples cannot hide an orphan');
    $put('child.schema.json', ['title' => 'Domain\\Model']);
    $errors = [];
    contractOwnerSchemaFiles($directory, 'owner', ['root.schema.json'], $err);
    $expect(count($errors) === 1 && str_contains($errors[0], 'PHP class names'), 'referenced helpers retain PHP name protection');
    $put('child.schema.json', ['$ref' => 'missing.schema.json']);
    $errors = [];
    contractOwnerSchemaFiles($directory, 'owner', ['root.schema.json'], $err);
    $expect($errors === ['owner: missing referenced schema missing.schema.json'], 'missing helper references fail closed');
    $put('root.schema.json', ['$ref' => 'https://contracts.edufy.internal/foreign/http/v1/orphan.schema.json']);
    $errors = [];
    $used = contractOwnerSchemaFiles($directory, 'owner', ['root.schema.json'], $err);
    $expect(! isset($used['orphan.schema.json']), 'foreign references cannot account for owner-local schemas');
} finally {
    foreach (glob($directory.'/owner/http/v1/*') as $file) {
        unlink($file);
    }
    rmdir($directory.'/owner/http/v1');
    rmdir($directory.'/owner/http');
    rmdir($directory.'/owner');
    rmdir($directory);
}

$services = services();
$principal = file_get_contents(root().'/modules/ai/AiCore/src/Infrastructure/Clients/Identity/HttpActorPrincipal.php');
$expect(contractClientOperations($principal, array_keys($services)) === ['identity.principals.validate'], 'AI actor operation context is not an outbound AI call');
foreach ([
    '<?php $client->call(\'school.tenants.census\', [], $context);' => ['school.tenants.census'],
    '<?php $client->call("identity.unknown.query", [], $context);' => ['identity.unknown.query'],
    '<?php const OP = \'commerce.reservations.reserve\'; $client->call(self::OP, [], $context);' => ['commerce.reservations.reserve'],
    '<?php $op = \'school.tenants.census\'; $client?->call($op, [], $context);' => ['school.tenants.census'],
    '<?php $client->call($old ? \'commerce.ledger.read\' : \'commerce.credit_ledger_query.entries_for\', [], $context);' => ['commerce.ledger.read', 'commerce.credit_ledger_query.entries_for'],
    '<?php /* $client->call(\'ai.runs.read\', [], $context); */ $client->call(\'identity.principals.validate\', [\'operation\' => \'ai.runs.request\'], $context);' => ['identity.principals.validate'],
] as $source => $expected) {
    $expect(contractClientOperations($source, array_keys($services)) === $expected, 'outbound operation extraction preserves '.implode(', ', $expected));
}
foreach (['ai/AiCore', 'platform/Platform'] as $module) {
    $consumer = explode('/', $module)[0];
    foreach (glob(root().'/modules/'.$module.'/src/Infrastructure/Clients/*/*.php') as $file) {
        $owner = strtolower(basename(dirname($file)));
        foreach (contractClientOperations(file_get_contents($file), array_keys($services)) as $operation) {
            $expect(explode('.', $operation)[0] === $owner && in_array($operation, $services[$consumer]['consumes']['http'], true), $module.' declares '.$operation.' under its owner directory');
        }
    }
}
$census = readJson($contracts.'/school/http/v1/operations.json');
$census = array_column($census['operations'], null, 'id')['school.tenants.census'];
$expect($census['implemented_in'] === 'contract:'.$census['id'], 'census implementation reference uses the canonical contract ID');
$expect(in_array($census['id'], $services['school']['provides']['http'], true)
    && in_array($census['id'], $services['platform']['consumes']['http'], true), 'census owner and consumer manifests remain accurate');
foreach ($census['ports'] as $port) {
    $class = $port['adapter'];
    $file = root().'/modules/platform/Platform/src/'.str_replace('\\', '/', substr($class, strlen('Platform\\'))).'.php';
    $expect(is_file($file) && str_contains(file_get_contents($file), 'namespace Platform\\Infrastructure\\Clients\\School;'), 'census adapter declaration resolves under School');
}
echo 'contracts integration: '.$passed.' passed'.PHP_EOL;
