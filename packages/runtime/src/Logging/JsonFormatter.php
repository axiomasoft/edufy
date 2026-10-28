<?php

declare(strict_types=1);

namespace Edufy\Runtime\Logging;

use Monolog\Formatter\JsonFormatter as MonologJsonFormatter;
use Monolog\LogRecord;

/** One JSON object per line with the fixed Edufy field set; unknown context stays under "context". */
final class JsonFormatter extends MonologJsonFormatter
{
    public function __construct()
    {
        parent::__construct(self::BATCH_MODE_NEWLINES, true, ignoreEmptyContextAndExtra: true);
    }

    public function format(LogRecord $record): string
    {
        $context = $record->context;
        $line = [
            'timestamp' => $record->datetime->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z'),
            'level' => strtolower($record->level->getName()),
            'service' => $record->extra['service'] ?? null,
            'module' => $context['module'] ?? null,
            'operation' => $context['operation'] ?? null,
            'trace_id' => $record->extra['trace_id'] ?? null,
            'correlation_id' => $record->extra['correlation_id'] ?? null,
            'tenant_scope' => $record->extra['tenant_scope'] ?? null,
            'error_code' => $context['error_code'] ?? null,
            'message' => $record->message,
        ];
        unset($context['module'], $context['operation'], $context['error_code'], $context['tenant_scope']);
        if ($context !== []) {
            $line['context'] = $this->normalize($context);
        }

        return $this->toJson($line, true)."\n";
    }
}
