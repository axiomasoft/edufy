<?php

declare(strict_types=1);

use Composer\Autoload\ClassLoader;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Testing\DoubleServer;
use Notifications\Infrastructure\Clients\School\HttpParentVisibility;

/** C1.2 consumer adapter against the school contract double (component result, not integration). */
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
    $this->visibility = new HttpParentVisibility(new WireClient($catalog, $this->double->endpoint(), ['default' => 0.3]),
        fn (string $purpose): CallContext => new CallContext(CallContext::uuid(), CallContext::uuid(), ['type' => 'school', 'owner' => 'school', 'id' => NOTIF_SCHOOL, 'purpose' => $purpose]));
    $this->at = new DateTimeImmutable('2026-10-12T08:00:00+00:00');
});

afterEach(function (): void {
    $this->double->stop();
});

it('takes only what the school confirms as visible', function (): void {
    $this->double->plan([
        'school.parent_visibility.marks' => ['scenario' => 'success', 'data' => ['result' => [['id' => NOTIF_MARK, 'visible' => true]]]],
        'school.parent_visibility.behavior' => ['scenario' => 'success', 'data' => ['result' => [['id' => NOTIF_MARK, 'visible' => false]]]],
    ]);

    expect($this->visibility->marks([NOTIF_MARK, NOTIF_OTHER], NOTIF_PARENT, $this->at))->toBe([NOTIF_MARK => true, NOTIF_OTHER => false])
        ->and($this->visibility->behavior([NOTIF_MARK], NOTIF_PARENT, $this->at))->toBe([NOTIF_MARK => false])
        ->and($this->visibility->marks([], NOTIF_PARENT, $this->at))->toBe([]);
});

it('fails closed when the school does not answer', function (string $scenario, array $extra): void {
    $this->double->plan(['school.parent_visibility.marks' => ['scenario' => $scenario, ...$extra]]);

    try {
        $this->visibility->marks([NOTIF_MARK], NOTIF_PARENT, $this->at);
        $this->fail('expected CapabilityUnavailable');
    } catch (CapabilityUnavailable $e) {
        expect($e->owner)->toBe('school')->and($e->operation)->toBe('notifications.school.parent_visibility.marks');
    }
})->with([
    'unavailable' => ['unavailable', []],
    'reject' => ['reject', []],
    'timeout' => ['timeout', ['delay_ms' => 900]],
]);
