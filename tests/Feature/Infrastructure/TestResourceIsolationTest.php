<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\TestResourceGuard;

it('writes only to the actual resources of its test run', function (): void {
    $id = TestResourceGuard::runId();
    $database = DB::selectOne('SELECT current_database() AS name')->name;

    expect($database)->toBe(TestResourceGuard::databaseName());
    expect(storage_path())->toBe(TestResourceGuard::storageRoot());

    Storage::disk('testing')->put('isolation/same-name.txt', $id);
    expect(Storage::disk('testing')->get('isolation/same-name.txt'))->toBe($id);

    Cache::store('database')->put('isolation-probe', $id, 60);
    expect(Cache::store('database')->get('isolation-probe'))->toBe($id);

    Queue::connection('database')->pushRaw(json_encode(['run_id' => $id], JSON_THROW_ON_ERROR));
    expect(DB::table('jobs')->where('queue', 'edufy_'.$id)->count())->toBe(1);
});
