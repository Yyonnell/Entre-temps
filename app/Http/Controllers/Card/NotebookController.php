<?php

namespace App\Http\Controllers\Card;

use App\Advice\GuestTasteProfile;
use App\Http\Controllers\Controller;
use App\Models\AromaFamily;
use App\Models\Axis;
use App\Models\Bottle;
use App\Models\Guest;
use App\Models\GuestFavorite;
use App\Models\GuestTasting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Mon carnet (lot 3c, décision 0021) : dégustations et favoris de l'invité identifié.
 *
 * - Chaque requête est limitée aux données de l'invité de la session (`guest.identity`) :
 *   l'UUID d'une dégustation d'autrui répond 404, comme un UUID inexistant.
 * - On n'ajoute une dégustation ou un favori que sur une référence actuellement à la carte ;
 *   les souvenirs déjà enregistrés restent visibles quand la référence est terminée ou retirée.
 * - Aucune donnée privée de la collection n'est exposée : nom conservé et état (à la carte, terminée).
 */
class NotebookController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $guest = $this->guest($request);

        return response()->json($this->snapshot($guest));
    }

    public function store(Request $request): JsonResponse
    {
        $guest = $this->guest($request);
        $data = $request->validate($this->rules() + [
            'bottle' => ['required', 'uuid'],
            'client_key' => ['required', 'uuid'],
        ]);

        $bottle = $this->onCard($data['bottle']);

        // Soumission répétée (même clé d'appareil) : la dégustation existante est rendue, sans doublon.
        $existing = $guest->tastings()->where('client_key', $data['client_key'])->first();
        if ($existing) {
            return response()->json(['tasting' => $this->present($existing->load('bottle'))]);
        }

        $tasting = DB::transaction(function () use ($guest, $bottle, $data) {
            Guest::query()->whereKey($guest->getKey())->lockForUpdate()->first();
            $again = $guest->tastings()->where('client_key', $data['client_key'])->first();

            return $again ?? $guest->tastings()->create([
                'uuid' => (string) Str::uuid7(),
                'bottle_id' => $bottle->id,
                'bottle_name' => $bottle->name,
                'client_key' => $data['client_key'],
            ] + $this->values($data));
        });

        return response()->json(['tasting' => $this->present($tasting->load('bottle'))], $tasting->wasRecentlyCreated ? 201 : 200);
    }

    public function update(Request $request, string $tasting): JsonResponse
    {
        $model = $this->own($request, $tasting);
        $data = $request->validate($this->rules());
        $model->fill($this->values($data))->save();

        return response()->json(['tasting' => $this->present($model->load('bottle'))]);
    }

    public function destroy(Request $request, string $tasting): JsonResponse
    {
        $this->own($request, $tasting)->delete();

        return response()->json(['ok' => true]);
    }

    public function favorite(Request $request, string $bottle): JsonResponse
    {
        $guest = $this->guest($request);
        $model = $this->onCard($bottle);
        DB::transaction(function () use ($guest, $model) {
            Guest::query()->whereKey($guest->getKey())->lockForUpdate()->first();
            if (! $guest->favorites()->where('bottle_id', $model->id)->exists()) {
                $guest->favorites()->create(['uuid' => (string) Str::uuid7(), 'bottle_id' => $model->id, 'bottle_name' => $model->name]);
            }
        });

        return response()->json(['ok' => true]);
    }

    /** Retrait depuis la fiche (référence à la carte, par son identifiant public). */
    public function unfavorite(Request $request, string $bottle): JsonResponse
    {
        $guest = $this->guest($request);
        $model = $this->onCard($bottle);
        $guest->favorites()->where('bottle_id', $model->id)->delete();

        return response()->json(['ok' => true]);
    }

    /** Retrait depuis le carnet, par l'identifiant propre du favori (aussi pour une référence hors carte). */
    public function destroyFavorite(Request $request, string $favorite): JsonResponse
    {
        $deleted = $this->guest($request)->favorites()->where('uuid', $favorite)->delete();
        abort_if($deleted === 0, 404);

        return response()->json(['ok' => true]);
    }

    /** Export personnel (CDC §5 : export et suppression par utilisateur). */
    /** Profil gustatif facultatif : rien n'est calculé ni montré tant que l'invité ne l'a pas activé. */
    public function profile(Request $request): JsonResponse
    {
        return response()->json($this->presentProfile($this->guest($request)));
    }

    public function updateProfile(Request $request): JsonResponse
    {
        $guest = $this->guest($request);
        $axes = Axis::query()->pluck('key')->all();
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'corrections' => ['nullable', 'array', 'max:'.count($axes)],
            'corrections.*' => [Rule::in(GuestTasteProfile::CORRECTIONS)],
        ]);
        $corrections = $data['corrections'] ?? [];
        $unknown = array_diff(array_keys($corrections), $axes);
        if ($unknown !== []) {
            throw ValidationException::withMessages(['corrections' => 'Caractéristique inconnue.']);
        }
        $corrections = array_map(fn ($v) => $v === 'ignore' ? 'ignore' : (int) $v, $corrections);

        // Désactiver efface aussi les corrections : aucune donnée de profil n'est gardée sans usage.
        $guest->profile()->updateOrCreate([], $data['enabled']
            ? ['enabled' => true, 'corrections' => $corrections ?: null]
            : ['enabled' => false, 'corrections' => null]);

        return response()->json($this->presentProfile($guest->refresh()));
    }

    /** @return array<string, mixed> */
    private function presentProfile(Guest $guest): array
    {
        $settings = $guest->profile;
        if (! $settings?->enabled) {
            return ['enabled' => false];
        }

        return ['enabled' => true] + GuestTasteProfile::build($guest, $settings->corrections ?? []);
    }

    public function export(Request $request): Response
    {
        $guest = $this->guest($request);
        $payload = [
            'format' => 'entre-temps-mon-carnet',
            'version' => 1,
            'exported_at' => now()->toIso8601String(),
            'email' => $guest->email,
        ] + $this->snapshot($guest) + [
            'profile' => ['enabled' => (bool) $guest->profile?->enabled, 'corrections' => $guest->profile?->corrections ?? []],
        ];

        return response()->json($payload, 200, [
            'Content-Disposition' => 'attachment; filename="mon-carnet-entre-temps.json"',
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** @return array{tastings: list<array<string, mixed>>, favorites: list<array<string, mixed>>, ratings: array<int, string>} */
    private function snapshot(Guest $guest): array
    {
        $tastings = $guest->tastings()->with('bottle')->orderByDesc('tasted_on')->orderByDesc('id')->get();
        $favorites = $guest->favorites()->with('bottle')->orderBy('created_at')->orderBy('id')->get();

        return [
            'tastings' => $tastings->map(fn (GuestTasting $t) => $this->present($t))->all(),
            'favorites' => $favorites->map(fn (GuestFavorite $f) => ['id' => $f->uuid, 'bottle' => $this->bottle($f->bottle, $f->bottle_name)])->all(),
            'ratings' => GuestTasting::RATINGS,
        ];
    }

    /** @return array<string, mixed> */
    private function present(GuestTasting $t): array
    {
        return [
            'id' => $t->uuid,
            'bottle' => $this->bottle($t->bottle, $t->bottle_name),
            'tastedOn' => $t->tasted_on->format('Y-m-d'),
            'rating' => $t->rating,
            'comment' => $t->comment,
            'flavors' => $t->flavors ?? [],
            'createdAt' => $t->created_at?->toIso8601String(),
            'updatedAt' => $t->updated_at?->toIso8601String(),
        ];
    }

    /**
     * État public d'une référence pour le carnet : identifiant seulement si elle est à la carte.
     *
     * @return array{id: string|null, name: string, state: string}
     */
    private function bottle(?Bottle $b, string $name): array
    {
        if ($b === null) {
            return ['id' => null, 'name' => $name, 'state' => 'removed'];
        }
        if ($b->isOnCard()) {
            return ['id' => $b->uuid, 'name' => $b->name, 'state' => 'available'];
        }

        return ['id' => null, 'name' => $name, 'state' => $b->status === Bottle::STATUS_FINISHED ? 'finished' : 'removed'];
    }

    /** @return array<string, mixed> */
    private function rules(): array
    {
        $today = Carbon::now('Europe/Zurich')->format('Y-m-d');

        return [
            'tasted_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before_or_equal:'.$today],
            'rating' => ['nullable', 'integer', Rule::in(array_keys(GuestTasting::RATINGS))],
            'comment' => ['nullable', 'string', 'max:2000'],
            'flavors' => ['nullable', 'array', 'max:12'],
            'flavors.*' => ['string', 'distinct', Rule::in(AromaFamily::query()->pluck('key')->all())],
        ];
    }

    /** @return array<string, mixed> */
    private function values(array $data): array
    {
        $comment = isset($data['comment']) ? trim((string) $data['comment']) : '';

        return [
            'tasted_on' => $data['tasted_on'],
            'rating' => $data['rating'] ?? null,
            'comment' => $comment === '' ? null : $comment,
            'flavors' => array_values($data['flavors'] ?? []) ?: null,
        ];
    }

    private function onCard(string $uuid): Bottle
    {
        $bottle = Str::isUuid($uuid) ? Bottle::query()->onCard()->where('uuid', $uuid)->first() : null;
        abort_if($bottle === null, 404);

        return $bottle;
    }

    private function own(Request $request, string $uuid): GuestTasting
    {
        $tasting = $this->guest($request)->tastings()->where('uuid', $uuid)->first();
        abort_if($tasting === null, 404);

        return $tasting;
    }

    private function guest(Request $request): Guest
    {
        $guest = $request->attributes->get('guest');
        abort_unless($guest instanceof Guest, 401);

        return $guest;
    }
}
