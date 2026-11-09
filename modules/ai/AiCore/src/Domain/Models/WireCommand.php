<?php

declare(strict_types=1);

namespace AiCore\Domain\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

#[Table(name: 'ai_wire_commands')]
final class WireCommand extends Model
{
    public static function normalizeOperationUuid(string $operationId): string
    {
        if (Str::isUuid($operationId)) {
            return strtolower($operationId);
        }

        $h = hash('sha256', $operationId);

        return sprintf(
            '%s-%s-4%s-8%s-%s',
            substr($h, 0, 8),
            substr($h, 8, 4),
            substr($h, 13, 3),
            substr($h, 17, 3),
            substr($h, 20, 12),
        );
    }

    public static function findOutcome(string $callerService, string $operationId, bool $lockForUpdate = false): ?object
    {
        $query = DB::table('ai_wire_commands')
            ->where('caller_service', $callerService)
            ->where('operation_id', self::normalizeOperationUuid($operationId));

        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        return $query->first();
    }

    /**
     * @param  array<string, mixed>  $responseBody
     */
    public static function recordOutcome(
        string $callerService,
        string $operationId,
        string $inputHash,
        string $authorizationBinding,
        array $responseBody,
        int $httpStatus = 200,
    ): void {
        $now = CarbonImmutable::now('UTC');
        DB::table('ai_wire_commands')->insert([
            'caller_service' => $callerService,
            'operation_id' => self::normalizeOperationUuid($operationId),
            'input_hash' => $inputHash,
            'authorization_binding' => substr($authorizationBinding, 0, 160),
            'http_status' => $httpStatus,
            'response_body' => json_encode($responseBody, JSON_THROW_ON_ERROR),
            'retain_until' => $now->addDays(35),
            'created_at' => $now,
        ]);
    }
}
