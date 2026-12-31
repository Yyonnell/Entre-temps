<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Analyse de Charles d'un profil gustatif (décision 0096). Lue et écrite par App\Advice\TasteInsight seulement. */
class TasteEnrichment extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['id', 'guest_id', 'host_id', 'proofs'];

    protected function casts(): array
    {
        return ['data' => 'array', 'proofs' => 'array'];
    }
}
