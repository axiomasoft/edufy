<?php

declare(strict_types=1);

namespace Tests\Feature\Enrollment;

use Contingent\Domain\Models\EnrollmentOrder;
use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\StudentEnrollment;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use SchoolOrg\Tests\Support\AuditRecord as AuditLog;
use SchoolOrg\Tests\Support\OutboxEvent as DomainEventOutbox;
use Symfony\Component\Process\Process;
use Tests\TestCase;

require_once __DIR__.'/bootstrap.php';

final class ConcurrentEnrollmentTest extends TestCase
{
    use DatabaseMigrations;

    public function test_parallel_activations_serialize_and_create_exactly_one_episode(): void
    {
        $fixture = enrollmentFixture();
        $order = app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), fn (): string => EnrollmentOrder::factory()->create(['school_id' => $fixture['school']->id])->id);
        $barrier = storage_path('framework/testing/enrollment-'.Str::uuid());
        if (! is_dir(dirname($barrier))) {
            mkdir(dirname($barrier), 0755, true);
        }
        file_put_contents($barrier.'.json', json_encode(['order' => $order, 'school' => $fixture['school']->id, 'student' => $fixture['student']->id, 'actor' => $fixture['actor']->id, 'class' => $fixture['class']->id, 'barrier' => $barrier], JSON_THROW_ON_ERROR));
        $worker = __DIR__.'/Fixtures/enrollment-worker.php';
        $first = new Process([PHP_BINARY, $worker, $barrier.'.json', 'a'], base_path(), timeout: 25);
        $second = new Process([PHP_BINARY, $worker, $barrier.'.json', 'b'], base_path(), timeout: 25);
        try {
            $first->start();
            $this->await(fn (): bool => is_file($barrier.'.ready'), $first);
            $second->start();
            // Prove the second real connection is waiting on the first one's lock.
            $this->await(function (): bool {
                $row = DB::selectOne("select count(*) as count from pg_stat_activity where application_name = 'edufy-enroll-p25-b' and wait_event_type = 'Lock'");
                if (! is_object($row) || ! isset($row->count)) {
                    return false;
                }

                $count = $row->count ?? null;

                return is_int($count) || (is_string($count) && is_numeric($count)) ? (int) $count > 0 : false;
            }, $second);
            touch($barrier.'.release');
            $first->wait();
            $second->wait();
            $this->assertTrue($first->isSuccessful(), $first->getErrorOutput());
            $this->assertTrue($second->isSuccessful(), $second->getErrorOutput());
            $firstPayload = json_decode($first->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            $secondPayload = json_decode($second->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            $this->assertIsArray($firstPayload);
            $this->assertIsArray($secondPayload);
            $this->assertSame('activated', $firstPayload['result'] ?? null);
            $this->assertSame('active-school-enrollment-exists', $secondPayload['result'] ?? null);
            app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), function (): void {
                $this->assertSame(1, SchoolEnrollment::query()->count());
                $this->assertSame(1, StudentEnrollment::query()->count());
                $this->assertSame(1, AuditLog::query()->where('action', 'enrollment.activate')->count());
                $this->assertSame(1, DomainEventOutbox::query()->where('name', 'contingent.enrollment.activated')->count());
            });
        } finally {
            $first->stop();
            $second->stop();
            $paths = glob($barrier.'.*');
            if (is_array($paths)) {
                foreach ($paths as $path) {
                    unlink($path);
                }
            }
        }
    }

    private function await(callable $condition, Process $process): void
    {
        $deadline = microtime(true) + 10;
        while (! $condition()) {
            if (! $process->isRunning() || microtime(true) > $deadline) {
                $this->fail('Enrollment barrier failed: '.$process->getErrorOutput().$process->getOutput());
            }
            usleep(20000);
        }
    }
}
