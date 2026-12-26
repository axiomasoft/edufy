<?php

declare(strict_types=1);

namespace Billing\Tests\Unit\Cutover;

use Billing\Infrastructure\Tariffler\EdufyAuthorityVerifier;
use Billing\Infrastructure\Tariffler\TarifflerSchoolPortalEntitlement;
use Closure;
use DateTimeImmutable;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use LogicException;
use Psr\Http\Message\RequestInterface;

/** School owner and authenticated principal for portal reads. Tariffler still verifies the resulting proof. */
final readonly class SchoolPortalAuthorityFixture
{
    private const string CREDENTIAL = 'test-portal-credential';

    private const string ACCOUNT = '01920000-0000-7000-8000-000000000011';

    private function __construct(private array $schools) {}

    public static function bind(string ...$schools): void
    {
        $owners = new self($schools);
        request()->headers->set('X-Actor-Credential', self::CREDENTIAL);
        app()->when([TarifflerSchoolPortalEntitlement::class, EdufyAuthorityVerifier::class])->needs(Closure::class)->give(fn () => $owners->client(...));
    }

    private function client(string $owner): WireClient
    {
        $http = new Client(['handler' => function (RequestInterface $request) {
            $call = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
            $path = $request->getUri()->getPath();
            if ($path === '/internal/v1/principals/validate'
                && ($call['actor_credential'] !== self::CREDENTIAL || $call['payload']['audience'] !== 'commerce')) {
                throw new LogicException('Expected the portal credential for the commerce audience.');
            }
            $school = $call['scope']['id'];
            $allowed = in_array($school, $this->schools, true);
            $result = match ($path) {
                '/internal/v1/principals/validate' => [
                    'account_id' => self::ACCOUNT, 'session_revision' => 1, 'principal_revision' => 1,
                    'expires_at' => (new DateTimeImmutable('+10 minutes'))->format(DATE_ATOM),
                ],
                '/internal/v1/actor-context/resolve' => [
                    'actor_id' => self::ACCOUNT,
                    'memberships' => $allowed ? [[
                        'school_id' => $school, 'student' => false, 'parent' => false, 'staff' => true,
                        'staff_verified' => true, 'positions' => [], 'homeroom_class_ids' => [], 'teaching_class_ids' => [],
                    ]] : [],
                    'roles' => [['permission' => 'app.ai.lesson.use', 'role' => $allowed ? 'school_teacher' : null]],
                    'decision_version' => 'v1:'.str_repeat('a', 64),
                ],
                '/internal/v1/billing-profile/read' => [
                    'school_id' => $school, 'billing_classification_status' => 'classified',
                    'ownership_kind' => 'private', 'billing_mode' => 'self_pay', 'billing_profile_revision' => 1,
                    'billing_profile_classified_at' => '2026-11-30T00:00:00Z', 'is_active' => true,
                    'ministry_id' => null, 'region_id' => null, 'network_id' => null,
                ],
                default => throw new LogicException('Unexpected portal authority operation '.$path),
            };

            return Create::promiseFor(new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'operation_id' => $call['operation_id'], 'status' => 'done', 'revision' => null, 'data' => ['result' => $result],
            ], JSON_THROW_ON_ERROR)));
        }]);

        return new WireClient(new ContractCatalog(dirname(base_path(), 2).'/contracts'),
            new OwnerEndpoint('commerce', $owner, 'https://owner.test', str_repeat('x', 32)), http: $http);
    }
}
