<?php

declare(strict_types=1);

namespace ContentStudio\Application\Content\Pipeline;

use ContentStudio\Application\Content\Publication\ModulePublicationContext;
use ContentStudio\Domain\Content\Enums\ContentModuleStatus;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;

final readonly class ContentModuleStateChanges
{
    public function __construct(private ModulePublicationContext|false|null $publicationContext = null) {}

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function apply(string $target, array $payload): array
    {
        if (! in_array($target, array_map(static fn (ContentModuleStatus $s): string => $s->value, ContentModuleStatus::cases()), true)) {
            throw new \LogicException('Недопустимый целевой статус модуля.');
        }

        $changes = ['status' => $target];

        if ($target === ContentModuleStatus::Published->value) {
            if (RuntimeOwnerAdmission::resolveCollaborator($this->publicationContext, ModulePublicationContext::class)->manifestPayload === null) {
                throw new \LogicException('Манифест публикации не подготовлен.');
            }
            $changes['production_manifest'] = RuntimeOwnerAdmission::resolveCollaborator($this->publicationContext, ModulePublicationContext::class)->manifestPayload;
        }

        return $changes;
    }
}
