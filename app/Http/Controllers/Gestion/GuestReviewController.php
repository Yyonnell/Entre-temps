<?php

namespace App\Http\Controllers\Gestion;

use App\Advice\GuestTasteProfile;
use App\Http\Controllers\Controller;
use App\Models\Bottle;
use App\Models\Guest;
use App\Models\GuestFavorite;
use App\Models\GuestProfile;
use App\Models\GuestTasting;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Plus › Avis invités (lot 3e, CDC §5) : lecture seule, réservée à l'administrateur, des dégustations,
 * favoris et appréciations que les invités ont explicitement enregistrés, et des seuls profils gustatifs
 * qu'ils ont activés. Filtrable par bouteille, invité et date. Aucune statistique publique, rien n'est
 * modifié ni exposé à la carte.
 */
class GuestReviewController extends Controller
{
    /** Nombre maximal de dégustations renvoyées (les plus récentes d'abord). */
    public const LIMIT = 300;

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'invite' => ['nullable', 'uuid'],
            'bouteille' => ['nullable', 'uuid'],
            'du' => ['nullable', 'date_format:Y-m-d'],
            'au' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:du'],
        ]);
        $guest = isset($data['invite']) ? Guest::query()->where('uuid', $data['invite'])->firstOrFail() : null;
        $bottle = isset($data['bouteille']) ? Bottle::query()->where('uuid', $data['bouteille'])->firstOrFail() : null;

        $scope = function (Builder $q) use ($guest, $bottle) {
            if ($guest) {
                $q->where('guest_id', $guest->id);
            }
            if ($bottle) {
                $q->where('bottle_id', $bottle->id);
            }
        };

        $tastings = GuestTasting::query()->with(['guest:id,uuid,email', 'bottle:id,uuid,name'])->where($scope)
            ->when($data['du'] ?? null, fn ($q, $d) => $q->where('tasted_on', '>=', $d))
            ->when($data['au'] ?? null, fn ($q, $d) => $q->where('tasted_on', '<=', $d))
            ->orderByDesc('tasted_on')->orderByDesc('id')->limit(self::LIMIT + 1)->get();
        $truncated = $tastings->count() > self::LIMIT;

        $favorites = GuestFavorite::query()->with(['guest:id,uuid,email', 'bottle:id,uuid,name'])->where($scope)
            ->when($data['du'] ?? null, fn ($q, $d) => $q->whereDate('created_at', '>=', $d))
            ->when($data['au'] ?? null, fn ($q, $d) => $q->whereDate('created_at', '<=', $d))
            ->orderByDesc('created_at')->orderByDesc('id')->get();

        // Profils : seulement ceux que l'invité a activés. Un profil est global et non daté : avec un filtre de
        // bouteille ou de période, seuls les invités concernés par les dégustations ou favoris retenus figurent.
        $narrowed = $bottle !== null || isset($data['du']) || isset($data['au']);
        $concerned = $tastings->pluck('guest_id')->merge($favorites->pluck('guest_id'))->unique()->values();
        $profiles = GuestProfile::query()->where('enabled', true)
            ->when($guest, fn ($q) => $q->where('guest_id', $guest->id))
            ->when($narrowed, fn ($q) => $q->whereIn('guest_id', $concerned))
            ->get()->map(function (GuestProfile $p) {
                $g = Guest::query()->find($p->guest_id);

                return $g ? ['guest' => $this->guest($g)] + GuestTasteProfile::build($g, $p->corrections ?? []) : null;
            })->filter()->values();

        return response()->json([
            'enabled' => (bool) config('entretemps.guest.notebook'),
            'tastings' => $tastings->take(self::LIMIT)->map(fn (GuestTasting $t) => [
                'id' => $t->uuid,
                'guest' => $this->guest($t->guest),
                'bottle' => $this->bottle($t->bottle, $t->bottle_name),
                'tastedOn' => $t->tasted_on->toDateString(),
                'rating' => $t->rating,
                'ratingLabel' => $t->rating ? GuestTasting::RATINGS[$t->rating] : null,
                'comment' => $t->comment,
                'flavors' => $t->flavors ?? [],
            ])->values()->all(),
            'truncated' => $truncated,
            'favorites' => $favorites->map(fn (GuestFavorite $f) => [
                'id' => $f->uuid,
                'guest' => $this->guest($f->guest),
                'bottle' => $this->bottle($f->bottle, $f->bottle_name),
                'since' => $f->created_at?->toDateString(),
            ])->values()->all(),
            'profiles' => $profiles->all(),
            'filters' => [
                'guests' => Guest::query()->orderBy('email')->get(['uuid', 'email'])->map(fn ($g) => ['id' => $g->uuid, 'email' => $g->email])->all(),
                'bottles' => Bottle::query()->whereIn('id', GuestTasting::query()->whereNotNull('bottle_id')->select('bottle_id'))
                    ->orWhereIn('id', GuestFavorite::query()->whereNotNull('bottle_id')->select('bottle_id'))
                    ->orderBy('name')->get(['uuid', 'name'])->map(fn ($b) => ['id' => $b->uuid, 'name' => $b->name])->all(),
            ],
        ]);
    }

    /** @return array{id: string, email: string} */
    private function guest(Guest $g): array
    {
        return ['id' => $g->uuid, 'email' => $g->email];
    }

    /** @return array{id: string|null, name: string} */
    private function bottle(?Bottle $b, string $name): array
    {
        return ['id' => $b?->uuid, 'name' => $b?->name ?? $name];
    }
}
