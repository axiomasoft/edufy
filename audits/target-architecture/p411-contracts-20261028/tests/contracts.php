<?php

declare(strict_types=1);

// Standalone, bounded schema proof; no application, database or global contract gate.
use Edufy\Wire\Contracts\SchemaValidator;

$root = dirname(__DIR__, 4);
require $root.'/tools/bin/lib/wire-autoload.php';

$json = static fn (string $path): object => json_decode(file_get_contents($root.'/'.$path), false, 512, JSON_THROW_ON_ERROR);
$copy = static fn (mixed $value): mixed => json_decode(json_encode($value, JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR);
$expect = static function (bool $condition, string $message): void {
    if (! $condition) {
        throw new RuntimeException($message);
    }
};
$cases = [];
$test = static function (string $name, Closure $check) use (&$cases): void {
    try {
        $check();
        $cases[] = ['name' => $name, 'pass' => true];
    } catch (Throwable $error) {
        $cases[] = ['name' => $name, 'pass' => false, 'error' => $error->getMessage()];
    }
};
$validator = new SchemaValidator($root.'/contracts');
$valid = static fn (mixed $value, string $id): bool => $validator->validate($value, $id) === [];
$base = SchemaValidator::BASE;
$operations = [];
foreach ($json('contracts/school/http/v1/operations.json')->operations as $operation) {
    if ($operation->id === 'school.facts.read' || str_starts_with($operation->id, 'school.government_school_facts.')) {
        $operations[$operation->id] = $operation;
    }
}
$school = $json('apps/school/service.json');
$government = $json('apps/government/service.json');
$factsEvent = $json('contracts/school/events/analytics.school_facts.published/v1.schema.json');
$consolidated = $base.'school/http/v1/facts.read.';
$schemaIds = [];
$test('exactly five facts operations are declared and provided/consumed', static function () use ($expect, $operations, $school, $government): void {
    $expect(count($operations) === 5, 'Expected the consolidated operation and four legacy forms.');
    foreach ($operations as $operation) {
        $expect($operation->implemented_in === 'contract:'.$operation->id, 'Implementation declaration mismatch.');
        $expect(in_array($operation->id, $school->provides->http, true), 'School provides declaration missing.');
        $expect(in_array($operation->id, $government->consumes->http, true), 'Government consumes declaration missing.');
    }
});
foreach ($operations as $operation) {
    foreach (['request' => $operation->request, 'response' => $operation->responses->{'200'}] as $kind => $file) {
        $id = $base.'school/http/v1/'.$file;
        $schemaIds[] = $id;
        $test($operation->id.' '.$kind.' example', static function () use ($expect, $valid, $operation, $kind, $id): void {
            $expect($valid($operation->examples->{$kind}, $id), 'Invalid operation example.');
        });
    }
    if ($operation->id === 'school.facts.read') {
        continue;
    }
    $form = $operation->examples->response->data->result->meta->form;
    $request = $copy($operation->examples->request);
    $request->payload->form = $form;
    $test($form.' consolidated request', static function () use ($expect, $valid, $request, $consolidated): void {
        $expect($valid($request, $consolidated.'request.schema.json'), 'Consolidated request rejected legacy fields.');
    });
    foreach (['complete', 'partial', 'missing'] as $completeness) {
        $response = $copy($operation->examples->response);
        $result = $response->data->result;
        $result->meta->completeness = $completeness;
        if ($completeness === 'missing') {
            $result->meta->as_of = null;
            $result->meta->generation = 0;
            if ($form === 'academic_year') {
                $result->facts = null;
            } else {
                foreach ($result->facts as $key => $value) {
                    $result->facts->{$key} = match ($key) {
                        'attendance_rate', 'avg_mark' => null,
                        'students_active_by_class', 'students_by_grade' => new stdClass,
                        'staff_by_category' => (object) ['qualification_category' => new stdClass, 'education_level' => new stdClass],
                        default => 0,
                    };
                }
            }
        }
        $event = $copy($factsEvent->examples[0]);
        $event->payload = $result;
        $test($form.' '.$completeness.' HTTP/event schemas', static function () use ($expect, $valid, $response, $event, $operation, $base, $consolidated, $factsEvent): void {
            $expect($valid($response, $base.'school/http/v1/'.$operation->responses->{'200'}), 'Legacy response rejected.');
            $expect($valid($response, $consolidated.'response.schema.json'), 'Consolidated response rejected.');
            $expect($valid($event, $factsEvent->{'$id'}), 'Event payload rejected.');
        });
    }
    $invalid = $copy($operation->examples->response);
    unset($invalid->data->result->meta);
    $test($form.' missing provenance rejected', static function () use ($expect, $valid, $invalid, $consolidated): void {
        $expect(! $valid($invalid, $consolidated.'response.schema.json'), 'Missing provenance accepted.');
    });
}
$invalid = $copy($operations['school.facts.read']->examples->request);
$invalid->payload->form = 'unknown';
$test('unknown request form rejected', static function () use ($expect, $valid, $invalid, $consolidated): void {
    $expect(! $valid($invalid, $consolidated.'request.schema.json'), 'Unknown form accepted.');
});
$invalid = $copy($factsEvent->examples[0]);
$invalid->payload->meta->form = 'report_counts';
$test('event facts/form mismatch rejected', static function () use ($expect, $valid, $invalid, $factsEvent): void {
    $expect(! $valid($invalid, $factsEvent->{'$id'}), 'Wrong event variant accepted.');
});

foreach (['school' => 'analytics.school_facts.published', 'government' => 'gov.school.jurisdiction_changed'] as $owner => $name) {
    $schema = $json('contracts/'.$owner.'/events/'.$name.'/v1.schema.json');
    $schemaIds[] = $schema->{'$id'};
    $producer = $owner === 'school' ? $school : $government;
    $consumer = $owner === 'school' ? $government : $school;
    $consumerName = $owner === 'school' ? 'government' : 'school';
    $export = $json('contracts/'.$owner.'/events/asyncapi.generated.json');
    $key = $name.'.v1';
    $channel = $export->channels->{$key};
    $test($name.' declarations and scoped AsyncAPI parity', static function () use ($expect, $schema, $producer, $consumer, $consumerName, $name, $channel, $key, $export): void {
        $expect(in_array($name, $producer->provides->events, true), 'Producer declaration missing.');
        $expect(in_array($name, $consumer->consumes->events, true), 'Consumer declaration missing.');
        $expect($channel->{'x-edufy-consumers'} === [$consumerName], 'AsyncAPI consumer declaration differs from service.json.');
        $expect($channel->address === $name, 'AsyncAPI address mismatch.');
        $expect($channel->messages->{$key}->payload->schema->{'$ref'} === $name.'/v1.schema.json', 'AsyncAPI schema reference mismatch.');
        $expect($export->operations->{$key}->channel->{'$ref'} === '#/channels/'.$key, 'AsyncAPI operation reference mismatch.');
        $expect($schema->properties->name->const === $name, 'Schema event name mismatch.');
    });
    $test($name.' event example', static function () use ($expect, $valid, $schema): void {
        $expect($valid($schema->examples[0], $schema->{'$id'}), 'Invalid event example.');
    });
}

// Resolve every reference, including branches not traversed by an example, only in this schema closure.
$test('all facts and jurisdiction schema references resolve locally', static function () use ($expect, $root, $base, $schemaIds): void {
    $pending = $schemaIds;
    $visited = [];
    $documents = [];
    $refs = static function (mixed $node) use (&$refs, &$pending): void {
        if (! is_array($node)) {
            return;
        }
        if (isset($node['$ref'])) {
            $pending[] = $node['$ref'];
        }
        foreach ($node as $child) {
            $refs($child);
        }
    };
    while ($pending !== []) {
        $id = array_pop($pending);
        if (isset($visited[$id])) {
            continue;
        }
        $visited[$id] = true;
        $expect(str_starts_with($id, $base), 'Nonlocal schema reference.');
        [$file, $pointer] = array_pad(explode('#', substr($id, strlen($base)), 2), 2, '');
        if (! isset($documents[$file])) {
            $path = $root.'/contracts/'.$file;
            $expect(is_file($path), 'Missing schema file: '.$file);
            $documents[$file] = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
            $expect($documents[$file]['$id'] === $base.$file, 'Schema ID mismatch: '.$file);
            $refs($documents[$file]);
        }
        $node = $documents[$file];
        foreach ($pointer === '' ? [] : explode('/', substr($pointer, 1)) as $token) {
            $token = str_replace(['~1', '~0'], ['/', '~'], rawurldecode($token));
            $expect(is_array($node) && array_key_exists($token, $node), 'Missing schema pointer: '.$id);
            $node = $node[$token];
        }
    }
});

$failed = count(array_filter($cases, static fn (array $case): bool => ! $case['pass']));
echo json_encode(['scope' => 'P4.11 facts/jurisdiction only; no global contracts verdict', 'tests' => count($cases), 'failed' => $failed, 'cases' => $cases], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
exit($failed === 0 ? 0 : 1);
