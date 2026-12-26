<?php

declare(strict_types=1);

namespace Edufy\Kernel\Database;

final readonly class MigrationDownGuardConfig
{
    /**
     * @param  list<string>  $allowedHosts
     */
    public function __construct(
        public string $appEnv,
        public string $databaseName,
        public string $databaseHost,
        public bool $explicitConfirm,
        public array $allowedHosts = ['127.0.0.1', 'localhost', 'pgsql', 'postgres'],
        public string $disposableDbPattern = '/_(?:test|tmp|disposable)$/D',
    ) {}
}
