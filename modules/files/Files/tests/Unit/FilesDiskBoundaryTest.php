<?php

declare(strict_types=1);

namespace Files\Tests\Unit;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Testing\ServiceTestCase;
use Files\Application\UploadFile;
use Files\Contracts\AttachmentKind;
use Files\Infrastructure\Storage\FilesDisk;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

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
        foreach ([fn () => $disk->get($key), fn () => $disk->put($key, 'secret'), fn () => $disk->delete($key),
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

    public function test_rejects_symlinked_keys_and_ancestors(): void
    {
        $disk = new FilesDisk;
        $suffix = (string) Str::uuid7();
        $outside = storage_path('app/outside-'.$suffix);
        $root = storage_path('app/files');
        $links = [
            'directory-'.$suffix => $outside,
            'file-'.$suffix => $outside.'/target',
            'dangling-'.$suffix => $outside.'/missing',
        ];
        File::ensureDirectoryExists($root);
        File::ensureDirectoryExists($outside);
        try {
            File::put($outside.'/target', 'outside bytes');
            foreach ($links as $link => $target) {
                self::assertTrue(symlink($target, $root.'/'.$link));
            }
            foreach (['directory-'.$suffix.'\\target', 'file-'.$suffix, 'dangling-'.$suffix] as $key) {
                self::assertFalse($disk->exists($key));
                foreach ([fn () => $disk->get($key), fn () => $disk->put($key, 'changed'), fn () => $disk->delete($key)] as $attempt) {
                    try {
                        $attempt();
                        self::fail('An operation accepted a symbolic link.');
                    } catch (InvalidArgumentException $error) {
                        self::assertSame('File storage key cannot traverse a symbolic link.', $error->getMessage());
                    }
                }
            }
            self::assertSame('outside bytes', File::get($outside.'/target'));
            self::assertFileDoesNotExist($outside.'/missing');
        } finally {
            foreach (array_keys($links) as $link) {
                if (is_link($root.'/'.$link)) {
                    unlink($root.'/'.$link);
                }
            }
            File::deleteDirectory($outside);
        }
    }

    public function test_preserves_relative_key_bytes_and_cleanup(): void
    {
        $disk = new FilesDisk;
        self::assertSame('files', $disk->diskName());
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
        $disk->delete($key);

        $this->expectException(RuntimeException::class);
        $disk->get($key);
    }
}
