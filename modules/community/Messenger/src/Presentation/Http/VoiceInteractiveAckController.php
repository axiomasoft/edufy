<?php

declare(strict_types=1);

namespace Messenger\Presentation\Http;

use AgenTools\Ports\VoicePluginPort;
use Edufy\Runtime\Auth\PrincipalUser;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use RuntimeException;

final readonly class VoiceInteractiveAckController
{
    public function __construct(private VoicePluginPort $voice, private Gate $gate) {}

    public function __invoke(Request $request, string $sessionId): JsonResponse
    {
        $user = $request->user('principal');
        if (! $user instanceof PrincipalUser || $user->audience !== 'community'
            || trim($user->getAuthIdentifier()) === '' || strtotime($user->expiresAt) <= time()) {
            return new JsonResponse(['error' => 'unauthenticated'], 401);
        }

        // Both decisions are session-specific and fail closed without host grants.
        $gate = $this->gate->forUser($user);
        if (! $gate->allows('messenger.voice.session-member', [$sessionId])
            || ! $gate->allows('messenger.voice.interactive.ack', [$sessionId])) {
            return new JsonResponse(['error' => 'forbidden'], 403);
        }

        $body = $request->json()->all();
        $ack = [];
        foreach (['command_id', 'ack_key', 'status'] as $name) {
            if (! is_string($body[$name] ?? null) || trim($body[$name]) === '' || mb_strlen($body[$name], 'UTF-8') > 256) {
                return new JsonResponse(['error' => 'invalid_ack'], 422);
            }
            $ack[$name] = $body[$name];
        }
        if (! in_array($ack['status'], ['applied', 'skipped', 'expired', 'revoked_locally'], true)) {
            return new JsonResponse(['error' => 'invalid_ack'], 422);
        }
        foreach (['command_revision' => 1, 'generation_epoch' => 1, 'observed_through_seq' => 0] as $name => $min) {
            if (! is_int($body[$name] ?? null) || $body[$name] < $min || $body[$name] > 9007199254740991) {
                return new JsonResponse(['error' => 'invalid_ack'], 422);
            }
            $ack[$name] = $body[$name];
        }
        $ack['participant_identity'] = $user->getAuthIdentifier();

        try {
            $result = $this->voice->acknowledgeInteractiveCommand($sessionId, $ack);
        } catch (InvalidArgumentException) {
            return new JsonResponse(['error' => 'invalid_ack'], 422);
        } catch (RuntimeException $error) {
            // The SDK raises gateway errors with the HTTP status as exception code.
            if ($error->getCode() !== 409) {
                return new JsonResponse(['error' => 'voice_gateway_unavailable'], 502);
            }
            $raw = $error->getMessage();
            $payload = json_decode(substr($raw, strpos($raw, '{') ?: 0), true);
            $result = is_array($payload) ? $payload : ['code' => $raw];
            $result['status'] = 409;
        }

        $detail = $result['error'] ?? $result['detail'] ?? null;
        $code = $result['code'] ?? (is_array($detail) ? ($detail['code'] ?? null) : $detail);
        if ($code === 'command_revoked') {
            return new JsonResponse(['error' => 'command_revoked', 'action' => 'remove_highlight',
                'command_id' => $ack['command_id']], 409);
        }
        if (($result['status'] ?? null) === 409) {
            return new JsonResponse(['error' => 'command_conflict'], 409);
        }
        if (! is_int($result['event_seq'] ?? null)) {
            return new JsonResponse(['error' => 'invalid_voice_receipt'], 502);
        }

        return new JsonResponse($result);
    }
}
