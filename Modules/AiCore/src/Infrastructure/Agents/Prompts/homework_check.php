<?php

declare(strict_types=1);

/**
 * @param  array<string, mixed>  $input
 */
return function (array $input): string {
    $description = is_string($input['assignment_description'] ?? null) ? $input['assignment_description'] : '';
    $content = is_string($input['content_text'] ?? null) ? $input['content_text'] : '';
    $answers = json_encode($input['answers'] ?? [], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

    return <<<PROMPT
Проверь домашнее задание ученика и верни JSON строго в формате:
{"preview":{"ai_feedback":[{"task":1,"comment":"..."}],"ai_suggested_value":"5","ai_confidence":0.9}}

Описание задания:
{$description}

Ответ ученика:
{$content}

Структурированные ответы:
{$answers}
PROMPT;
};
