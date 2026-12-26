<?php

declare(strict_types=1);

namespace Edufy\Kernel\Sql;

final readonly class SqlStatementAnalysis
{
    /**
     * @param  list<SqlTableReference>  $tables
     */
    public function __construct(
        public array $tables,
        public bool $hasDestructiveDdl,
        public bool $hasSessionAdvisoryLock,
        public bool $hasZeroSeedHash,
    ) {}
}
