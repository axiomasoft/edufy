<?php

declare(strict_types=1);

namespace App\Workspace;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use SensitiveParameter;
use Throwable;

/**
 * Fixed owner HTTP relay for Student live voice continuity and playout testimony (I42).
 * Never fabricates heard transcript or domain authority in the BFF.
 */
final class HttpStudentVoiceContinuityRelay implements StudentVoiceContinuityRelayPort
{
    public function submitVoiceUtterance(
        StudentActorProof $proof,
        string $sessionId,
        string $operationId,
        array $payload,
        string $bodyDigest,
    ): array {
        $reply = $this->send($proof, 'student.voice.utterance.submit', [
            'session_id' => $sessionId,
            ...$payload,
            'body_digest' => $bodyDigest,
        ], $operationId);

        return $this->translateReply($reply);
    }

    public function reportPlayoutOrInterrupt(
        StudentActorProof $proof,
        string $sessionId,
        string $operationId,
        array $payload,
        string $bodyDigest,
    ): array {
        $reply = $this->send($proof, 'student.voice.playout.report', [
            'session_id' => $sessionId,
            ...$payload,
            'body_digest' => $bodyDigest,
        ], $operationId);

        return $this->translateReply($reply);
    }

    public function revokeVoiceContinuity(
        StudentActorProof $proof,
        string $sessionId,
        string $operationId,
        array $payload,
        string $bodyDigest,
    ): array {
        $reply = $this->send($proof, 'student.voice.continuity.revoke', [
            'session_id' => $sessionId,
            ...$payload,
            'body_digest' => $bodyDigest,
        ], $operationId);

        return $this->translateReply($reply);
    }

    public function readVoiceTranscriptProjection(
        StudentActorProof $proof,
        string $sessionId,
    ): array {
        $reply = $this->send($proof, 'student.voice.transcript.read', [
            'session_id' => $sessionId,
        ]);

        return $this->translateReply($reply);
    }

    private function send(
        #[SensitiveParameter] StudentActorProof $proof,
        string $purpose,
        array $payload,
        ?string $operationId = null,
    ): ?Response {
        $url = config('student.ai_url');
        $parts = is_string($url) ? parse_url($url) : false;
        $testHttp = app()->environment('testing') && ($parts['scheme'] ?? null) === 'http'
            && ($parts['host'] ?? null) === '127.0.0.1';
        if (! is_array($parts) || (! $testHttp && ($parts['scheme'] ?? null) !== 'https')
            || ! isset($parts['host']) || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment']) || ! in_array($parts['path'] ?? '', ['', '/'], true)) {
            return null;
        }
        $secret = config('student.ai_service_credential');
        if (! is_string($secret) || $secret === '' || preg_match('/[\r\n]/', $secret)) {
            return null;
        }
        if ($proof->audience !== 'ai' || $proof->credential === '' || preg_match('/[\r\n]/', $proof->credential)) {
            return null;
        }

        $envelope = [
            'operation_id' => $operationId ?? (string) Str::uuid(),
            'correlation_id' => (string) Str::uuid(),
            'causation_id' => null,
            'actor_credential' => $proof->credential,
            'reason' => null,
            'scope' => [
                'type' => isset($payload['school_id']) && is_string($payload['school_id']) ? 'school' : 'platform',
                'owner' => 'ai',
                'id' => is_string($payload['school_id'] ?? null) ? $payload['school_id'] : null,
                'purpose' => $purpose,
            ],
            'payload' => $payload,
        ];

        try {
            return Http::withHeaders([
                'Accept' => 'application/json',
                'Authorization' => 'Bearer '.$secret,
            ])->withOptions([
                'allow_redirects' => false,
                'cookies' => false,
            ])->connectTimeout(1)->timeout(3)->post(rtrim($url, '/').'/internal/v1/student/workspace', $envelope);
        } catch (Throwable) {
            return null;
        }
    }

    private function translateReply(?Response $reply): array
    {
        if ($reply === null) {
            return $this->unavailable();
        }
        $status = $reply->status();
        if ($status === 401) {
            return ['status' => 401, 'body' => ['state' => 'expired']];
        }
        if ($status === 403) {
            $reason = $reply->json('reason') ?? 'voice_consent_or_access_denied';

            return ['status' => 403, 'body' => ['state' => 'consent_revoked', 'reason' => $reason]];
        }
        if ($status === 409) {
            return ['status' => 409, 'body' => ['state' => 'conflict', 'reason' => $reply->json('reason') ?? 'voice_binding_conflict']];
        }
        $result = $reply->json('data.result');
        if ($status !== 200 || ! is_array($result)) {
            return $this->unavailable();
        }
        $result['heard_text'] = null;
        $result['heard_certainty'] = 'unknown';

        return ['status' => 200, 'body' => $result];
    }

    private function unavailable(): array
    {
        return [
            'status' => 503,
            'body' => [
                'state' => 'unavailable',
                'reason' => 'admitted_voice_continuity_deployment_unavailable',
            ],
        ];
    }
}
