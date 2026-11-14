<?php

declare(strict_types=1);

namespace Files\Tests\Unit;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Testing\ServiceTestCase;
use Files\Application\UploadFile;
use Files\Contracts\AttachmentKind;
use Files\Infrastructure\Storage\FilesDisk;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;

final class FilesDiskBoundaryTest extends ServiceTestCase
{
    public static function unsafeKeys(): array
    {
        return [['../private.txt'], ['/private.txt'], ['versions/../private.txt'], ['versions\\..\\private.txt'], ["versions/\0private.txt"], ['C:\\private.txt']];
    }

    #[DataProvider('unsafeKeys')]
    public function test_rejects_unsafe_keys_before_disk_io_or_metadata_write(string $key): void
    {
        $disk = new FilesDisk;
        self::assertFalse($disk->exists($key));
        $disk->delete($key);
        foreach ([fn () => $disk->get($key), fn () => $disk->put($key, 'secret'),
            fn () => (new UploadFile(app(TenantContext::class)))->upload('local', $key, 'private.txt', 'text/plain', 6,
                AttachmentKind::Document, '01920000-0000-7000-8000-000000000001')] as $attempt) {
            try {
                $attempt();
                self::fail('An unsafe file key must be refused before access.');
            } catch (InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    public function test_preserves_relative_key_bytes_and_cleanup(): void
    {
        $disk = new FilesDisk;
        $key = 'versions/01920000-0000-7000-8000-000000000001';
        $bytes = "file\0bytes\n";
        try {
            $disk->put($key, $bytes);
            self::assertTrue($disk->exists($key));
            self::assertSame($bytes, $disk->get($key));
        } finally {
            $disk->delete($key);
        }
        self::assertFalse($disk->exists($key));
    }
}
