<?php

declare(strict_types=1);

namespace Platform\Domain\Models;

use Edufy\Kernel\Tenancy\BelongsToSchool;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use Edufy\Kernel\Lifecycle\PersonalData;
use Platform\Database\Factories\AuditLogFactory;

/**
 * @property int $id
 * @property string|null $actor_id
 * @property string|null $actor_role
 * @property string|null $panel
 * @property string|null $school_id
 * @property string $action
 * @property string $access_kind
 * @property string|null $object_type
 * @property string|null $object_id
 * @property string|null $scope_type
 * @property string|null $scope_id
 * @property array<string, mixed>|null $payload
 * @property string|null $ip
 * @property CarbonImmutable $created_at
 */
#[PersonalData(subject: 'actor_id')]
#[Table(name: 'audit_log', keyType: 'int', incrementing: true, timestamps: false)]
final class AuditLog extends Model
{
    /** @use HasFactory<AuditLogFactory> */
    use BelongsToSchool, HasFactory;

    protected $guarded = [];

    public function newEloquentBuilder($query)
    {
        return new AuditQueryBuilder($query);
    }

    protected function casts(): array
    {
        return ['id' => 'integer', 'payload' => 'array', 'created_at' => 'immutable_datetime'];
    }

    public function save(array $options = [])
    {
        throw new LogicException('AuditLog — модель чтения, запись выполняет AuditPort по полному ключу.');
    }

    public function delete()
    {
        throw new LogicException('AuditLog — append-only, instance delete запрещён.');
    }

    public function getQueueableId()
    {
        throw new LogicException('В job передаётся AuditKey, а не AuditLog.');
    }

    public function resolveRouteBinding($value, $field = null)
    {
        throw new LogicException('AuditLog адресуется полным AuditKey.');
    }

    protected static function newFactory(): AuditLogFactory
    {
        return AuditLogFactory::new();
    }
}
