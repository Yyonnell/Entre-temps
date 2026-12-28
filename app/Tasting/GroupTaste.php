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

    /**
     * @param  array<string, float>  $levels  niveau moyen (1 à 5) par axe
     * @param  array<string, int>  $contributors  profils renseignés par axe
     */
    private function __construct(private array $levels, private array $contributors, public int $used, private int $invited) {}

    public static function of(TastingEvent $event): self
    {
        $guests = $event->participants()->whereNull('revoked_at')->with('guest.profile')->get()->pluck('guest');
        $axes = [];
        $used = 0;
        foreach ($guests as $guest) {
            if (! $guest->profile?->enabled || ! $guest->profile->shared) {
                continue;
            }
            $levels = collect(GuestTasteProfile::build($guest, $guest->profile->corrections ?? [], forHosts: true)['axes'])->whereNotNull('effective')->pluck('effective', 'key');
            if ($levels->isEmpty()) {
                continue;
            }
            $used++;
            foreach ($levels as $key => $level) {
                $axes[$key][] = (int) $level;
            }
        }

        return new self(array_map(fn (array $v) => array_sum($v) / count($v), $axes), array_map('count', $axes), $used, $guests->count());
    }

    /**
     * Moyennes du groupe pour un moteur extérieur : seulement les axes renseignés par deux profils au moins, car la
     * moyenne d'un seul serait sa valeur.
     *
     * @return array<string, float>
     */
    public function levels(): array
    {
        return array_map(fn (float|int $v) => round($v, 1), array_filter($this->levels, fn (string $axis) => ($this->contributors[$axis] ?? 0) >= 2, ARRAY_FILTER_USE_KEY));
    }

    /**
     * Proximité moyenne (0 à 1) sur les axes connus des deux côtés ; null si rien n'est comparable.
     *
     * @param  array<string, int>  $axes  valeurs de la fiche (0 à 5)
     */
    public function fit(array $axes): ?float
    {
        $common = array_intersect_key($axes, $this->levels);
        if ($common === []) {
            return null;
        }
        $sum = 0.0;
        foreach ($common as $key => $value) {
            $sum += max(0, 1 - abs(max(1, $value) - $this->levels[$key]) / 4);
        }

        return $sum / count($common);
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
