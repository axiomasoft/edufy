<?php

declare(strict_types=1);

namespace Edufy\Runtime\Tests;

use DateTimeImmutable;
use Edufy\Runtime\Http\Middleware\CorrelationId;
use Edufy\Runtime\Logging\CorrelationContext;
use Edufy\Runtime\Logging\CorrelationProcessor;
use Edufy\Runtime\Logging\JsonFormatter;
use Edufy\Runtime\Logging\RedactionProcessor;
use Illuminate\Support\Str;
use JsonSerializable;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LoggingTest extends TestCase
{
    use BootsRuntimeApp;

    private const string MASK = '[redacted]';

    /** @param array<string, mixed> $context @param array<string, mixed> $extra */
    private function record(array $context = [], array $extra = [], string $message = 'event'): LogRecord
    {
        return new LogRecord(new DateTimeImmutable('2026-10-28T10:11:12.345+03:00'), 'edufy', Level::Warning, $message, $context, $extra);
    }

    public function test_redaction_masks_every_listed_key_case_insensitively(): void
    {
        $context = [];
        foreach (RedactionProcessor::KEYS as $key) {
            $context[$key] = 'plain';
            $context[strtoupper($key)] = 'plain';
            $context[ucfirst($key)] = 'plain';
        }
        $context['safe'] = 'kept';

        $out = (new RedactionProcessor)($this->record($context))->context;

        self::assertSame('kept', $out['safe']);
        unset($out['safe']);
        self::assertCount(count(RedactionProcessor::KEYS) * 3, $out);
        self::assertSame([self::MASK], array_values(array_unique($out)));
        self::assertCount(16, RedactionProcessor::KEYS);
    }

    public function test_redaction_reaches_any_depth_including_lists_and_extra(): void
    {
        $record = $this->record(
            ['request' => ['headers' => ['Authorization' => 'Bearer abc', 'accept' => 'json'], 'items' => [['Prompt' => 'tell me', 'n' => 1], ['inner' => ['a' => ['b' => ['PASSWORD' => 'p']]]]]]],
            ['Cookie' => 'sid=1', 'nested' => ['email' => 'a@b.c', 'ok' => true]],
        );

        $out = (new RedactionProcessor)($record);

        self::assertSame([
            'request' => ['headers' => ['Authorization' => self::MASK, 'accept' => 'json'], 'items' => [['Prompt' => self::MASK, 'n' => 1], ['inner' => ['a' => ['b' => ['PASSWORD' => self::MASK]]]]]],
        ], $out->context);
        self::assertSame(['Cookie' => self::MASK, 'nested' => ['email' => self::MASK, 'ok' => true]], $out->extra);
    }

    public function test_redaction_masks_whole_subtrees_under_a_sensitive_key_and_looks_into_objects(): void
    {
        $object = new class
        {
            public string $token = 'abc';

            public string $name = 'kept';
        };
        $serializable = new class implements JsonSerializable
        {
            public function jsonSerialize(): array
            {
                return ['Transcript_Fragment' => 'text', 'id' => 7];
            }
        };

        $out = (new RedactionProcessor)($this->record(['content' => ['a' => ['b' => 1]], 'dto' => $object, 'json' => $serializable]))->context;

        self::assertSame(self::MASK, $out['content']);
        self::assertSame(['token' => self::MASK, 'name' => 'kept'], $out['dto']);
        self::assertSame(['Transcript_Fragment' => self::MASK, 'id' => 7], $out['json']);
    }

    public function test_redaction_keeps_the_message_and_throwables_and_does_not_mask_by_value(): void
    {
        $error = new \RuntimeException('boom');

        $out = (new RedactionProcessor)($this->record(['exception' => $error, 'note' => 'password=x', 5 => 'token'], message: 'user logged in'));

        self::assertSame('user logged in', $out->message);
        self::assertSame($error, $out->context['exception']);
        self::assertSame('password=x', $out->context['note']);
        self::assertSame('token', $out->context[5]);
    }

    public function test_formatter_writes_the_fixed_field_set_as_one_line(): void
    {
        $record = $this->record(
            ['module' => 'Billing', 'operation' => 'billing.reserve', 'error_code' => 'insufficient_credits', 'extra_key' => 'v'],
            ['service' => 'school', 'trace_id' => str_repeat('a', 32), 'correlation_id' => '0198a000-0000-7000-8000-000000000001', 'tenant_scope' => 'school:s1'],
            'reserve failed',
        );

        $line = (new JsonFormatter)->format($record);

        self::assertStringEndsWith("\n", $line);
        self::assertSame(1, substr_count($line, "\n"));
        self::assertSame([
            'timestamp' => '2026-10-28T07:11:12.345Z',
            'level' => 'warning',
            'service' => 'school',
            'module' => 'Billing',
            'operation' => 'billing.reserve',
            'trace_id' => str_repeat('a', 32),
            'correlation_id' => '0198a000-0000-7000-8000-000000000001',
            'tenant_scope' => 'school:s1',
            'error_code' => 'insufficient_credits',
            'message' => 'reserve failed',
            'context' => ['extra_key' => 'v'],
        ], json_decode($line, true));
    }

    public function test_a_logged_secret_never_reaches_the_json_line(): void
    {
        $app = $this->app('school');
        $record = (new CorrelationProcessor($app))($this->record(['Token' => 'tkn-123', 'ctx' => ['PROMPT' => 'secret prompt'], 'ok' => 'visible']));
        $line = (new JsonFormatter)->format((new RedactionProcessor)($record));

        self::assertStringNotContainsString('tkn-123', $line);
        self::assertStringNotContainsString('secret prompt', $line);
        self::assertSame(['Token' => self::MASK, 'ctx' => ['PROMPT' => self::MASK], 'ok' => 'visible'], json_decode($line, true)['context']);
    }

    public function test_the_json_channel_is_configured_with_the_processors_and_is_default_only_in_production(): void
    {
        $app = $this->app('school');
        $channel = $app['config']->get('logging.channels.json');

        self::assertSame(JsonFormatter::class, $channel['formatter']);
        self::assertSame([CorrelationProcessor::class, RedactionProcessor::class], $channel['processors']);
        self::assertNotSame('json', $app['config']->get('logging.default'));
    }

    public function test_processor_adds_service_ids_and_scope_from_the_correlation_context(): void
    {
        $app = $this->app('school');
        $id = $app->make(CorrelationContext::class)->adopt('0198A000-0000-7000-8000-0000000000AA', null);

        $out = (new CorrelationProcessor($app))($this->record());

        self::assertSame('0198a000-0000-7000-8000-0000000000aa', $id);
        self::assertSame('school', $out->extra['service']);
        self::assertSame($id, $out->extra['correlation_id']);
        self::assertSame(str_replace('-', '', $id), $out->extra['trace_id']);
    }

    public function test_the_correlation_header_is_named_x_correlation_id(): void
    {
        self::assertSame('X-Correlation-Id', CorrelationId::HEADER);

        $response = $this->get($this->app('school'), '/up');

        self::assertTrue($response->headers->has('X-Correlation-Id'));
    }

    public function test_a_valid_uuid_correlation_id_is_accepted_and_echoed(): void
    {
        $app = $this->app('school');
        $incoming = '0198a000-0000-7000-8000-000000000001';

        $response = $this->get($app, '/up', ['HTTP_X_CORRELATION_ID' => $incoming]);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame($incoming, $response->headers->get(CorrelationId::HEADER));
    }

    public function test_the_correlation_id_is_also_set_on_ready_and_on_errors(): void
    {
        file_put_contents($this->base.'/service.json', json_encode(['id' => 'admin', 'db' => ['schema' => null]]));
        $app = $this->app('admin');
        $incoming = '0198a000-0000-7000-8000-000000000002';

        foreach (['/ready', '/missing'] as $uri) {
            $response = $this->get($app, $uri, ['HTTP_X_CORRELATION_ID' => $incoming]);
            self::assertSame($incoming, $response->headers->get(CorrelationId::HEADER), $uri);
        }
    }

    /** @return iterable<string, array{0: string}> */
    public static function notUuids(): iterable
    {
        yield 'free text' => ['order-42'];
        yield 'empty' => [''];
        yield 'uuid with suffix' => ['0198a000-0000-7000-8000-000000000001-extra'];
        yield 'uuid without dashes' => ['0198a00000007000800000000000000g'];
        yield 'injection' => ["0198a000-0000-7000-8000-000000000001\r\nSet-Cookie: x=1"];
        yield 'long' => [str_repeat('a', 500)];
    }

    #[DataProvider('notUuids')]
    public function test_a_non_uuid_correlation_id_is_replaced_by_a_fresh_one(string $incoming): void
    {
        $app = $this->app('school');

        $response = $this->get($app, '/up', ['HTTP_X_CORRELATION_ID' => $incoming]);

        $echoed = $response->headers->get(CorrelationId::HEADER);
        self::assertNotSame($incoming, $echoed);
        self::assertTrue(Str::isUuid((string) $echoed), (string) $echoed);
    }

    public function test_a_missing_header_generates_a_new_id_per_request_and_the_context_is_cleared(): void
    {
        $app = $this->app('school');

        $first = $this->get($app, '/up')->headers->get(CorrelationId::HEADER);
        $second = $this->get($app, '/up')->headers->get(CorrelationId::HEADER);

        self::assertTrue(Str::isUuid((string) $first));
        self::assertTrue(Str::isUuid((string) $second));
        self::assertNotSame($first, $second);
        self::assertNull($app->make(CorrelationContext::class)->correlationId());
        self::assertNull($app->make(CorrelationContext::class)->traceId());
    }

    public function test_traceparent_gives_the_trace_id_only_when_well_formed(): void
    {
        $context = new CorrelationContext;
        $trace = str_repeat('ab', 16);

        $context->adopt(null, "00-{$trace}-".str_repeat('1', 16).'-01');
        self::assertSame($trace, $context->traceId());

        foreach (['garbage', '00-'.str_repeat('0', 32).'-'.str_repeat('1', 16).'-01', "00-{$trace}-short-01"] as $bad) {
            $id = $context->adopt(null, $bad);
            self::assertSame(str_replace('-', '', $id), $context->traceId(), $bad);
        }
    }
}
