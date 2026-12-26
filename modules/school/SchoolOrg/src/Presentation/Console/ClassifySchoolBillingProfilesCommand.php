<?php

declare(strict_types=1);

namespace SchoolOrg\Presentation\Console;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use RuntimeException;
use SchoolOrg\Application\Onboarding\UpdateSchoolBillingMode;
use SchoolOrg\Domain\Enums\SchoolBillingMode;
use SchoolOrg\Domain\Enums\SchoolOwnershipKind;
use SchoolOrg\Domain\Models\School;
use Throwable;

final class ClassifySchoolBillingProfilesCommand extends Command
{
    private const array FIELDS = ['actor_id', 'billing_mode', 'ownership_kind', 'school_id'];

    protected $signature = 'school:classify-billing-profiles {mapping : Path to an explicit CSV or JSON mapping}';

    protected $description = 'Classify pending school billing profiles from an explicit mapping';

    public function handle(UpdateSchoolBillingMode $update, TenantContext $tenant): int
    {
        try {
            $mapping = $this->readMapping((string) $this->argument('mapping'));
            foreach ($mapping as $schoolId => [$kind, $mode, $actorId]) {
                $school = $tenant->runFor(new TenantKey('school', $schoolId), fn (): School => School::query()->findOrFail($schoolId));
                if ($school->billing_classification_status === 'classified') {
                    if ($school->ownership_kind !== $kind || $school->billing_mode !== $mode) {
                        throw new RuntimeException("School {$schoolId} already has a different billing profile.");
                    }

                    continue;
                }

                $update->execute($schoolId, $kind, $mode, $actorId, $school->billing_profile_revision);
            }
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /** @return array<string, array{SchoolOwnershipKind, SchoolBillingMode, string}> */
    private function readMapping(string $path): array
    {
        if (! is_file($path) || ! is_readable($path)) {
            throw new RuntimeException('Billing profile mapping must be a readable file.');
        }

        $rows = match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
            'csv' => $this->readCsv($path),
            'json' => json_decode(file_get_contents($path), false, flags: JSON_THROW_ON_ERROR),
            default => throw new RuntimeException('Billing profile mapping must be a CSV or JSON file.'),
        };
        if (! is_array($rows) || ! array_is_list($rows)) {
            throw new RuntimeException('Billing profile mapping must contain a list of rows.');
        }

        $mapping = [];
        foreach ($rows as $index => $row) {
            $row = (array) $row;
            $number = $index + 1;
            if (! $this->hasMappingFields(array_keys($row)) || count(array_filter($row, 'is_string')) !== count(self::FIELDS)) {
                throw new RuntimeException("Invalid fields in billing profile mapping row {$number}.");
            }

            $schoolId = strtolower($row['school_id']);
            $actorId = strtolower($row['actor_id']);
            $kind = SchoolOwnershipKind::tryFrom($row['ownership_kind']);
            $mode = SchoolBillingMode::tryFrom($row['billing_mode']);
            $validActor = preg_match('/^[0-9a-f]{8}-(?:[0-9a-f]{4}-){2}[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D', $actorId) === 1;
            if (! Str::isUuid($schoolId) || ! $validActor || $kind === null || $mode === null || isset($mapping[$schoolId])) {
                throw new RuntimeException("Invalid or duplicate billing profile mapping row {$number}.");
            }

            $mode->assertCompatibleWith($kind);
            $mapping[$schoolId] = [$kind, $mode, $actorId];
        }

        return $mapping;
    }

    /** @return list<array<string, string|null>> */
    private function readCsv(string $path): array
    {
        $stream = fopen($path, 'rb');
        if ($stream === false) {
            throw new RuntimeException('Cannot open CSV billing profile mapping.');
        }

        try {
            $header = fgetcsv($stream, escape: '');
            if ($header === false || ! $this->hasMappingFields($header)) {
                throw new RuntimeException('CSV header must contain school_id, ownership_kind, billing_mode and actor_id.');
            }

            $rows = [];
            while (($values = fgetcsv($stream, escape: '')) !== false) {
                if ($values === [null]) {
                    continue;
                }
                if (count($values) !== count($header)) {
                    throw new RuntimeException('CSV billing profile row does not match the header.');
                }
                $rows[] = array_combine($header, $values);
            }

            return $rows;
        } finally {
            fclose($stream);
        }
    }

    private function hasMappingFields(array $fields): bool
    {
        sort($fields);

        return $fields === self::FIELDS;
    }
}
