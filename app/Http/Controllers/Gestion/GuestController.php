<?php

namespace App\Http\Controllers\Gestion;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Guest;
use App\Models\GuestLoginLink;
use App\Services\GuestIdentity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Invités identifiés pour Mon carnet (lot 3b) : liste et effacement à leur demande.
 * Aucune donnée de carnet n'est encore stockée (lot 3c) ; l'effacement supprime l'adresse,
 * les liens, les sessions et les clés d'accès de l'invité.
 */
class GuestController extends Controller
{
    public function index(): JsonResponse
    {
        $guests = Guest::query()->withCount(['sessions'])->withExists('credential')->orderByDesc('last_login_at')->get();

        $pending = GuestLoginLink::query()->whereNotNull('guest_id')->whereNull('used_at')->where('expires_at', '>', now())->pluck('email', 'guest_id');

        return response()->json([
            'enabled' => (bool) config('entretemps.guest.notebook'),
            'guests' => $guests->map(fn (Guest $g) => [
                'id' => $g->uuid,
                'email' => $g->email,
                'emailVerified' => $g->email_verified_at !== null,
                'firstName' => $g->first_name,
                'createdAt' => $g->created_at?->toIso8601String(),
                'lastLoginAt' => $g->last_login_at?->toIso8601String(),
                'hasPassword' => (bool) $g->credential_exists,
                'sessions' => $g->sessions_count,
                // Lien d'un hôte pas encore ouvert : l'adresse qui l'a reçu.
                'pendingLink' => $pending->get($g->id),
            ])->all(),
        ]);
    }

    /**
     * Adresse corrigée ou mot de passe perdu (décision 0064) : l'hôte répond de la personne, le lien ouvre le carnet entier.
     * L'adresse ne change qu'à l'ouverture du lien.
     */
    public function sendLink(Request $request, string $guest, GuestIdentity $identity): JsonResponse
    {
        abort_unless((bool) config('entretemps.guest.notebook'), 404);
        $model = Guest::query()->where('uuid', $guest)->firstOrFail();
        $data = $request->validate(['email' => ['required', 'string', 'email:strict', 'max:254']], ['email.*' => 'Adresse e-mail invalide.']);

        try {
            $sent = $identity->sendHostLink($model, $data['email']);
        } catch (Throwable $e) {
            Log::warning('Envoi du lien d’un hôte impossible : '.$e::class);

            return response()->json(['error' => 'mail_unavailable', 'message' => 'L’e-mail n’a pas pu être envoyé. Rien n’a changé.'], 503);
        }
        if (! $sent) {
            throw ValidationException::withMessages(['email' => 'Cette adresse a déjà un autre carnet.']);
        }
        AuditLog::record('guest.link_sent_by_owner', $model);

        return response()->json(['ok' => true]);
    }

    public function destroy(string $guest, GuestIdentity $identity): JsonResponse
    {
        $model = Guest::query()->where('uuid', $guest)->firstOrFail();
        AuditLog::record('guest.erased_by_owner', $model);
        $identity->erase($model->email);

        return response()->json(['ok' => true]);
    }
}
