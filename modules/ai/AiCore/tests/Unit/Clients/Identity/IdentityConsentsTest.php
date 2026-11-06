<?php

declare(strict_types=1);

namespace AiCore\Tests\Unit\Clients\Identity;

use AiCore\Application\Ports\Identity\ConsentScope;
use AiCore\Infrastructure\Clients\Identity\HttpConsentService;
use AiCore\Infrastructure\Clients\Identity\IdentityConsents;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

/** Fault replies only: actual owner consent authority is exercised by TranscriptConsentHostTest. */
final class IdentityConsentsTest extends TestCase
{
    private const STUDENT = '01920000-0000-7000-8000-0000000000b1';

    private const SCHOOL = '01920000-0000-7000-8000-000000000001';

    private array $requests = [];

    public static function malformedReplies(): iterable
    {
        yield 'empty consent id' => ['id', ''];
        yield 'invalid consent id' => ['id', 'not-a-consent-reference'];
        yield 'invalid actor id' => ['actor_id', 'not-an-account'];
        yield 'empty policy version' => ['policy_version', ''];
        yield 'blank policy version' => ['policy_version', '  '];
        yield 'invalid observation time' => ['granted_at', 'tomorrow'];
        yield 'invalid calendar date' => ['granted_at', '2026-02-30T00:00:00Z'];
        yield 'invalid UTC offset' => ['granted_at', '2026-11-05T00:00:00+24:00'];
        yield 'foreign student' => ['student_id', self::SCHOOL];
        yield 'foreign school' => ['school_id', self::STUDENT];
        yield 'platform consent' => ['school_id', null];
        yield 'different consent type' => ['type', 'ai_parent_summary'];
    }

    #[DataProvider('malformedReplies')]
    public function test_refuses_unusable_or_foreign_consent_evidence(string $field, mixed $value): void
    {
        $record = array_replace($this->record(), [$field => $value]);
        $service = $this->service($this->answer($record));
        $this->expectException(CapabilityUnavailable::class);
        $service->current(self::STUDENT, 'personal_data', ConsentScope::School, self::SCHOOL);
    }

    public function test_refuses_ambiguous_current_rows_even_when_the_first_row_is_a_grant(): void
    {
        $answer = $this->answer($this->record());
        $answer['consents'][] = ['type' => 'personal_data', 'current' => array_replace($this->record(), ['granted' => false])];
        $service = $this->service($answer);
        $this->expectException(CapabilityUnavailable::class);
        $service->current(self::STUDENT, 'personal_data', ConsentScope::School, self::SCHOOL);
    }

    public function test_pending_reply_with_grant_data_is_never_current_authority(): void
    {
        $service = $this->service($this->answer($this->record()), 'pending');
        $this->expectException(CapabilityUnavailable::class);
        $service->current(self::STUDENT, 'personal_data', ConsentScope::School, self::SCHOOL);
    }

    public function test_schema_malformed_reply_is_unavailable(): void
    {
        $service = $this->service(['consents' => [], 'revocations' => 'invalid']);
        $this->expectException(CapabilityUnavailable::class);
        $service->current(self::STUDENT, 'personal_data', ConsentScope::School, self::SCHOOL);
    }

    public function test_invalid_revocation_evidence_is_unavailable_even_with_a_current_grant(): void
    {
        $answer = $this->answer($this->record());
        $answer['revocations'] = [array_replace($this->record(), ['granted' => false, 'id' => ''])];
        $service = $this->service($answer);
        $this->expectException(CapabilityUnavailable::class);
        $service->current(self::STUDENT, 'personal_data', ConsentScope::School, self::SCHOOL);
    }

    public function test_scope_mismatch_refuses_before_http(): void
    {
        $service = $this->service($this->answer($this->record()));
        try {
            $service->current(self::STUDENT, 'personal_data', ConsentScope::Platform, self::SCHOOL);
            self::fail('School consent cannot be requested as platform consent.');
        } catch (\InvalidArgumentException) {
            self::assertSame([], $this->requests);
        }
    }

    private function service(array $answer, string $status = 'done'): HttpConsentService
    {
        $handler = function (RequestInterface $request) use ($answer, $status): Response {
            $envelope = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
            $this->requests[] = $envelope;

            return new Response(200, [], json_encode(['operation_id' => $envelope['operation_id'], 'status' => $status,
                'revision' => null, 'data' => ['result' => $answer]], JSON_THROW_ON_ERROR));
        };
        $wire = new WireClient(new ContractCatalog(dirname(__DIR__, 7).'/contracts'),
            new OwnerEndpoint('ai', 'identity', 'http://identity.invalid', str_repeat('i', 32), testing: true),
            http: new Client(['handler' => HandlerStack::create(new MockHandler([$handler]))]));

        return new HttpConsentService(new IdentityConsents($wire));
    }

    private function answer(array $record): array
    {
        return ['consents' => [['type' => 'personal_data', 'current' => $record]], 'revocations' => []];
    }

    private function record(): array
    {
        return ['id' => '01920000-0000-7000-8000-000000000003', 'actor_id' => '01920000-0000-7000-8000-000000000004',
            'student_id' => self::STUDENT, 'school_id' => self::SCHOOL, 'type' => 'personal_data', 'granted' => true,
            'policy_version' => 'v1', 'granted_at' => '2026-11-05T00:00:00+00:00'];
    }
}
