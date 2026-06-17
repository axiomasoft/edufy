<?php

declare(strict_types=1);

namespace App\Enums\Library;

/**
 * Тип фрагмента контента, для которого посчитан эмбеддинг: страница, абзац, задача,
 * теоретический блок или пример. Задаёт гранулярность семантического поиска.
 */
enum ChunkType: string
{
    case Page = 'page';
    case Paragraph = 'paragraph';
    case Task = 'task';
    case TheoryBlock = 'theory_block';
    case Example = 'example';
}
