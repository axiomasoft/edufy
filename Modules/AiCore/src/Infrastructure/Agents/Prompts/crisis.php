<?php

declare(strict_types=1);

return static function (array $input): string {
    $text = is_string($input['text'] ?? null) ? $input['text'] : '';

    return <<<PROMPT
Detect crisis risk categories in the following student message fragment.
Return JSON only with keys: detected (bool), category (string), confidence (float 0-1), excerpt (string, max 200 chars).

Message:
{$text}
PROMPT;
};
