<?php

namespace App\Ai\Live;

/** Issue d'un appel direct : données lues (non fiables, à valider par l'appelant) ou motif de repli, sans détail technique. */
final readonly class LiveReply
{
    /** @param  ?array<mixed>  $data */
    public function __construct(public ?array $data, public ?string $why = null, public float $bound = 0.0) {}
}
