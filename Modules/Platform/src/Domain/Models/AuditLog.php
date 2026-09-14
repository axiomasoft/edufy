<?php

declare(strict_types=1);

namespace Platform\Domain\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use Platform\Contracts\PersonalData;
use Platform\Database\Factories\AuditLogFactory;

#[PersonalData(subject: 'actor_id')]
#[Table(name: 'audit_log', keyType: 'int', incrementing: true, timestamps: false)]
final class AuditLog extends Model
{
    use BelongsToSchool, HasFactory;

    protected $guarded = [];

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
