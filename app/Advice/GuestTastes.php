<?php

namespace App\Advice;

/**
 * Goûts d'une personne pour une demande à l'IA de la carte (décisions 0081 et 0083), sans rien qui l'identifie. Un seul type
 * en jeu : ses niveaux pour ce type. Plusieurs : chaque bouteille reçoit ici son accord avec le goût pour son type, et les
 * niveaux ne partent pas ; il ne sort donc jamais plus que les niveaux d'un profil.
 */
final readonly class GuestTastes
{
    /**
     * @param  array<string, int>  $levels  niveaux (1 à 5) du type en jeu, ou de tous les avis
     * @param  bool  $specific  niveaux propres au type en jeu
     * @param  array<string, array<string, int>>  $byType  niveaux par type (slug), si aucun type n'est imposé
     */
    public function __construct(public array $levels = [], public bool $specific = false, public array $byType = []) {}

    public function any(): bool
    {
        return $this->levels !== [] || array_filter($this->byType) !== [];
    }

    /** @param  array<string, int>  $axes  valeurs de la fiche */
    public function accord(string $type, array $axes): ?string
    {
        $fit = GuestTasteProfile::fit($this->byType[$type] ?? $this->levels, $axes);

        return $fit === null ? null : ($fit >= 0.75 ? 'proche' : ($fit >= 0.5 ? 'moyen' : 'éloigné')).(isset($this->byType[$type]) ? '' : ', indicatif');
    }
}
