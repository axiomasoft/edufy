<?php

declare(strict_types=1);

namespace App\Dto\Actions\Student;

use App\Enums\Identity\ParentRelation;
use App\Models\User\User;

/**
 * Команда заведения профиля ученика родителем (US-001). parent — аутентифицированный
 * пользователь-инициатор; остальное — данные нового ученика и его 1:1-профиля.
 */
final readonly class CreateStudentCommand
{
    public function __construct(
        public User $parent,
        public string $name,
        public string $email,
        public ParentRelation $relation,
        public ?int $grade = null,
        public ?string $schoolId = null,
        public ?string $regionId = null,
    ) {}
}
