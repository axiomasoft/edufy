<?php

declare(strict_types=1);

namespace Notifications\Tests\Unit;

use Edufy\Testing\ServiceTestCase;
use Notifications\Infrastructure\Detectors\DigestFlagWriterDetector;

final class DigestFlagWriterDetectorTest extends ServiceTestCase
{
    private string $fixture;

    private string $modules;

    protected function setUp(): void
    {
        parent::setUp();
        $this->modules = dirname(base_path(), 2).'/modules';
        $this->fixture = storage_path('digest-source-audit-'.bin2hex(random_bytes(5)));
        mkdir($this->fixture.'/bootstrap/catalog', 0o700, true);
        file_put_contents($this->fixture.'/bootstrap/catalog/capabilities.json', json_encode(['capabilities' => [
            'notifications.detectors.source_audit' => ['available' => true, 'owner' => 'notifications'],
        ]], JSON_THROW_ON_ERROR));
        $this->app->setBasePath($this->fixture);
    }

    public function test_scans_native_sources_and_preserves_the_writer_and_detector_exceptions(): void
    {
        $this->source('notifications/Notifications/src/Application/Digest/DigestJob.php', 'delivered_in_digest => true');
        $this->source('notifications/Notifications/src/Infrastructure/Detectors/Self.php', 'delivered_in_digest => true');
        $this->source('school/Journal/src/Application/BadWriter.php', 'delivered_in_digest => true');
        $this->source('school/Journal/src/Application/Unread.php', 'delivered_in_digest => false');
        $this->source('school/Journal/tests/Bad.php', 'delivered_in_digest => true');
        self::assertSame(['modules/school/Journal/src/Application/BadWriter.php'], (new DigestFlagWriterDetector)->violatingFiles($this->fixture.'/modules'));
    }

    public function test_empty_tree_fails_instead_of_reporting_no_violations(): void
    {
        mkdir($this->fixture.'/modules');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Empty module source audit');
        (new DigestFlagWriterDetector)->violatingFiles($this->fixture.'/modules');
    }

    public function test_missing_tree_fails_instead_of_reporting_no_violations(): void
    {
        $this->expectException(\RuntimeException::class);
        (new DigestFlagWriterDetector)->violatingFiles($this->fixture.'/missing');
    }

    public function test_repository_baseline_has_no_other_digest_flag_writers(): void
    {
        self::assertSame([], (new DigestFlagWriterDetector)->violatingFiles($this->modules));
    }

    private function source(string $path, string $source): void
    {
        $file = $this->fixture.'/modules/'.$path;
        if (! is_dir(dirname($file))) {
            mkdir(dirname($file), 0o700, true);
        }
        file_put_contents($file, '<?php '.$source);
    }
}
