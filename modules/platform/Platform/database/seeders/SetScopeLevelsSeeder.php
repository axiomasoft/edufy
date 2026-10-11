<?php

declare(strict_types=1);

namespace Platform\Database\Seeders;

use Illuminate\Database\Seeder;
use Platform\Domain\Models\SetScopeLevel;

final class SetScopeLevelsSeeder extends Seeder
{
    public function run(): void
    {
        // Нормативный seed §3.21; D235: активен лишь уровень с существующим носителем.
        foreach ([
            ['user', 10, 'users', 'identity', ['set'], 'Персональная настройка'],
            ['class_subject', 20, 'idt_class_subjects', 'schoolorg', ['set'], 'Предмет в классе'],
            ['class', 30, 'org_classes', 'schoolorg', ['set', 'kb'], 'Класс внутри школы'],
            ['school', 40, 'org_schools', 'schoolorg', ['set', 'kb'], 'Школьный контур'],
            ['network', 50, 'org_school_networks', 'schoolorg', ['set'], 'Поимённая сеть школ'],
            ['school_type', 60, 'org_school_types', 'schoolorg', ['set'], 'Категория школ'],
            ['region', 70, 'org_regions', 'gov', ['set', 'kb'], 'Географическое множество школ'],
            ['country', 80, 'org_countries', 'gov', ['set'], 'Страна школы'],
            ['club', 42, null, 'platform', ['set'], 'Непрозрачный контур кружка'],
            ['ministry', 75, null, 'platform', ['set'], 'Непрозрачный контур министерства'],
            ['platform', 99, null, 'platform', ['set', 'kb'], 'Платформенный хвост каскада'],
        ] as [$key, $precedence, $carrier, $owner, $resolvers, $description]) {
            // Новые записи активируются по доступным carriers; повтор не меняет выбор оператора.
            SetScopeLevel::query()->firstOrCreate(attributes: ['key' => $key], values: [
                'precedence' => $precedence, 'carrier_table' => $carrier, 'owner_module' => $owner,
                'resolvers' => $resolvers, 'description' => $description,
                'is_active' => in_array($key, ['platform', 'country', 'region', 'school', 'class', 'class_subject', 'network', 'school_type', 'ministry', 'club', 'user'], true),
            ]);
        }
    }
}
