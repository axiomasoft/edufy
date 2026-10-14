<?php

declare(strict_types=1);

namespace Edufy\Wire\Tests;

use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

/** C2.2: raw byte intake goes to an /internal/v1/ path of the owner with the service bearer only. */
final class OwnerBytesTest extends TestCase
{
    public function test_posts_bytes_with_the_service_bearer_and_reports_unreachable_as_zero(): void
    {
        /** @var list<RequestInterface> $seen */
        $seen = [];
        $mock = new MockHandler([new Response(204), new ConnectException('down', new Request('POST', 'http://files.test'))]);
        $stack = HandlerStack::create(function (RequestInterface $request, array $options) use ($mock, &$seen) {
            $seen[] = $request;

            return $mock($request, $options);
        });
        $client = new WireClient(new ContractCatalog(dirname(__DIR__, 3).'/contracts'),
            new OwnerEndpoint('government', 'files', 'http://files.test', str_repeat('k', 32), true), WireClient::BUDGETS, new Client(['handler' => $stack]));

        self::assertSame(204, $client->postBytes('/internal/v1/uploads/abc/bytes', 'raw'));
        self::assertSame('http://files.test/internal/v1/uploads/abc/bytes', (string) $seen[0]->getUri());
        self::assertSame('Bearer '.str_repeat('k', 32), $seen[0]->getHeaderLine('Authorization'));
        self::assertSame('raw', (string) $seen[0]->getBody());
        self::assertSame(0, $client->postBytes('/internal/v1/uploads/abc/bytes', 'raw'));

        $this->expectException(InvalidArgumentException::class);
        $client->postBytes('/internal/v1/../admin', 'raw');
    }
}
