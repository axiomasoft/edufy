<?php

declare(strict_types=1);

namespace Edufy\Runtime\Tests;

use Edufy\Runtime\FileSecrets;
use Illuminate\Filesystem\Filesystem;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class FileSecretsTest extends TestCase
{
    private string $directory;

    private string $appKey;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/edufy-file-secrets-'.bin2hex(random_bytes(8));
        mkdir($this->directory, 0700);
        $this->appKey = 'base64:'.base64_encode(random_bytes(32));
        file_put_contents($this->directory.'/app_key', $this->appKey."\n");
        file_put_contents($this->directory.'/wire.json', '{}');
        putenv('EDUFY_RUNTIME_SECRET_FILES=1');
        putenv('EDUFY_WIRE_CREDENTIAL_NAMES=SCHOOL_GOVERNMENT_CREDENTIAL');
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->directory);
    }

    public function test_owner_loads_legacy_files_from_an_explicit_directory_before_config_boots(): void
    {
        putenv('DB_CONNECTION=pgsql');
        putenv('EDUFY_RUNTIME_SECRETS_DIR='.$this->directory.'/absent');
        $token = str_repeat('t', 32);
        file_put_contents($this->directory.'/db_password', "owner-fixture\n");
        file_put_contents($this->directory.'/wire.json', json_encode(['SCHOOL_GOVERNMENT_CREDENTIAL' => $token]));
        FileSecrets::load($this->directory);

        foreach (['APP_KEY' => $this->appKey, 'DB_PASSWORD' => 'owner-fixture', 'SCHOOL_GOVERNMENT_CREDENTIAL' => $token] as $name => $value) {
            self::assertSame($value, getenv($name));
            self::assertSame($value, $_SERVER[$name]);
            self::assertSame($value, $_ENV[$name]);
        }
    }

    public function test_owner_loads_canonical_files_from_the_environment_directory(): void
    {
        rename($this->directory.'/app_key', $this->directory.'/APP_KEY');
        file_put_contents($this->directory.'/DB_PASSWORD', "canonical-fixture\n");
        putenv('DB_CONNECTION=pgsql');
        putenv('EDUFY_RUNTIME_SECRETS_DIR='.$this->directory);

        FileSecrets::load('');

        self::assertSame($this->appKey, getenv('APP_KEY'));
        self::assertSame('canonical-fixture', getenv('DB_PASSWORD'));
    }

    public function test_equal_trimmed_duplicates_use_the_canonical_file(): void
    {
        file_put_contents($this->directory.'/APP_KEY', $this->appKey."\r\n");
        file_put_contents($this->directory.'/app_key', ' '.$this->appKey."\n");
        putenv('DB_CONNECTION');

        FileSecrets::load($this->directory);

        self::assertSame($this->appKey, getenv('APP_KEY'));
    }

    public function test_conflicting_duplicate_keys_fail_before_exporting_secrets(): void
    {
        file_put_contents($this->directory.'/APP_KEY', 'base64:'.base64_encode(random_bytes(32)));
        putenv('APP_KEY=original');
        try {
            FileSecrets::load($this->directory);
            self::fail('Accepted conflicting keys');
        } catch (RuntimeException $error) {
            self::assertSame('Ambiguous duplicate secret file: APP_KEY/app_key.', $error->getMessage());
        }
        self::assertSame('original', getenv('APP_KEY'));
    }

    public function test_bff_loads_without_a_database_file(): void
    {
        rename($this->directory.'/app_key', $this->directory.'/APP_KEY');
        putenv('EDUFY_RUNTIME_SECRETS_DIR='.$this->directory);
        putenv('DB_CONNECTION');
        putenv('DB_PASSWORD');
        FileSecrets::load();
        self::assertSame($this->appKey, getenv('APP_KEY'));
        self::assertFalse(getenv('DB_PASSWORD'));
    }

    public function test_environment_mode_never_reads_the_mounts(): void
    {
        putenv('EDUFY_RUNTIME_SECRET_FILES');
        putenv('APP_KEY=existing-value');
        FileSecrets::load($this->directory.'/absent');
        self::assertSame('existing-value', getenv('APP_KEY'));
    }

    public function test_rejects_an_invalid_mounted_application_key(): void
    {
        file_put_contents($this->directory.'/app_key', 'base64:YWJj');
        $this->expectException(RuntimeException::class);
        FileSecrets::load($this->directory);
    }

    public function test_rejects_a_multiline_mounted_database_password(): void
    {
        putenv('DB_CONNECTION=pgsql');
        file_put_contents($this->directory.'/db_password', "first\nsecond");
        $this->expectException(RuntimeException::class);
        FileSecrets::load($this->directory);
    }

    public static function invalidDocuments(): array
    {
        return [
            'missing file' => [null],
            'invalid json' => ['{'],
            'list' => ['[]'],
            'unscoped setting' => ['{"APP_ENV":"private-fixture-marker"}'],
            'another caller' => ['{"AI_GOVERNMENT_CREDENTIAL":"private-fixture-marker-another-caller"}'],
            'short token' => ['{"SCHOOL_GOVERNMENT_CREDENTIAL":"private-fixture-marker"}'],
            'multiline token' => ['{"SCHOOL_GOVERNMENT_CREDENTIAL":"private-fixture-marker-with-newline-\n"}'],
        ];
    }

    #[DataProvider('invalidDocuments')]
    public function test_invalid_documents_fail_before_exporting_any_values(?string $document): void
    {
        putenv('APP_KEY=original');
        putenv('DB_CONNECTION=pgsql');
        putenv('DB_PASSWORD=original');
        file_put_contents($this->directory.'/db_password', 'different');
        if ($document === null) {
            unlink($this->directory.'/wire.json');
        } else {
            file_put_contents($this->directory.'/wire.json', $document);
        }
        try {
            FileSecrets::load($this->directory);
            self::fail('Accepted an invalid mount');
        } catch (RuntimeException $exception) {
            self::assertStringNotContainsString('private-fixture-marker', $exception->getMessage());
        }
        self::assertSame('original', getenv('APP_KEY'));
        self::assertSame('original', getenv('DB_PASSWORD'));
    }
}
