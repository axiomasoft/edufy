<?php

declare(strict_types=1);

namespace ContentStudio\Infrastructure\Clients\School;

use ContentStudio\Application\Ports\School\ClassDirectory;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/** The publication callers already require the current tenant to be the class's school. */
final readonly class HttpClassDirectory implements ClassDirectory
{
    public const string OPERATION = 'school.structure.read';

    public function __construct(private ?WireClient $client, private TenantContext $tenant) {}

    public function schoolIdOfClass(string $classId): ?string
    {
        $key = $this->tenant->key();
        if ($key->type !== 'school') {
            throw new LogicException('Class directory reads require the current school scope.');
        }
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Class directory IO requires no caller transaction.');
        }
        if (! Str::isUuid($classId)) {
            throw $this->unavailable('invalid_class_id');
        }
        if ($this->client === null) {
            throw $this->unavailable('unconfigured');
        }
        $reply = $this->client->call(self::OPERATION, [
            'school_id' => $key->id, 'class_ids' => [$classId], 'include' => ['classes'],
        ], new CallContext(
            operationId: CallContext::uuid(),
            correlationId: CallContext::uuid(),
            scope: ['type' => 'school', 'owner' => 'school', 'id' => $key->id, 'purpose' => 'structure.read'],
        ));
        $this->tenant->assertKey($key);
        if (! $reply->ok() || $reply->pending()) {
            throw $this->unavailable(($reply->error?->value ?? 'incomplete_reply').':'.$reply->outcome->value);
        }
        $classes = $reply->data['result']['classes'] ?? null;
        if (! is_array($classes) || ! array_is_list($classes)) {
            throw $this->unavailable('contract_violation');
        }
        if ($classes === []) {
            return null;
        }
        if (count($classes) !== 1 || ($classes[0]['id'] ?? null) !== $classId || ($classes[0]['school_id'] ?? null) !== $key->id) {
            throw $this->unavailable('wrong_class_or_school');
        }

        return $key->id;
    }

    private function unavailable(string $reason): CapabilityUnavailable
    {
        return new CapabilityUnavailable('content.school.class_directory.schoolIdOfClass', 'school', 'wire:'.$reason);
    }
}
