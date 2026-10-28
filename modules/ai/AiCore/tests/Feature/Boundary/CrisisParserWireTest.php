<?php

declare(strict_types=1);

namespace AiCore\Tests\Feature\Boundary;

use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Client\CallContext;
use Illuminate\Testing\TestResponse;

final class CrisisParserWireTest extends ServiceTestCase
{
    private const SCHOOL = '01920000-0000-7000-8000-000000000001';

    private const BEARER = 'parser-owner-test-bearer-at-least-32-bytes';

    private const DENIED_BEARER = 'parser-owner-denied-bearer-at-least-32-bytes';

    protected function setUp(): void
    {
        parent::setUp();
        config(['aicore.wire.credentials' => [
            ['caller' => 'moderation', 'sha256' => hash('sha256', self::BEARER),
                'testing' => true, 'operations' => ['ai.crisis_detection_parser.parse']],
            ['caller' => 'school', 'sha256' => hash('sha256', self::DENIED_BEARER),
                'testing' => true, 'operations' => ['ai.agents.read']],
        ]]);
    }

    public function test_parser_uses_existing_semantics_without_reading_or_recording_a_task(): void
    {
        foreach ([true, false] as $detected) {
            $this->parse(['detected' => $detected, 'category' => 'safety', 'confidence' => '0.75', 'excerpt' => ''])
                ->assertOk()->assertExactJson([
                    'operation_id' => $this->operationId, 'status' => 'done', 'revision' => null,
                    'data' => ['result' => ['detected' => $detected, 'category' => 'safety', 'confidence' => 0.75, 'excerpt' => null]],
                ]);
        }
        $this->parse(['detected' => true, 'category' => 'safety', 'confidence' => 1, 'excerpt' => 'keep'])
            ->assertOk()->assertJsonPath('data.result.excerpt', 'keep');
    }

    public function test_parser_rejects_invalid_output_and_requires_exact_machine_scope_and_grant(): void
    {
        foreach ([[], ['detected' => 'true', 'category' => 'safety', 'confidence' => 1],
            ['detected' => true, 'category' => '', 'confidence' => 1],
            ['detected' => true, 'category' => 'safety', 'confidence' => 'unknown']] as $output) {
            $this->parse($output)->assertUnprocessable();
        }
        $valid = ['detected' => true, 'category' => 'safety', 'confidence' => 1];
        $this->parse($valid, bearer: 'wrong')->assertUnauthorized();
        $this->parse($valid, actor: 'forwarded-school-credential')->assertForbidden();
        foreach ([['owner' => 'moderation'], ['purpose' => 'runs.read'], ['type' => 'platform', 'id' => null]] as $scope) {
            $this->parse($valid, scope: $scope)->assertForbidden();
        }
        // A valid service bearer is insufficient without this exact operation in its owner allowlist.
        $this->parse($valid, bearer: self::DENIED_BEARER)->assertForbidden();
    }

    private string $operationId;

    private function parse(array $output, string $bearer = self::BEARER, ?string $actor = null, array $scope = []): TestResponse
    {
        $this->operationId = CallContext::uuid();

        return $this->postJson('/internal/v1/crisis-detection-parser/parse', [
            'operation_id' => $this->operationId, 'correlation_id' => CallContext::uuid(), 'causation_id' => null,
            'actor_credential' => $actor, 'reason' => null,
            'scope' => array_replace(['type' => 'school', 'owner' => 'ai', 'id' => self::SCHOOL, 'purpose' => 'crisis_detection_parser.parse'], $scope),
            'payload' => ['output' => $output],
        ], ['Authorization' => 'Bearer '.$bearer]);
    }
}
