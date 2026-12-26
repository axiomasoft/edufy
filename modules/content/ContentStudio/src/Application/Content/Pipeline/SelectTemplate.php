<?php

declare(strict_types=1);

namespace ContentStudio\Application\Content\Pipeline;

use ContentStudio\Application\Ports\Platform\SettingsPort;
use ContentStudio\Domain\Content\Models\CntCourse;
use ContentStudio\Domain\Content\Models\CntModule;
use ContentStudio\Domain\Content\Models\CntScript;
use ContentStudio\Domain\Content\Models\CntTemplate;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;

final readonly class SelectTemplate
{
    public function __construct(private SettingsPort|false|null $settings = null) {}

    /** @param array<string, string> $scopeIds */
    public function execute(string $courseId, string $moduleId, array $scopeIds, ?int $rotationSeed = null): CntTemplate
    {
        RuntimeOwnerAdmission::requireFor('content.application.content.pipeline.selecttemplate.execute', 'content');
        $course = CntCourse::query()->whereKey($courseId)->firstOrFail();
        $module = CntModule::query()->whereKey($moduleId)->where('course_id', $courseId)->firstOrFail();

        $candidates = CntTemplate::query()
            ->where('is_active', true)
            ->orderBy('template_key')
            ->get();

        if ($candidates->isEmpty()) {
            throw new \LogicException('Нет активных шаблонов для модуля.');
        }

        $windowValue = RuntimeOwnerAdmission::resolveCollaborator($this->settings, SettingsPort::class)->resolve(key: 'content.template_rotation_window', scopeIds: $scopeIds);
        if (! is_int($windowValue) && (! is_string($windowValue) || ! ctype_digit($windowValue))) {
            throw new \LogicException('Template rotation window must be a positive integer.');
        }
        $window = max(1, (int) $windowValue);

        $disciplineId = $course->discipline_id;
        $recentTemplateIds = [];
        if (is_string($disciplineId)) {
            $moduleIds = CntModule::query()
                ->whereIn('course_id', CntCourse::query()->where('discipline_id', $disciplineId)->pluck('id'))
                ->pluck('id');

            $recentTemplateIds = CntScript::query()
                ->whereIn('module_id', $moduleIds)
                ->orderByDesc('created_at')
                ->limit($window)
                ->pluck('template_id')
                ->all();
        }

        $eligible = $candidates->reject(fn (CntTemplate $template): bool => in_array($template->id, $recentTemplateIds, true));
        if ($eligible->isEmpty()) {
            $excludeCount = min(max($window - 1, 1), count($recentTemplateIds));
            $exclude = array_slice($recentTemplateIds, 0, $excludeCount);
            $eligible = $candidates->reject(fn (CntTemplate $template): bool => in_array($template->id, $exclude, true));
        }

        if ($eligible->isEmpty()) {
            $eligible = $candidates;
        }

        $seed = $rotationSeed ?? crc32($disciplineId ?? $courseId);
        $index = $seed % $eligible->count();

        $selected = $eligible->values()->get($index);
        if (! $selected instanceof CntTemplate) {
            throw new \LogicException('Unable to select an active template.');
        }

        return $selected;
    }
}
