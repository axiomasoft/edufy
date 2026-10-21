<?php

declare(strict_types=1);

use Clubs\Infrastructure\Clients\School\HttpSchoolIntervals;
use Clubs\Infrastructure\Clients\School\HttpSchoolParticipants;
use Composer\Autoload\ClassLoader;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Testing\DoubleServer;

/** School consumer adapters for school.intervals.check and school.participants.read against the school contract double. */
beforeEach(function (): void {
    $run = getenv('TEST_RUN_ID') ?: 'local';
    $autoload = dirname((string) (new ReflectionClass(ClassLoader::class))->getFileName(), 2).'/autoload.php';
    $catalog = new ContractCatalog(clubsSchoolContracts());
    $this->double = (new DoubleServer($catalog->contractsDir, 'school', 'academy',
        sys_get_temp_dir().'/edufy-wire-'.$run.'/clubs-school-'.bin2hex(random_bytes(4)), $autoload))->start();
    $client = new WireClient($catalog, $this->double->endpoint(), ['default' => 0.3]);
    $context = fn (string $school, string $purpose): CallContext => new CallContext(CallContext::uuid(), CallContext::uuid(), ['type' => 'school', 'owner' => 'school', 'id' => $school, 'purpose' => $purpose]);
    $this->intervals = new HttpSchoolIntervals($client, $context);
    $this->participants = new HttpSchoolParticipants($client, $context);
    $this->at = new DateTimeImmutable('2026-10-12T12:00:00+00:00');
});

afterEach(function (): void {
    $this->double->stop();
});

it('returns overlaps in interval order and refuses an incomplete answer', function (): void {
    $intervals = [['student_id' => CLUBS_A, 'starts_at' => $this->at, 'ends_at' => $this->at->modify('+1 hour')],
        ['student_id' => CLUBS_B, 'starts_at' => $this->at, 'ends_at' => $this->at->modify('+1 hour')]];
    $this->double->plan(['school.intervals.check' => ['scenario' => 'success', 'data' => ['result' => ['outcomes' => [
        ['index' => 1, 'overlaps' => false], ['index' => 0, 'overlaps' => true]]]]]]);
    expect($this->intervals->overlaps(CLUBS_SCHOOL, $intervals))->toBe([true, false]);

    $this->double->plan(['school.intervals.check' => ['scenario' => 'success', 'data' => ['result' => ['outcomes' => [['index' => 0, 'overlaps' => false]]]]]]);
    expect(fn () => $this->intervals->overlaps(CLUBS_SCHOOL, $intervals))->toThrow(CapabilityUnavailable::class);
    $this->double->plan(['school.intervals.check' => ['scenario' => 'unavailable']]);
    expect(fn () => $this->intervals->overlaps(CLUBS_SCHOOL, $intervals))->toThrow(CapabilityUnavailable::class);
});

it('pages participants and fails closed when the school does not answer', function (): void {
    $this->double->plan(['school.participants.read' => ['scenario' => 'success', 'data' => ['result' => ['participant_ids' => [CLUBS_A, CLUBS_B], 'next_cursor' => CLUBS_B]]]]);
    expect($this->participants->page(CLUBS_SCHOOL, null))->toBe(['ids' => [CLUBS_A, CLUBS_B], 'next' => CLUBS_B]);
    $this->double->plan(['school.participants.read' => ['scenario' => 'reject']]);
    expect(fn () => $this->participants->page(CLUBS_SCHOOL, CLUBS_B))->toThrow(CapabilityUnavailable::class);
});
