<?php

declare(strict_types=1);

namespace ContentStudio\Application\Content\Pipeline;

use ContentStudio\Application\Content\Publication\ModulePublicationContext;
use ContentStudio\Domain\Content\Enums\ContentModuleStatus;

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
            if (\ContentStudio\Infrastructure\Composition\OwnerAdmission::resolve($this->publicationContext, \ContentStudio\Application\Content\Publication\ModulePublicationContext::class)->manifestPayload === null) {
                throw new \LogicException('Манифест публикации не подготовлен.');
            }
            $changes['production_manifest'] = \ContentStudio\Infrastructure\Composition\OwnerAdmission::resolve($this->publicationContext, \ContentStudio\Application\Content\Publication\ModulePublicationContext::class)->manifestPayload;
        }

        return $changes;
    }
}
