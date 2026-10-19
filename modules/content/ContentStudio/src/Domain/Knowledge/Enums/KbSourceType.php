<?php

declare(strict_types=1);

namespace ContentStudio\Domain\Knowledge\Enums;

enum KbSourceType: string
{
    case SovietTextbook = 'soviet_textbook';
    case ModernTextbook = 'modern_textbook';
    case ExtractedMethodology = 'extracted_methodology';
    case Hybrid = 'hybrid';
}
