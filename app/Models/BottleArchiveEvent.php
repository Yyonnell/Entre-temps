<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Historique privé : archivage, restauration, annulation, suppression définitive. */
class BottleArchiveEvent extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    public static function log(Bottle $bottle, string $action): void
    {
        static::query()->create([
            'bottle_id' => $action === 'deleted' ? null : $bottle->id,
            'bottle_uuid' => $bottle->uuid,
            'bottle_name' => $bottle->name,
            'action' => $action,
        ]);
    }
}
