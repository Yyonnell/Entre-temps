<?php

namespace App\Tasting;

use App\Advice\GuestTasteProfile;
use App\Models\TastingEvent;

/**
 * Goûts d'un groupe d'invités (décision 0063), tirés des seuls profils actifs et partagés avec les hôtes, dans la vue
 * que ceux-ci en ont déjà : ni souvenir privé, ni avis anonyme. Une moyenne par axe ; rien n'est attribué à quelqu'un.
 */
final readonly class GroupTaste
{
    /** Proximité à partir de laquelle une référence est dite proche des goûts du groupe. */
    public const CLOSE = 0.8;

    /** @param  list<array{all: array<string, int>, types: array<string, array<string, int>>}>  $people  niveaux de chacun, sans son nom */
    private function __construct(private array $people, public int $used, private int $invited) {}

    public static function of(TastingEvent $event): self
    {
        $guests = $event->participants()->whereNull('revoked_at')->with('guest.profile')->get()->pluck('guest');
        $people = [];
        foreach ($guests as $guest) {
            if (! $guest->profile?->enabled || ! $guest->profile->shared) {
                continue;
            }
            $levels = GuestTasteProfile::levels($guest, $guest->profile->corrections ?? [], forHosts: true);
            if ($levels['all'] !== [] || $levels['types'] !== []) {
                $people[] = $levels;
            }
        }

        return new self($people, count($people), $guests->count());
    }

    /**
     * Niveaux moyens du groupe pour un type (décision 0083) : chacun y compte avec son goût pour ce type, ou à défaut avec
     * celui de tous ses avis, à titre indicatif.
     *
     * @return array<string, float>
     */
    private function levels(?string $type): array
    {
        $axes = [];
        foreach ($this->people as $p) {
            foreach ($p['types'][$type] ?? $p['all'] as $key => $level) {
                $axes[$key][] = $level;
            }
        }

        return array_map(fn (array $v) => array_sum($v) / count($v), $axes);
    }

    /**
     * Proximité moyenne (0 à 1) sur les axes connus des deux côtés ; null si rien n'est comparable.
     *
     * @param  array<string, int>  $axes  valeurs de la fiche (0 à 5)
     */
    public function fit(array $axes, ?string $type = null): ?float
    {
        $levels = $this->levels($type);
        $common = array_intersect_key($axes, $levels);
        if ($common === []) {
            return null;
        }
        $sum = 0.0;
        foreach ($common as $key => $value) {
            $sum += max(0, 1 - abs(max(1, $value) - $levels[$key]) / 4);
        }

        return $sum / count($common);
    }

    /**
     * Limite à dire à l'hôte : sans désigner personne, ni dire combien.
     *
     * @param  list<string>  $types  types présents dans le parcours
     */
    public function limit(array $types): ?string
    {
        return $this->used > 0 && collect($types)->contains(fn (string $t) => collect($this->people)->contains(fn (array $p) => ! isset($p['types'][$t])))
            ? 'Goûts jugés type par type. Là où les avis d’un invité sont trop peu nombreux, son profil général sert d’indication.' : null;
    }

    public function note(): string
    {
        return match (true) {
            $this->invited === 0 => 'Aucun invité avec Mon carnet n’est encore ajouté : parcours proposé sans profil.',
            $this->used === 0 => 'Aucun profil partagé et renseigné parmi vos invités : parcours proposé sans profil.',
            default => "Profils pris en compte : {$this->used} sur {$this->invited} invité".($this->invited > 1 ? 's' : '').' ajouté'.($this->invited > 1 ? 's' : '').'.',
        };
    }
}
