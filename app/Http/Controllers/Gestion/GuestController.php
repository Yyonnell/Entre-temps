<?php

namespace App\Http\Controllers\Gestion;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Guest;
use App\Services\GuestIdentity;
use Illuminate\Http\JsonResponse;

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
            ])->all(),
        ]);
    }

    public function destroy(string $guest, GuestIdentity $identity): JsonResponse
    {
        $model = Guest::query()->where('uuid', $guest)->firstOrFail();
        AuditLog::record('guest.erased_by_owner', $model);
        $identity->erase($model->email);

        return response()->json(['ok' => true]);
    }
}
