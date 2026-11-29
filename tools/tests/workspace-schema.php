<?php

declare(strict_types=1);

// Focused W11 tests: bare PHP, no vendor, database, private checkouts or workspace-wide gates.
require __DIR__.'/../bin/lib/workspace.php';

use function EdufyTools\manifestSchemaErrors;
use function EdufyTools\root;
use function EdufyTools\validateJsonSchema;

$passed = 0;
$expect = static function (bool $condition, string $name) use (&$passed): void {
    if (! $condition) {
        throw new RuntimeException('FAIL '.$name);
    }
    $passed++;
    echo 'PASS '.$name.PHP_EOL;
};
$decode = static fn (string $json): mixed => json_decode($json, false, 512, JSON_THROW_ON_ERROR);

// Each keyword has both a valid control and an invalid instance. Scalars retain their JSON types.
$cases = [
    ['object', '{}', '{"type":"object"}', true],
    ['array is not object', '[]', '{"type":"object"}', false],
    ['array', '[]', '{"type":"array"}', true],
    ['object is not array', '{}', '{"type":"array"}', false],
    ['string', '"name"', '{"type":"string"}', true],
    ['number is not string', '1', '{"type":"string"}', false],
    ['integer', '1.0', '{"type":"integer"}', true],
    ['fraction is not integer', '1.5', '{"type":"integer"}', false],
    ['number', '1.5', '{"type":"number"}', true],
    ['boolean is not number', 'true', '{"type":"number"}', false],
    ['boolean', 'false', '{"type":"boolean"}', true],
    ['string is not boolean', '"false"', '{"type":"boolean"}', false],
    ['null', 'null', '{"type":"null"}', true],
    ['false is not null', 'false', '{"type":"null"}', false],
    ['nullable union', 'null', '{"type":["string","null"]}', true],
    ['union rejects other types', '0', '{"type":["string","null"]}', false],
    ['required null property exists', '{"name":null}', '{"required":["name"]}', true],
    ['required missing property', '{}', '{"required":["name"]}', false],
    ['properties type', '{"name":"x"}', '{"properties":{"name":{"type":"string"}}}', true],
    ['properties reject wrong type', '{"name":1}', '{"properties":{"name":{"type":"string"}}}', false],
    ['additional properties default allowed', '{"other":1}', '{}', true],
    ['additional properties forbidden', '{"other":1}', '{"additionalProperties":false}', false],
    ['additional properties schema', '{"other":1}', '{"additionalProperties":{"type":"integer"}}', true],
    ['additional properties schema rejects', '{"other":"1"}', '{"additionalProperties":{"type":"integer"}}', false],
    ['items', '["a","b"]', '{"items":{"type":"string"}}', true],
    ['items reject wrong type', '["a",1]', '{"items":{"type":"string"}}', false],
    ['enum', '"tier-1"', '{"enum":["tier-0","tier-1"]}', true],
    ['enum rejects unknown', '"tier-4"', '{"enum":["tier-0","tier-1"]}', false],
    ['enum does not coerce scalars', '"1"', '{"enum":[1]}', false],
    ['enum numeric equality', '1.0', '{"enum":[1]}', true],
    ['enum empty object', '{}', '{"enum":[{}]}', true],
    ['enum distinguishes empty object and array', '[]', '{"enum":[{}]}', false],
    ['enum object key order', '{"b":2,"a":1}', '{"enum":[{"a":1,"b":2}]}', true],
    ['pattern', '"school"', '{"pattern":"^[a-z]+$"}', true],
    ['pattern rejects invalid string', '"School"', '{"pattern":"^[a-z]+$"}', false],
    ['anchored pattern rejects trailing newline', '"school\\n"', '{"pattern":"^[a-z]+$"}', false],
    ['unanchored pattern still matches substring', '"school\\n"', '{"pattern":"school"}', true],
    ['pattern applies only to strings', 'null', '{"pattern":"^[a-z]+$"}', true],
    ['pattern supports slash and delimiter', '"a/b~c"', '{"pattern":"^a/b~c$"}', true],
    ['minItems', '[1]', '{"minItems":1}', true],
    ['minItems rejects short array', '[]', '{"minItems":1}', false],
    ['uniqueItems', '[1,"1",false,null,{},[]]', '{"uniqueItems":true}', true],
    ['uniqueItems duplicate strings', '["pii","pii"]', '{"uniqueItems":true}', false],
    ['uniqueItems duplicate numbers', '[1,1.0]', '{"uniqueItems":true}', false],
    ['uniqueItems object key order', '[{"a":1,"b":2},{"b":2,"a":1}]', '{"uniqueItems":true}', false],
    ['uniqueItems nested values', '[[{"a":1}],[{"a":1.0}]]', '{"uniqueItems":true}', false],
    ['const null', 'null', '{"const":null}', true],
    ['const retains type', '"1"', '{"const":1}', false],
    ['const object equality', '{"b":2,"a":1}', '{"const":{"a":1,"b":2}}', true],
    ['minLength unicode', '"я\\n"', '{"minLength":2}', true],
    ['minLength rejects empty', '""', '{"minLength":1}', false],
    ['minLength ignores nonstrings', 'null', '{"minLength":1}', true],
    ['contains match', '["push","inapp"]', '{"contains":{"const":"inapp"}}', true],
    ['contains missing', '["email"]', '{"contains":{"const":"inapp"}}', false],
    ['contains empty array', '[]', '{"contains":true}', false],
    ['contains ignores nonarrays', 'null', '{"contains":false}', true],
    ['allOf match', 'true', '{"allOf":[{"type":"boolean"},{"const":true}]}', true],
    ['allOf rejects partial match', 'false', '{"allOf":[{"type":"boolean"},{"const":true}]}', false],
    ['conditional then enforced', '{"floor":true,"enabled":false}', '{"if":{"properties":{"floor":{"const":true}}},"then":{"properties":{"enabled":{"const":true}}}}', false],
    ['conditional then matches', '{"floor":true,"enabled":true}', '{"if":{"properties":{"floor":{"const":true}}},"then":{"properties":{"enabled":{"const":true}}}}', true],
    ['conditional inactive', '{"floor":false,"enabled":false}', '{"if":{"properties":{"floor":{"const":true}}},"then":{"properties":{"enabled":{"const":true}}}}', true],
    ['boolean schema true', 'null', 'true', true],
    ['boolean schema false', 'null', 'false', false],
];
foreach ($cases as [$name, $instance, $schema, $valid]) {
    $errors = validateJsonSchema($decode($instance), $decode($schema));
    $expect(($errors === []) === $valid, $name);
}
foreach (['$ref', 'oneOf', 'minimum', 'format', 'else', '$defs', 'patternProperties', 'maxItems'] as $keyword) {
    $errors = validateJsonSchema(null, (object) [$keyword => null]);
    $expect($errors === ['$schema: unsupported JSON Schema keyword '.$keyword], 'unsupported keyword fails closed: '.$keyword);
}
foreach ([
    ['{}', '{"properties":{"optional":{"minimum":1}}}', '$schema.properties.optional'],
    ['[]', '{"items":{"oneOf":[]}}', '$schema.items'],
    ['{}', '{"additionalProperties":{"format":"email"}}', '$schema.additionalProperties'],
    ['null', '{"allOf":[{"format":"email"}]}', '$schema.allOf[0]'],
    ['null', '{"if":{"format":"email"}}', '$schema.if'],
    ['null', '{"then":{"format":"email"}}', '$schema.then'],
    ['[]', '{"contains":{"format":"email"}}', '$schema.contains'],
] as [$instance, $schema, $location]) {
    $errors = validateJsonSchema($decode($instance), $decode($schema));
    $expect(count($errors) === 1 && str_starts_with($errors[0], $location.': unsupported JSON Schema keyword '), 'unused schema node checked: '.$location);
}
$expect(validateJsonSchema($decode('{"minimum":1,"$ref":"name","format":true}'), $decode('{"properties":{"minimum":{"type":"integer"},"$ref":{"type":"string"},"format":{"type":"boolean"}},"additionalProperties":false}')) === [], 'property names are not schema keywords');
$expect(validateJsonSchema($decode('{"minimum":1}'), $decode('{"enum":[{"minimum":1}]}')) === [], 'enum data is not schema vocabulary');
$expect(validateJsonSchema(null, $decode('{"title":"Example","description":"Annotation","$comment":"Comment"}')) === [], 'supported annotations remain valid');
$expect(validateJsonSchema(null, $decode('{"properties":{"optional":{"pattern":"["}}}')) === ['$schema.properties.optional.pattern: invalid regular expression'], 'invalid pattern fails closed even on missing property');
$errors = validateJsonSchema($decode('{"rows":[{"name":1}]}'), $decode('{"properties":{"rows":{"items":{"properties":{"name":{"type":"string"}}}}}}'));
$expect($errors === ['$.rows[0].name: expected type string'], 'diagnostic locates nested item and property');
$errors = manifestSchemaErrors(root());
$expect($errors === [], 'all repository service and module manifests conform: '.implode('; ', $errors));

// A minimal workspace with no vendor proves W11 diagnostics and exit 1 precede W1-W10/generators.
$temporary = sys_get_temp_dir().'/edufy-workspace-schema-'.bin2hex(random_bytes(8));
$put = static function (string $path, string $contents) use ($temporary): void {
    $path = $temporary.'/'.$path;
    if (! is_dir(dirname($path))) {
        mkdir(dirname($path), 0777, true);
    }
    file_put_contents($path, $contents);
};
try {
    foreach (['service', 'module', 'platform-settings-catalog', 'platform-lifecycle-catalog', 'notification-categories'] as $kind) {
        $path = 'architecture/schemas/'.$kind.'.schema.json';
        $put($path, (string) file_get_contents(root().'/'.$path));
    }
    foreach (['tools/bin/workspace', 'tools/bin/lib/workspace.php', 'tools/bin/lib/sql-capabilities.php', 'apps/school/service.json', 'modules/school/Journal/composer.json'] as $path) {
        $put($path, (string) file_get_contents(root().'/'.$path));
    }
    $expect(manifestSchemaErrors($temporary) === [], 'minimal workspace conforms without vendor');
    $service = $decode((string) file_get_contents($temporary.'/apps/school/service.json'));
    foreach ([[], ['K1'], ['K1', 'K2']] as $consumes) {
        $service->db->sql_capability_consumes = $consumes;
        $put('apps/school/service.json', json_encode($service, JSON_THROW_ON_ERROR));
        $expect(manifestSchemaErrors($temporary) === [], 'valid sql_capability_consumes passes schema: '.json_encode($consumes));
    }
    $service->db->sql_capability_consumes = ['K3'];
    $put('apps/school/service.json', json_encode($service, JSON_THROW_ON_ERROR));
    $expect(manifestSchemaErrors($temporary) === ['W11 apps/school/service.json $.db.sql_capability_consumes[0]: value is not in enum'], 'invalid sql_capability_consumes enum fails W11');
    $service->db->sql_capability_consumes = ['K1', 'K1'];
    $put('apps/school/service.json', json_encode($service, JSON_THROW_ON_ERROR));
    $expect(manifestSchemaErrors($temporary) === ['W11 apps/school/service.json $.db.sql_capability_consumes[1]: duplicate item (uniqueItems)'], 'duplicate sql_capability_consumes fails W11');
    unset($service->db->sql_capability_consumes);
    $put('apps/school/service.json', json_encode($service, JSON_THROW_ON_ERROR));
    $expect(manifestSchemaErrors($temporary) === ['W11 apps/school/service.json $.db.sql_capability_consumes: required property is missing'], 'missing sql_capability_consumes fails W11');
    $put('apps/school/service.json', (string) file_get_contents(root().'/apps/school/service.json'));

    $service = $decode((string) file_get_contents($temporary.'/apps/school/service.json'));
    $service->criticality = 'tier-4';
    $put('apps/school/service.json', json_encode($service, JSON_THROW_ON_ERROR));
    $output = [];
    exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg($temporary.'/tools/bin/workspace').' check --json 2>&1', $output, $exit);
    $expect($exit === 1, 'invalid service CLI exits 1 without downstream errors');
    $result = $decode(implode("\n", $output));
    $expect($result->count === 1 && $result->errors === ['W11 apps/school/service.json $.criticality: value is not in enum'], 'CLI JSON identifies manifest and invalid field');

    $put('apps/school/service.json', (string) file_get_contents(root().'/apps/school/service.json'));
    $schema = $decode((string) file_get_contents($temporary.'/architecture/schemas/service.schema.json'));
    $schema->properties->optional = (object) ['minimum' => 1];
    $put('architecture/schemas/service.schema.json', json_encode($schema, JSON_THROW_ON_ERROR));
    $output = [];
    exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg($temporary.'/tools/bin/workspace').' check --json 2>&1', $output, $exit);
    $result = $decode(implode("\n", $output));
    $expect($exit === 1 && $result->errors === ['W11 architecture/schemas/service.schema.json $schema.properties.optional: unsupported JSON Schema keyword minimum'], 'CLI rejects unsupported schema vocabulary before downstream checks');
    $put('architecture/schemas/service.schema.json', (string) file_get_contents(root().'/architecture/schemas/service.schema.json'));

    $put('apps/school/service.json', '{"id":');
    $errors = manifestSchemaErrors($temporary);
    $expect(count($errors) === 1 && str_starts_with($errors[0], 'W11 apps/school/service.json: invalid JSON:'), 'malformed manifest reports W11');
    $put('apps/school/service.json', (string) file_get_contents(root().'/apps/school/service.json'));
    $module = $decode((string) file_get_contents($temporary.'/modules/school/Journal/composer.json'));
    unset($module->extra->edufy->short);
    $put('modules/school/Journal/composer.json', json_encode($module, JSON_THROW_ON_ERROR));
    $expect(manifestSchemaErrors($temporary) === ['W11 modules/school/Journal/composer.json $.extra.edufy.short: required property is missing'], 'module extra.edufy is validated');
    $put('modules/school/Journal/composer.json', (string) file_get_contents(root().'/modules/school/Journal/composer.json'));
    // P4.6 Platform catalogs: valid passes, schema violation and foreign service id fail W11.
    $catalog = $decode('{"service":"school","definitions":[{"key":"school.journal.week_start","category":"journal","value_type":"int","default_value":1,"constraints":null,"scope_levels":["school"],"value_schema":{"type":"integer"},"schema_version":1,"resolution":"replace","minimum_key":null}]}');
    $put('contracts/school/platform/v1/settings.json', json_encode($catalog, JSON_THROW_ON_ERROR));
    $put('contracts/school/platform/v1/lifecycle.json', '{"service":"school","policies":[{"model":"Journal\\\\Grade","policy":"retain"}],"erasure":[{"contour":"school","handler":"Journal\\\\Eraser","models":["Journal\\\\Grade"],"retention_basis":null}]}');
    $expect(manifestSchemaErrors($temporary) === [], 'valid platform catalogs conform: '.implode('; ', manifestSchemaErrors($temporary)));
    $catalog->definitions[0]->key = 'Bad Key';
    $catalog->definitions[0]->value_type = 'unsupported';
    $put('contracts/school/platform/v1/settings.json', json_encode($catalog, JSON_THROW_ON_ERROR));
    $errors = manifestSchemaErrors($temporary);
    $expect($errors === ['W11 contracts/school/platform/v1/settings.json $.definitions[0].key: string does not match pattern ^[a-z][a-z0-9_]*(\\.[a-z0-9_]+)+$', 'W11 contracts/school/platform/v1/settings.json $.definitions[0].value_type: value is not in enum'], 'invalid settings catalog reports W11: '.implode('; ', $errors));
    $put('contracts/school/platform/v1/settings.json', '{"service":"content","definitions":[]}');
    $expect(manifestSchemaErrors($temporary) === ['W11 contracts/school/platform/v1/settings.json $.service: must equal the owning contracts/<service> directory'], 'catalog service must match directory');
    unlink($temporary.'/contracts/school/platform/v1/settings.json');
    unlink($temporary.'/contracts/school/platform/v1/lifecycle.json');
    // P4.7 schema and ownership checks run without loading any producer PHP classes.
    $put('modules/moderation/Moderation/composer.json', (string) file_get_contents(root().'/modules/moderation/Moderation/composer.json'));
    $manual = $decode((string) file_get_contents(root().'/contracts/moderation/notifications/v1/categories.json'));
    $put('contracts/moderation/notifications/v1/categories.json', json_encode($manual, JSON_THROW_ON_ERROR));
    $categories = (object) ['producer' => 'school', 'categories' => [(object) [
        'key' => 'grades', 'module_short' => 'journal', 'allowed_channels' => ['inapp'],
        'description' => 'Journal: grades', 'is_crisis_floor' => false, 'default_enabled' => true, 'is_active' => true,
    ]]];
    $categoryPath = 'contracts/school/notifications/v1/categories.json';
    $put($categoryPath, json_encode($categories, JSON_THROW_ON_ERROR));
    $expect(manifestSchemaErrors($temporary) === [], 'W11 accepts valid notification catalogs and native floor');
    $original = serialize($categories);
    $categories->categories[0]->additional_intent_producers = ['moderation'];
    $put($categoryPath, json_encode($categories, JSON_THROW_ON_ERROR));
    $expect(manifestSchemaErrors($temporary) === [], 'W11 accepts an explicit additional HTTP intent producer without changing category ownership');
    foreach (['producer', 'foreign module', 'duplicate', 'empty channels', 'duplicate channel', 'unknown channel', 'unknown field', 'boolean type', 'empty description', 'crisis disabled', 'crisis inactive', 'crisis channel', 'producer list type', 'producer wildcard', 'duplicate producer', 'self producer', 'unknown producer'] as $fault) {
        $categories = unserialize($original);
        $entry = $categories->categories[0];
        match ($fault) {
            'producer' => $categories->producer = 'ai',
            'foreign module' => $entry->module_short = 'moderation',
            'duplicate' => $categories->categories[] = clone $entry,
            'empty channels' => $entry->allowed_channels = [],
            'duplicate channel' => $entry->allowed_channels = ['inapp', 'inapp'],
            'unknown channel' => $entry->allowed_channels = ['fax'],
            'unknown field' => $entry->extra = true,
            'boolean type' => $entry->default_enabled = 'true',
            'empty description' => $entry->description = '',
            'crisis disabled' => [$entry->is_crisis_floor, $entry->default_enabled] = [true, false],
            'crisis inactive' => [$entry->is_crisis_floor, $entry->is_active] = [true, false],
            'crisis channel' => [$entry->is_crisis_floor, $entry->allowed_channels] = [true, ['email']],
            'producer list type' => $entry->additional_intent_producers = 'moderation',
            'producer wildcard' => $entry->additional_intent_producers = ['*'],
            'duplicate producer' => $entry->additional_intent_producers = ['moderation', 'moderation'],
            'self producer' => $entry->additional_intent_producers = ['school'],
            'unknown producer' => $entry->additional_intent_producers = ['unregistered'],
        };
        $put($categoryPath, json_encode($categories, JSON_THROW_ON_ERROR));
        $errors = manifestSchemaErrors($temporary);
        $expect($errors !== [] && str_starts_with($errors[0], 'W11 '.$categoryPath), 'W11 rejects notification '.$fault);
    }
    $categories = unserialize($original);
    $categories->categories[0]->key = 'moderation_crisis';
    $put($categoryPath, json_encode($categories, JSON_THROW_ON_ERROR));
    $expect(str_contains(implode(';', manifestSchemaErrors($temporary)), 'duplicate notification category moderation_crisis'), 'W11 rejects cross-file category duplicates');
    unlink($temporary.'/'.$categoryPath);
    $manual->categories = [];
    $put('contracts/moderation/notifications/v1/categories.json', json_encode($manual, JSON_THROW_ON_ERROR));
    $expect(manifestSchemaErrors($temporary) === ['W11 notification catalogs: mandatory moderation_crisis floor must belong to moderation'], 'W11 rejects missing native crisis floor');
    unlink($temporary.'/contracts/moderation/notifications/v1/categories.json');
    $put('modules/school/Journal/src/Infrastructure/Notifications/RegisterCategories.php', '<?php // declaration only; never executed');
    $expect(manifestSchemaErrors($temporary) === ['W11 notification catalog missing for producer school'], 'W11 rejects missing legacy producer catalog');
    unlink($temporary.'/modules/school/Journal/src/Infrastructure/Notifications/RegisterCategories.php');
    // Exercise the real extractor through W11: valid JSON with changed defaults must still fail before cutover.
    $put('tools/bin/platform-catalogs', (string) file_get_contents(root().'/tools/bin/platform-catalogs'));
    $entry = (array) $catalog->definitions[0];
    $entry['key'] = 'jrn.week_start';
    $entry['value_type'] = 'int';
    $put('modules/platform/Platform/config/settings.php', '<?php return '.var_export(['definitions' => [$entry]], true).';');
    $catalog->definitions[0] = (object) $entry;
    $put('contracts/school/platform/v1/settings.json', json_encode($catalog, JSON_THROW_ON_ERROR));
    $expect(manifestSchemaErrors($temporary) === [], 'W11 accepts normalized 1:1 catalog parity');
    $catalog->definitions[0]->default_value = 2;
    $put('contracts/school/platform/v1/settings.json', json_encode($catalog, JSON_THROW_ON_ERROR));
    $errors = manifestSchemaErrors($temporary);
    $expect(count($errors) === 1 && str_starts_with($errors[0], 'W11 platform settings catalog parity:'), 'W11 rejects changed catalog defaults');
    unlink($temporary.'/tools/bin/platform-catalogs');
    unlink($temporary.'/architecture/schemas/service.schema.json');
    $errors = manifestSchemaErrors($temporary);
    $expect(str_starts_with($errors[0], 'W11 architecture/schemas/service.schema.json: cannot read schema'), 'missing schema fails closed');
} finally {
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($temporary, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $file) {
        $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    }
    rmdir($temporary);
}

echo 'workspace schema: '.$passed." pass\n";
