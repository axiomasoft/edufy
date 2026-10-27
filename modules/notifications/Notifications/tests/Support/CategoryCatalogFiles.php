<?php

declare(strict_types=1);

namespace Notifications\Tests\Support;

use Edufy\Wire\Contracts\ContractCatalog;
use Illuminate\Support\Facades\File;

/** Writable catalog fixtures stay under this runner's guarded test storage. */
final readonly class CategoryCatalogFiles
{
    public string $directory;

    public string $sourceDirectory;

    public function __construct()
    {
        $this->sourceDirectory = app(ContractCatalog::class)->contractsDir;
        $this->directory = storage_path('framework/testing/category-catalog-'.bin2hex(random_bytes(8)));
        File::makeDirectory($this->directory.'/_shared', recursive: true);
        foreach (glob($this->sourceDirectory.'/*/notifications/v1/categories.json') as $file) {
            $target = $this->path(basename(dirname($file, 3)));
            File::ensureDirectoryExists(dirname($target));
            File::copy($file, $target);
        }
        app()->instance(ContractCatalog::class, new ContractCatalog($this->directory));
    }

    public function path(string $producer): string
    {
        return $this->directory.'/'.$producer.'/notifications/v1/categories.json';
    }

    public function read(string $producer): array
    {
        return json_decode(File::get($this->path($producer)), true, flags: JSON_THROW_ON_ERROR);
    }

    public function write(string $producer, array $document): void
    {
        File::ensureDirectoryExists(dirname($this->path($producer)));
        File::put($this->path($producer), json_encode($document, JSON_THROW_ON_ERROR));
    }

    public function cleanup(): void
    {
        File::deleteDirectory($this->directory);
    }

    /** Complete normalized registrations at c8cc7f1e, plus RecordManualCrisisInbox's native floor. */
    public static function expected(): array
    {
        $all = ['inapp', 'push', 'email', 'sms'];
        $groups = [
            ['ai', 'AiCore', 'aicore', ['ai_summaries' => $all, 'crisis' => $all, 'aicore_billing' => ['inapp']]],
            ['commerce', 'Billing', 'billing', ['billing' => $all]],
            ['commerce', 'Marketplace', 'marketplace', ['marketplace' => ['inapp']]],
            ['community', 'Messenger', 'messenger', ['messages' => $all]],
            ['community', 'Social', 'social', ['social' => $all]],
            ['government', 'Government', 'gov', ['government' => ['inapp']]],
            ['moderation', 'Moderation', 'moderation', ['moderation' => $all]],
            ['public', 'Showcase', 'showcase', ['showcase' => ['inapp']]],
            ['school', 'Contingent', 'contingent', ['enrollment' => $all, 'contingent_schedule' => ['inapp'], 'contingent_vetting' => ['inapp']]],
            ['school', 'Journal', 'journal', ['grades' => $all, 'homework' => $all, 'attendance' => $all, 'behavior' => $all, 'schedule' => $all]],
            ['school', 'Clubs', 'clubs', ['clubs' => ['inapp']]],
        ];
        $expected = [];
        foreach ($groups as [$producer, $name, $short, $categories]) {
            foreach ($categories as $key => $channels) {
                $expected[$key] = ['producer' => $producer, 'owner_module' => $short, 'allowed_channels' => $channels,
                    'description' => $name.': '.$key, 'is_crisis_floor' => $key === 'crisis', 'default_enabled' => true, 'is_active' => true];
            }
        }
        $expected['moderation_crisis'] = ['producer' => 'moderation', 'owner_module' => 'moderation', 'allowed_channels' => ['inapp'],
            'description' => 'Mandatory manual moderation review', 'is_crisis_floor' => true, 'default_enabled' => true, 'is_active' => true];
        ksort($expected);

        return $expected;
    }
}
