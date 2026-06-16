<?php

declare(strict_types=1);

namespace App\Enums\AI;

enum EmbeddingType: string
{
    case Text = 'text';
    case Image = 'image';
}
