<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Journal des actions d'administration et des événements de sécurité.
 * Ne contient jamais de mot de passe, de code, de jeton ni d'identifiant saisi.
 */
class AuditLog extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'audit_log';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['context' => 'array'];
    }

    /** @param  array<string, scalar|null>  $context */
    public static function record(string $action, ?Model $target = null, array $context = []): void
    {
        $request = app()->runningInConsole() && ! app()->runningUnitTests() ? null : request();

        static::query()->create([
            'action' => $action,
            'target_type' => $target ? class_basename($target) : null,
            'target_id' => $target ? (string) ($target->getAttribute('uuid') ?? $target->getKey()) : null,
            'ip' => $request?->ip() ?? 'console',
            'user_agent' => $request ? mb_substr((string) $request->userAgent(), 0, 255) : null,
            'context' => $context ?: null,
        ]);
    }
}
