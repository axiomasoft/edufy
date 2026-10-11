<?php

declare(strict_types=1);

use AiCore\Application\Compliance\DispatchInteractiveTransfer;
use AiCore\Contracts\InteractiveTransferPort;
use AiCore\Domain\Compliance\Enums\AdequacyStatus;
use AiCore\Domain\Compliance\Enums\RknVerdict;
use AiCore\Domain\Models\AiPrimaryCollection;
use Database\Seeders\SetDefinitionsSeeder;
use DateTimeImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Platform\Database\Seeders\SetScopeLevelsSeeder;
use RuntimeException;
use SchoolOrg\Domain\Models\School;
use Tests\System\Fixtures\SchoolOrgScopeLevelsSeeder;

require_once __DIR__.'/support.php';

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(SetScopeLevelsSeeder::class);
    $this->seed(SetDefinitionsSeeder::class);
    $this->seed(SchoolOrgScopeLevelsSeeder::class);
    config()->set('aicore.interactive_adapters', [
        'fake_interactive_foreign' => ['residency' => 'foreign', 'kinds' => ['llm', 'stt', 'tts', 'avatar']],
    ]);
});

afterEach(fn () => app(TenantContext::class)->clear());

it('writes the child transcript in the RF database before the external call', function (): void {
    $school = School::factory()->create();
    $student = User::factory()->create();
    $actor = User::factory()->create();
    $recipient = crossBorderRecipient($actor, AdequacyStatus::NonAdequate, dpa: true);
    crossBorderNotification($actor, $recipient, new DateTimeImmutable('2026-08-03'), RknVerdict::Allowed);
    crossBorderConsent(['school' => $school, 'student' => $student, 'actor' => $actor]);
    crossBorderEnable($school);

    $spy = new class implements InteractiveTransferPort
    {
        public int $calls = 0;

        public function invoke(string $adapterName, string $kind, string $body): void
        {
            if (! AiPrimaryCollection::query()->where('body', $body)->exists()) {
                throw new RuntimeException('transfer-before-local-store');
            }
            $this->calls++;
        }
    };
    app()->instance(InteractiveTransferPort::class, $spy);

    app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($student, $school, $spy): void {
        expect(fn () => $spy->invoke(adapterName: 'fake_interactive_foreign', kind: 'llm', body: 'ещё не записано'))
            ->toThrow(RuntimeException::class, 'transfer-before-local-store');

        $decision = app(DispatchInteractiveTransfer::class)->execute(
            studentId: $student->id,
            schoolId: $school->id,
            adapterName: 'fake_interactive_foreign',
            kind: 'llm',
            body: 'Голос ребёнка',
            asOf: new DateTimeImmutable('2026-09-22'),
        );

        expect($decision->allowed)->toBeTrue()
            ->and(AiPrimaryCollection::query()->where('body', 'Голос ребёнка')->exists())->toBeTrue();
    });

    expect($spy->calls)->toBe(1);
});
