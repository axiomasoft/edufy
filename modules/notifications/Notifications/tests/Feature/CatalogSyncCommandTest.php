<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Notifications\Application\Categories\SynchronizeCategoryCatalog;
use Notifications\Application\Ports\Platform\ModuleCatalog;
use Notifications\Domain\Models\NotificationCategoryRecord;
use Notifications\Infrastructure\Categories\CategoryCatalog;
use Notifications\Tests\Support\CategoryCatalogFiles;
use Opis\JsonSchema\Validator;

require_once __DIR__.'/../Support/CategoryCatalogFiles.php';

beforeEach(function (): void {
    $this->catalogFiles = new CategoryCatalogFiles;
    $this->beforeApplicationDestroyed(fn () => $this->catalogFiles->cleanup());
    $modules = Mockery::mock(ModuleCatalog::class);
    $modules->shouldNotReceive('modules');
    app()->instance(ModuleCatalog::class, $modules);
});

it('loads all 19 registrations and the native moderation floor with exact value and ownership parity', function (): void {
    $schema = json_decode(file_get_contents(dirname($this->catalogFiles->sourceDirectory).'/architecture/schemas/notification-categories.schema.json'));
    $validator = new Validator;
    foreach (glob($this->catalogFiles->directory.'/*/notifications/v1/categories.json') as $file) {
        expect($validator->validate(json_decode(file_get_contents($file)), $schema)->isValid())->toBeTrue();
    }
    $actual = [];
    foreach (app(CategoryCatalog::class)->entries() as $key => $entry) {
        $definition = $entry['definition'];
        $actual[$key] = ['producer' => $entry['producer'], 'owner_module' => $entry['module_short'],
            'allowed_channels' => array_column($definition->allowedChannels, 'value'), 'description' => $definition->description,
            'is_crisis_floor' => $definition->isCrisisFloor, 'default_enabled' => $definition->defaultEnabled, 'is_active' => $definition->isActive];
    }
    expect($actual)->toBe(CategoryCatalogFiles::expected())
        ->and(array_filter(array_map(fn (array $entry): array => $entry['additional_intent_producers'], app(CategoryCatalog::class)->entries())))->toBe(['crisis' => ['school']])
        ->and(class_exists('Journal\\Infrastructure\\Notifications\\RegisterCategories'))->toBeFalse();
});

it('projects every catalog value and repeats with zero changes including timestamps and SQL effects', function (): void {
    $this->artisan('notifications:catalog:sync')->expectsOutput('Notifications category catalog synchronized: 20 changes')->assertSuccessful();
    $rows = NotificationCategoryRecord::query()->orderBy('key')->get()->toArray();
    $expected = array_map(fn (array $entry): array => array_diff_key($entry, ['producer' => true]), CategoryCatalogFiles::expected());
    $actual = NotificationCategoryRecord::query()->orderBy('key')->get()->keyBy('key')->map(fn ($row): array => $row->only(array_keys($expected[$row->key])))->all();
    ksort($actual);
    expect($actual)->toBe($expected);
    $writes = [];
    DB::listen(function ($query) use (&$writes): void {
        if (preg_match('/^\s*(insert|update|delete)\b/i', $query->sql) && str_contains($query->sql, 'ntf_categories')) {
            $writes[] = $query->sql;
        }
    });
    $this->travel(1)->minutes();
    $this->artisan('notifications:catalog:sync')->expectsOutput('Notifications category catalog synchronized: 0 changes')->assertSuccessful();
    expect(NotificationCategoryRecord::query()->orderBy('key')->get()->toArray())->toBe($rows)->and($writes)->toBe([]);
});

it('deactivates a removed ordinary category without deleting it and can reactivate the same row', function (): void {
    app(SynchronizeCategoryCatalog::class)->synchronize();
    $original = NotificationCategoryRecord::query()->where('key', 'marketplace')->sole();
    $originalId = $original->id;
    $document = $this->catalogFiles->read('commerce');
    $removed = $document;
    $removed['categories'] = array_values(array_filter($document['categories'], fn ($entry) => $entry['key'] !== 'marketplace'));
    $this->catalogFiles->write('commerce', $removed);
    expect(app(SynchronizeCategoryCatalog::class)->synchronize())->toBe(1)
        ->and($original->refresh()->is_active)->toBeFalse()->and($original->id)->toBe($originalId);
    $this->catalogFiles->write('commerce', $document);
    expect(app(SynchronizeCategoryCatalog::class)->synchronize())->toBe(1)->and($original->refresh()->is_active)->toBeTrue();
});

it('rejects invalid or incomplete releases before changing any earlier valid catalog', function (string $fault): void {
    app(SynchronizeCategoryCatalog::class)->synchronize();
    $before = NotificationCategoryRecord::query()->orderBy('key')->get()->toArray();
    $commerce = $this->catalogFiles->read('commerce');
    $commerce['categories'][0]['description'] = 'Must not be applied';
    $this->catalogFiles->write('commerce', $commerce);
    $document = $this->catalogFiles->read('school');
    match ($fault) {
        'producer' => $document['producer'] = 'commerce',
        'duplicate' => $document['categories'][] = $document['categories'][0],
        'cross-file duplicate' => $document['categories'][0]['key'] = 'billing',
        'module service' => $document['categories'][0]['module_short'] = 'billing',
        'unknown field' => $document['categories'][0]['extra'] = true,
        'type' => $document['categories'][0]['default_enabled'] = 'true',
        'channel' => $document['categories'][0]['allowed_channels'] = ['fax'],
        'duplicate channel' => $document['categories'][0]['allowed_channels'] = ['inapp', 'inapp'],
        'empty channel' => $document['categories'][0]['allowed_channels'] = [],
        'invalid key' => $document['categories'][0]['key'] = str_repeat('a', 31),
        'crisis disabled' => $document['categories'][0] = array_replace($document['categories'][0], ['is_crisis_floor' => true, 'default_enabled' => false]),
        'crisis inactive' => $document['categories'][0] = array_replace($document['categories'][0], ['is_crisis_floor' => true, 'is_active' => false]),
        'crisis channel' => $document['categories'][0] = array_replace($document['categories'][0], ['is_crisis_floor' => true, 'allowed_channels' => ['email']]),
        'producer list type' => $document['categories'][0]['additional_intent_producers'] = 'ai',
        'producer null' => $document['categories'][0]['additional_intent_producers'] = null,
        'producer object' => $document['categories'][0]['additional_intent_producers'] = (object) ['service' => 'ai'],
        'producer wildcard' => $document['categories'][0]['additional_intent_producers'] = ['*'],
        'producer element type' => $document['categories'][0]['additional_intent_producers'] = [true],
        'duplicate producer' => $document['categories'][0]['additional_intent_producers'] = ['ai', 'ai'],
        'self producer' => $document['categories'][0]['additional_intent_producers'] = ['school'],
        'unknown producer' => $document['categories'][0]['additional_intent_producers'] = ['unregistered'],
        default => null,
    };
    $this->catalogFiles->write('school', $document);
    if (in_array($fault, ['unknown field', 'type', 'channel', 'duplicate channel', 'empty channel', 'invalid key', 'crisis disabled', 'crisis inactive', 'crisis channel', 'producer list type', 'producer null', 'producer object', 'producer wildcard', 'producer element type', 'duplicate producer'], true)) {
        $schema = json_decode(file_get_contents(dirname($this->catalogFiles->sourceDirectory).'/architecture/schemas/notification-categories.schema.json'));
        expect((new Validator)->validate(json_decode(json_encode($document, JSON_THROW_ON_ERROR)), $schema)->isValid())->toBeFalse();
    }
    if ($fault === 'malformed JSON') {
        file_put_contents($this->catalogFiles->path('school'), '{');
    }
    if ($fault === 'missing mandatory floor') {
        unlink($this->catalogFiles->path('moderation'));
    }
    if ($fault === 'missing catalogs') {
        foreach (glob($this->catalogFiles->directory.'/*/notifications/v1/categories.json') as $file) {
            unlink($file);
        }
    }
    expect(fn () => app(SynchronizeCategoryCatalog::class)->synchronize())->toThrow($fault === 'malformed JSON' ? JsonException::class : LogicException::class);
    expect(NotificationCategoryRecord::query()->orderBy('key')->get()->toArray())->toBe($before);
})->with(['producer', 'duplicate', 'cross-file duplicate', 'module service', 'unknown field', 'type', 'channel', 'duplicate channel', 'empty channel', 'invalid key', 'crisis disabled', 'crisis inactive', 'crisis channel', 'producer list type', 'producer null', 'producer object', 'producer wildcard', 'producer element type', 'duplicate producer', 'self producer', 'unknown producer', 'malformed JSON', 'missing mandatory floor', 'missing catalogs']);

it('rejects owner reassignment or weakening or omission of an established floor atomically', function (string $fault): void {
    app(SynchronizeCategoryCatalog::class)->synchronize();
    $before = NotificationCategoryRecord::query()->orderBy('key')->get()->toArray();
    $commerce = $this->catalogFiles->read('commerce');
    $commerce['categories'][0]['description'] = 'Must roll back';
    $this->catalogFiles->write('commerce', $commerce);
    $ai = $this->catalogFiles->read('ai');
    if ($fault === 'owner') {
        $ai['categories'][0]['module_short'] = 'impostor';
    } elseif ($fault === 'floor') {
        $ai['categories'][1]['is_crisis_floor'] = false;
    } else {
        array_splice($ai['categories'], 1, 1);
    }
    $this->catalogFiles->write('ai', $ai);
    expect(fn () => app(SynchronizeCategoryCatalog::class)->synchronize())->toThrow(LogicException::class);
    expect(NotificationCategoryRecord::query()->orderBy('key')->get()->toArray())->toBe($before);
})->with(['owner', 'floor', 'missing floor']);

it('rolls back a valid earlier change when a later category write fails', function (): void {
    app(SynchronizeCategoryCatalog::class)->synchronize();
    $before = NotificationCategoryRecord::query()->orderBy('key')->get()->toArray();
    $ai = $this->catalogFiles->read('ai');
    $ai['categories'][2]['description'] = 'First sorted update';
    $this->catalogFiles->write('ai', $ai);
    $school = $this->catalogFiles->read('school');
    $school['categories'][0]['description'] = 'Fail later';
    $this->catalogFiles->write('school', $school);
    NotificationCategoryRecord::updating(function ($row): void {
        if ($row->key === 'enrollment') {
            throw new RuntimeException('simulated projection failure');
        }
    });
    try {
        expect(fn () => app(SynchronizeCategoryCatalog::class)->synchronize())->toThrow(RuntimeException::class, 'simulated projection failure');
    } finally {
        NotificationCategoryRecord::flushEventListeners();
    }
    expect(NotificationCategoryRecord::query()->orderBy('key')->get()->toArray())->toBe($before);
});
