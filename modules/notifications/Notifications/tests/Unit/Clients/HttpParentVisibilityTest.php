<?php

declare(strict_types=1);

use Composer\Autoload\ClassLoader;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Testing\DoubleServer;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Notifications\Infrastructure\Clients\School\HttpParentVisibility;
use Psr\Http\Message\ResponseInterface;

/** Consumer adapter against the school contract double (component result, not integration). */
const NOTIF_SCHOOL = '01920000-0000-7000-8000-0000000006a1';
const NOTIF_PARENT = '01920000-0000-7000-8000-0000000006b1';
const NOTIF_MARK = '01920000-0000-7000-8000-0000000006c1';
const NOTIF_OTHER = '01920000-0000-7000-8000-0000000006c2';

function notificationsContracts(): string
{
    for ($dir = __DIR__; $dir !== dirname($dir); $dir = dirname($dir)) {
        if (is_dir($dir.'/contracts/_shared') && is_dir($dir.'/contracts/school')) {
            return $dir.'/contracts';
        }
    }
    throw new RuntimeException('contracts/ not found above the test');
}

beforeEach(function (): void {
    $run = getenv('TEST_RUN_ID') ?: 'local';
    $autoload = dirname((string) (new ReflectionClass(ClassLoader::class))->getFileName(), 2).'/autoload.php';
    $catalog = new ContractCatalog(notificationsContracts());
    $this->double = (new DoubleServer($catalog->contractsDir, 'school', 'notifications',
        sys_get_temp_dir().'/edufy-wire-'.$run.'/notif-school-'.bin2hex(random_bytes(4)), $autoload))->start();
    $this->history = [];
    $stack = $this->stack = HandlerStack::create();
    $stack->push(Middleware::history($this->history));
    $this->visibility = new HttpParentVisibility(new WireClient($catalog, $this->double->endpoint(), ['default' => 0.3], new Client(['handler' => $stack])),
        fn (string $purpose): CallContext => new CallContext(CallContext::uuid(), CallContext::uuid(), ['type' => 'school', 'owner' => 'school', 'id' => NOTIF_SCHOOL, 'purpose' => $purpose]));
    $this->at = new DateTimeImmutable('2026-10-12T08:00:00+00:00');
});

afterEach(function (): void {
    $this->double->stop();
});

it('takes only exact kind and id confirmations, leaving omitted items invisible', function (string $method, string $kind, string $otherKind): void {
    $this->double->plan([
        'school.parent_visibility.check' => ['scenario' => 'success', 'data' => ['result' => ['items' => [
            ['kind' => $kind, 'id' => NOTIF_MARK, 'visible' => true],
            ['kind' => $otherKind, 'id' => NOTIF_MARK, 'visible' => false],
            ['kind' => $otherKind, 'id' => NOTIF_OTHER, 'visible' => true],
            ['kind' => $kind, 'id' => NOTIF_SCHOOL, 'visible' => true],
            ['kind' => $kind, 'id' => NOTIF_PARENT, 'visible' => false],
        ]]]],
    ]);

    expect($this->visibility->{$method}([NOTIF_MARK, NOTIF_OTHER, NOTIF_PARENT], NOTIF_PARENT, $this->at))
        ->toBe([NOTIF_MARK => true, NOTIF_OTHER => false, NOTIF_PARENT => false]);
})->with(['marks' => ['marks', 'mark', 'behavior'], 'behavior' => ['behavior', 'behavior', 'mark']]);

it('does not call school for empty inputs', function (): void {
    expect($this->visibility->marks([], NOTIF_PARENT, $this->at))->toBe([])
        ->and($this->visibility->behavior([], NOTIF_PARENT, $this->at))->toBe([])
        ->and($this->history)->toBe([]);
});

it('keeps every requested id invisible when school confirms no items', function (string $method): void {
    $this->double->plan(['school.parent_visibility.check' => ['scenario' => 'success', 'data' => ['result' => ['items' => []]]]]);

    expect($this->visibility->{$method}([NOTIF_MARK, NOTIF_OTHER], NOTIF_PARENT, $this->at))
        ->toBe([NOTIF_MARK => false, NOTIF_OTHER => false]);
})->with(['marks', 'behavior']);

it('fails closed on an unknown pending answer', function (string $method, string $kind): void {
    $this->double->plan(['school.parent_visibility.check' => ['scenario' => 'success', 'data' => ['result' => ['items' => [
        ['kind' => $kind, 'id' => NOTIF_MARK, 'visible' => true],
    ]]]]]);
    $this->stack->push(Middleware::mapResponse(static function (ResponseInterface $response): ResponseInterface {
        $body = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $body['status'] = 'pending';

        return new Response(200, ['Content-Type' => 'application/json'], json_encode($body, JSON_THROW_ON_ERROR));
    }));

    expect(fn () => $this->visibility->{$method}([NOTIF_MARK], NOTIF_PARENT, $this->at))
        ->toThrow(CapabilityUnavailable::class);
})->with(['marks' => ['marks', 'mark'], 'behavior' => ['behavior', 'behavior']]);

it('does not return earlier confirmations when a later batch is unavailable', function (string $method, string $kind): void {
    $ids = array_map(static fn (int $n): string => sprintf('01920000-0000-7000-8000-%012x', $n), range(1, 201));
    $this->double->plan(['school.parent_visibility.check' => ['scenario' => 'success', 'data' => ['result' => ['items' => [
        ['kind' => $kind, 'id' => $ids[0], 'visible' => true],
    ]]]]]);
    $responses = 0;
    $this->stack->push(Middleware::mapResponse(static function (ResponseInterface $response) use (&$responses): ResponseInterface {
        return ++$responses === 1 ? $response : new Response(503);
    }));

    expect(fn () => $this->visibility->{$method}($ids, NOTIF_PARENT, $this->at))->toThrow(CapabilityUnavailable::class);
    expect($this->history)->toHaveCount(2);
})->with(['marks' => ['marks', 'mark'], 'behavior' => ['behavior', 'behavior']]);

it('deduplicates and batches each kind with the parent, time and school context', function (string $method, string $kind, int $count): void {
    $ids = array_map(static fn (int $n): string => sprintf('01920000-0000-7000-8000-%012x', $n), range(1, $count));
    $this->double->plan([
        'school.parent_visibility.check' => ['scenario' => 'success', 'data' => ['result' => ['items' => [
            ['kind' => $kind, 'id' => $ids[0], 'visible' => true],
            ['kind' => $kind, 'id' => $ids[$count - 1], 'visible' => true],
        ]]]],
    ]);

    $expected = array_fill_keys($ids, false);
    $expected[$ids[0]] = $expected[$ids[$count - 1]] = true;
    expect($this->visibility->{$method}([...$ids, ...$ids], NOTIF_PARENT, $this->at))->toBe($expected)
        ->and($this->history)->toHaveCount((int) ceil($count / 200));
    foreach ($this->history as $index => $exchange) {
        $request = $exchange['request'];
        $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
        expect($request->getUri()->getPath())->toBe('/internal/v1/parent-visibility/check')
            ->and($body['payload'])->toBe([
                'items' => array_map(static fn (string $id): array => ['kind' => $kind, 'id' => $id], array_slice($ids, $index * 200, 200)),
                'parent_id' => NOTIF_PARENT,
                'at' => $this->at->format(DateTimeInterface::RFC3339),
            ])
            ->and($body['scope'])->toBe(['type' => 'school', 'owner' => 'school', 'id' => NOTIF_SCHOOL, 'purpose' => 'parent_visibility.check']);
    }
})->with(['marks' => ['marks', 'mark'], 'behavior' => ['behavior', 'behavior']])->with([200, 201, 401]);

it('fails closed when school denies, is unknown or returns an invalid answer', function (string $method, string $scenario, array $extra): void {
    $this->double->plan(['school.parent_visibility.check' => ['scenario' => $scenario, ...$extra]]);

    try {
        $this->visibility->{$method}([NOTIF_MARK], NOTIF_PARENT, $this->at);
        $this->fail('expected CapabilityUnavailable');
    } catch (CapabilityUnavailable $e) {
        expect($e->owner)->toBe('school')->and($e->operation)->toBe('notifications.school.parent_visibility.'.$method);
    }
    expect($this->history)->toHaveCount(1);
})->with(['marks', 'behavior'])->with([
    'unavailable' => ['unavailable', []],
    'reject' => ['reject', []],
    'timeout' => ['timeout', ['delay_ms' => 900]],
    'legacy response' => ['success', ['data' => ['result' => [['id' => NOTIF_MARK, 'visible' => true]]]]],
    'nonboolean visibility' => ['success', ['data' => ['result' => ['items' => [['kind' => 'mark', 'id' => NOTIF_MARK, 'visible' => 'true']]]]]],
]);
