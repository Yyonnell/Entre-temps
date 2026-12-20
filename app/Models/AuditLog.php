<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Journal minimal des actions d'administration, sans donnée personnelle. */
class AuditLog extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'audit_log';

    protected $guarded = ['id'];

    public static function record(string $action, ?Model $target = null): void
    {
        static::query()->create([
            'action' => $action,
            'target_type' => $target ? class_basename($target) : null,
            'target_id' => $target ? (string) ($target->getAttribute('uuid') ?? $target->getKey()) : null,
        ]);
    }
}
