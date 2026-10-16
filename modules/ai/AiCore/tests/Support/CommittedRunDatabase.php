<?php

declare(strict_types=1);

namespace AiCore\Tests\Support;

use Edufy\Testing\CommittedDatabase;

// A run-owned database is discarded by tools/bin/test. These scenarios need real commits before provider IO.
trait CommittedRunDatabase
{
    use CommittedDatabase;
}
