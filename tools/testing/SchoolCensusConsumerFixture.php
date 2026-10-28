<?php

declare(strict_types=1);

namespace Edufy\Tools\Testing;

use Closure;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use GuzzleHttp\Client;
use Platform\Infrastructure\Clients\School\HttpSchoolTenantCensus;
use RuntimeException;

/** Load only the prepared consumer over the existing in-process owner HTTP transport, never its app. */
final class SchoolCensusConsumerFixture
{
    public static function consumer(Closure $transport, string $bearer): object
    {
        if (getenv('APP_ENV') !== 'testing') {
            throw new RuntimeException('The prepared census consumer fixture is test-only.');
        }
        $root = dirname(__DIR__, 2);
        require_once $root.'/modules/platform/Platform/src/Contracts/SchoolTenantCensus.php';
        require_once $root.'/modules/platform/Platform/src/Infrastructure/Clients/School/HttpSchoolTenantCensus.php';

        return new HttpSchoolTenantCensus(new WireClient(
            new ContractCatalog($root.'/contracts'),
            new OwnerEndpoint('platform', 'school', 'http://school.invalid', $bearer, testing: true),
            http: new Client(['handler' => $transport]),
        ));
    }
}
