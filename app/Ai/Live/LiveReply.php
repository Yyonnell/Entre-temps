<?php

namespace App\Ai\Live;

/** Issue d'un appel direct : données lues (non fiables, à valider par l'appelant) ou motif de repli, sans détail technique. */
final readonly class LiveReply
{
    /**
     * @param  ?array<mixed>  $data
     * @param  ?string  $key  repère privé de la demande, pour la retenir une fois validée (LiveEngine::remember)
     * @param  bool  $repeated  réponse déjà obtenue pour des données identiques : aucun nouvel appel
     */
    public function __construct(public ?array $data, public ?string $why = null, public float $bound = 0.0, public ?string $key = null, public bool $repeated = false) {}
}
