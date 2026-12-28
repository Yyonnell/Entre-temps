<?php

namespace App\Http\Controllers\Card;

use App\Http\Controllers\Controller;
use App\Models\AnonymousReview;
use App\Models\Bottle;
use App\Models\GuestTasting;
use App\Services\CardAccess;
use App\Services\TastingInput;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Avis transmis volontairement aux hôtes, sans compte (décision 0056).
 *
 * - Session de carte exigée. Rien n'est lu ici : l'avis n'est jamais montré à un autre invité.
 * - L'appareil choisit une clé (envoi répété sans doublon) et un secret de 256 bits, dont seule l'empreinte est
 *   gardée : lui seul permet de modifier ou retirer l'avis. Une clé connue sans le secret répond comme inconnue.
 * - Abus : plafonds par session de carte et pour toute la carte, par jour, en plus de la limite par minute. Les
 *   compteurs vivent dans le cache ; l'avis ne garde ni session, ni adresse IP.
 */
class AnonymousReviewController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(TastingInput::strictRules() + [
            'key' => ['required', 'uuid'],
            'secret' => $this->secretRule(),
            'bottle' => ['required', 'uuid'],
        ]);
        $values = TastingInput::values($data);
        if ($values['rating'] === null && $values['comment'] === null && $values['flavors'] === null && ($values['perceptions'] ?? null) === null) {
            throw ValidationException::withMessages(['rating' => 'Ajoute une appréciation, une saveur ou un commentaire avant l’envoi.']);
        }

        if ($existing = AnonymousReview::query()->where('client_key', $data['key'])->first()) {
            return $this->replay($existing, $data['secret']);
        }

        $bottle = Bottle::query()->onCard()->where('uuid', $data['bottle'])->first();
        abort_if($bottle === null, 404);

        if (! $this->withinCaps($request)) {
            return response()->json(['error' => 'too_many_reviews'], 429);
        }

        try {
            AnonymousReview::query()->create([
                'uuid' => (string) Str::uuid7(),
                'bottle_id' => $bottle->id,
                'bottle_name' => $bottle->name,
                'client_key' => $data['key'],
                'secret_hash' => CardAccess::hash($data['secret']),
            ] + $values);
        } catch (UniqueConstraintViolationException) {
            return $this->replay(AnonymousReview::query()->where('client_key', $data['key'])->firstOrFail(), $data['secret']);
        }

        return response()->json(['ok' => true], 201);
    }

    public function update(Request $request, string $key): JsonResponse
    {
        $data = $request->validate(TastingInput::strictRules() + ['secret' => $this->secretRule()]);
        $this->own($key, $data['secret'])->fill(TastingInput::values($data))->save();

        return response()->json(['ok' => true]);
    }

    public function destroy(Request $request, string $key): JsonResponse
    {
        $data = $request->validate(['secret' => $this->secretRule()]);
        $review = $this->own($key, $data['secret']);
        // Avis déjà rattaché à un carnet : il s'y retire (la dégustation et l'avis restent cohérents).
        abort_if(GuestTasting::query()->where('anonymous_review_id', $review->id)->exists(), 409);
        $review->delete();

        return response()->json(['ok' => true]);
    }

    /** Même envoi répété (réponse perdue) : accepté sans doublon ; autre secret : refus sans détail. */
    private function replay(AnonymousReview $review, string $secret): JsonResponse
    {
        abort_unless(hash_equals($review->secret_hash, CardAccess::hash($secret)), 404);

        return response()->json(['ok' => true]);
    }

    private function own(string $key, string $secret): AnonymousReview
    {
        $review = AnonymousReview::query()->where('client_key', $key)->first();
        abort_if($review === null || ! hash_equals($review->secret_hash, CardAccess::hash($secret)), 404);

        return $review;
    }

    /** @return list<string> */
    private function secretRule(): array
    {
        return ['required', 'string', 'regex:/\A[A-Za-z0-9_-]{43}\z/'];
    }

    private function withinCaps(Request $request): bool
    {
        $day = now('Europe/Zurich')->format('Ymd');
        $session = (string) $request->attributes->get('card_session')->getKey();

        return RateLimiter::hit("avis-anonyme:session:{$session}:{$day}", 86400) <= config('entretemps.guest.anonymous_per_session_per_day')
            && RateLimiter::hit("avis-anonyme:carte:{$day}", 86400) <= config('entretemps.guest.anonymous_per_day');
    }
}
