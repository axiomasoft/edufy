<?php

declare(strict_types=1);

namespace Edufy\Kernel\Attachments;

use Closure;
use LogicException;
use ReflectionFunction;

/** Local reference/access declarations; Files binding is a separate protocol. */
final class LocalAttachmentRegistry implements AttachmentRegistrar
{
    private array $declarations = [];

    public function __construct(private readonly ?Closure $admitRegistration = null) {}

    public function register(string $attachableType, Closure $visibility, ?Closure $archivePolicy = null, ?Closure $namedFileReferences = null): void
    {
        if (trim($attachableType) === '' || isset($this->declarations[$attachableType])) {
            throw new LogicException('Attachment declaration must be nonempty and unique.');
        }
        if ($this->admitRegistration === null) {
            throw new LogicException('Attachment registration requires an explicit composition record.');
        }
        $callbacks = ['visibility' => $visibility, 'archive_policy' => $archivePolicy, 'named_file_references' => $namedFileReferences];
        ($this->admitRegistration)('attachment', $attachableType, $callbacks);
        $this->declarations[$attachableType] = $callbacks;
    }

    public function declaration(string $attachableType): array
    {
        return $this->declarations[$attachableType] ?? throw new LogicException('Unknown local attachment type.');
    }

    public function snapshot(): array
    {
        $result = [];
        foreach ($this->declarations as $type => $callbacks) {
            foreach ($callbacks as $kind => $callback) {
                $reflection = $callback === null ? null : new ReflectionFunction($callback);
                $result[$type][$kind] = $reflection === null ? null : ['path' => $reflection->getFileName(), 'line' => $reflection->getStartLine(), 'execution_resolved' => false];
            }
        }
        ksort($result);

        return $result;
    }
}
