<?php

declare(strict_types=1);

namespace ContentStudio\Domain\Content\ValueObjects;

use ContentStudio\Domain\Content\Enums\HumanContributionRole;
use DateTimeImmutable;
use InvalidArgumentException;

final readonly class ProductionManifest
{
    public const int CURRENT_SCHEMA_VERSION = 1;

    /**
     * @param  list<array{provider_adapter: string, model: string, version: string, job_type: string}>  $models
     * @param  list<array{ai_task_id: string, prompt_hash: string, agent_code: string|null, model: string|null}>  $aiTaskRefs
     * @param  list<array{role: string, user_id: string, at: string}>  $humanContributions
     */
    public function __construct(
        public int $schemaVersion,
        public bool $aiGenerated,
        public string $disclosureText,
        public array $models,
        public array $aiTaskRefs,
        public array $humanContributions,
        public DateTimeImmutable $builtAt,
    ) {}

    /** @param  array<string, mixed>  $value */
    public static function fromArray(array $value): self
    {
        if (! isset($value['schema_version']) || ! is_int($value['schema_version'])) {
            throw new InvalidArgumentException('production_manifest requires integer schema_version.');
        }

        if (! isset($value['ai_generated']) || ! is_bool($value['ai_generated'])) {
            throw new InvalidArgumentException('production_manifest requires boolean ai_generated.');
        }

        if (! isset($value['disclosure_text']) || ! is_string($value['disclosure_text']) || $value['disclosure_text'] === '') {
            throw new InvalidArgumentException('production_manifest requires non-empty disclosure_text.');
        }

        if (! isset($value['models']) || ! is_array($value['models'])) {
            throw new InvalidArgumentException('production_manifest requires models array.');
        }

        if (! isset($value['ai_task_refs']) || ! is_array($value['ai_task_refs'])) {
            throw new InvalidArgumentException('production_manifest requires ai_task_refs array.');
        }

        if (! isset($value['human_contributions']) || ! is_array($value['human_contributions'])) {
            throw new InvalidArgumentException('production_manifest requires human_contributions array.');
        }

        if (! isset($value['built_at']) || ! is_string($value['built_at'])) {
            throw new InvalidArgumentException('production_manifest requires built_at ISO-8601 string.');
        }

        self::assertModels($value['models']);
        self::assertAiTaskRefs($value['ai_task_refs']);
        self::assertHumanContributions($value['human_contributions']);

        return new self(
            schemaVersion: $value['schema_version'],
            aiGenerated: $value['ai_generated'],
            disclosureText: $value['disclosure_text'],
            models: $value['models'],
            aiTaskRefs: $value['ai_task_refs'],
            humanContributions: $value['human_contributions'],
            builtAt: new DateTimeImmutable($value['built_at']),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'schema_version' => $this->schemaVersion,
            'ai_generated' => $this->aiGenerated,
            'disclosure_text' => $this->disclosureText,
            'models' => $this->models,
            'ai_task_refs' => $this->aiTaskRefs,
            'human_contributions' => $this->humanContributions,
            'built_at' => $this->builtAt->format(DateTimeImmutable::ATOM),
        ];
    }

    /**
     * @param  array<mixed, mixed>  $models
     *
     * @phpstan-assert list<array{provider_adapter: string, model: string, version: string, job_type: string}> $models
     */
    private static function assertModels(array $models): void
    {
        if (! array_is_list($models)) {
            throw new InvalidArgumentException('production_manifest.models must be a list.');
        }
        foreach ($models as $index => $model) {
            if (! is_array($model)) {
                throw new InvalidArgumentException("production_manifest.models[{$index}] must be an object.");
            }

            foreach (['provider_adapter', 'model', 'version', 'job_type'] as $field) {
                if (! isset($model[$field]) || ! is_string($model[$field]) || $model[$field] === '') {
                    throw new InvalidArgumentException("production_manifest.models[{$index}].{$field} is required.");
                }
            }
        }
    }

    /**
     * @param  array<mixed, mixed>  $refs
     *
     * @phpstan-assert list<array{ai_task_id: string, prompt_hash: string, agent_code: string|null, model: string|null}> $refs
     */
    private static function assertAiTaskRefs(array $refs): void
    {
        if (! array_is_list($refs)) {
            throw new InvalidArgumentException('production_manifest.ai_task_refs must be a list.');
        }
        foreach ($refs as $index => $ref) {
            if (! is_array($ref)) {
                throw new InvalidArgumentException("production_manifest.ai_task_refs[{$index}] must be an object.");
            }

            if (! isset($ref['ai_task_id'], $ref['prompt_hash']) || ! is_string($ref['ai_task_id']) || ! is_string($ref['prompt_hash'])) {
                throw new InvalidArgumentException("production_manifest.ai_task_refs[{$index}] requires ai_task_id and prompt_hash.");
            }
            foreach (['agent_code', 'model'] as $field) {
                if (! array_key_exists($field, $ref) || $ref[$field] !== null && ! is_string($ref[$field])) {
                    throw new InvalidArgumentException("production_manifest.ai_task_refs[{$index}].{$field} must be a string or null.");
                }
            }
        }
    }

    /**
     * @param  array<mixed, mixed>  $contributions
     *
     * @phpstan-assert list<array{role: string, user_id: string, at: string}> $contributions
     */
    private static function assertHumanContributions(array $contributions): void
    {
        if (! array_is_list($contributions)) {
            throw new InvalidArgumentException('production_manifest.human_contributions must be a list.');
        }
        foreach ($contributions as $index => $row) {
            if (! is_array($row)) {
                throw new InvalidArgumentException("production_manifest.human_contributions[{$index}] must be an object.");
            }

            if (! isset($row['role'], $row['user_id'], $row['at']) || ! is_string($row['role']) || ! is_string($row['user_id']) || ! is_string($row['at'])) {
                throw new InvalidArgumentException("production_manifest.human_contributions[{$index}] requires role, user_id and at.");
            }

            HumanContributionRole::tryFrom($row['role']) ?? throw new InvalidArgumentException("production_manifest.human_contributions[{$index}].role is invalid.");
        }
    }
}
