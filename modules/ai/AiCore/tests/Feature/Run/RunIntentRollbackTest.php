<?php

declare(strict_types=1);

use AiCore\Application\Run\RecordRunIntent;
use AiCore\Domain\Models\AiRunIntent;
use AiCore\Tests\Support\AiPolicy;
use AiCore\Tests\Support\SchoolRef;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

uses(ServiceTestCase::class, CommittedDatabase::class);

afterEach(fn () => app(TenantContext::class)->clear());

it('retains pre-task custody on base and reconciliation downgrade in every used state', function (string $state): void {
    AiPolicy::forPlatform();
    $school = SchoolRef::create()->id;
    app(TenantContext::class)->runFor(new TenantKey('school', $school), function () use ($school, $state): void {
        $intent = app(RecordRunIntent::class)->execute($school, 'tutor', 'school:'.$school, 100);
        AiRunIntent::query()->where('ai_run_intents.school_id', $school)->whereKey($intent->id)->update([
            'state' => $state, 'reservation_id' => in_array($state, ['reserved', 'captured', 'released'], true) ? (string) Str::uuid7() : null,
        ]);
        $root = dirname((new ReflectionClass(AiRunIntent::class))->getFileName(), 4);
        foreach (['2026_10_15_120000_create_ai_run_intents_table.php', '2026_10_15_170000_add_run_intent_reconcile.php'] as $file) {
            // Terminal unused retry columns can be removed safely; the base custody always remains protected.
            if ($file === '2026_10_15_170000_add_run_intent_reconcile.php' && ! in_array($state, ['pending_reserve', 'reserve_unknown', 'reserved'], true)) {
                continue;
            }
            $migration = require $root.'/database/migrations/'.$file;
            try {
                $migration->down();
                test()->fail('Used custody was discarded.');
            } catch (QueryException $error) {
                expect($error->errorInfo[0] ?? null)->toBe('23514');
            }
            $saved = AiRunIntent::query()->where('ai_run_intents.school_id', $school)->whereKey($intent->id)->sole();
            expect($saved->operation_id)->toBe($intent->operation_id)
                ->and($saved->state)->toBe($state)->and(Schema::hasColumn('ai_run_intents', 'reconcile_token'))->toBeTrue();
        }
    });
})->with(['pending_reserve', 'reserve_unknown', 'reserved', 'captured', 'released', 'rejected']);
