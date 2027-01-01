<?php

namespace App\Http\Controllers\Gestion;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\User;
use App\Support\RecentAuth;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;

/**
 * Confirmation récente de l'authentification avant une action sensible
 * (création, révocation, renouvellement d'un lien, affichage d'un QR).
 * Exige le mot de passe ET un code TOTP valide non rejoué ; valable
 * `auth.password_timeout` secondes (10 minutes par défaut).
 *
 * La page propose aussi la confirmation par clé d'accès (PasskeyConfirmController),
 * sauf quand une confirmation forte est demandée (`?fort=1`, inscription d'une clé).
 */
class RecentAuthController extends Controller
{
    /** Pages de l'administration vers lesquelles revenir après confirmation. */
    private const RETURN_PAGES = ['acces', 'securite'];

    public function show(Request $request): View|JsonResponse
    {
        // Fenêtre de confirmation de la gestion (décision 0091) : la page d'origine reste ouverte.
        if ($request->expectsJson()) {
            return response()->json(['passkey' => $request->user() instanceof User && $request->user()->hasPasskeysEnabled()]);
        }

        // Retour vers l'écran d'origine après confirmation : nom de page connu ou chemin interne /gestion/… seulement.
        $retour = (string) $request->query('retour', '');
        if (in_array($retour, self::RETURN_PAGES, true)) {
            $request->session()->put('url.intended', url('/gestion/'.$retour));
        } elseif (preg_match('#^/gestion/(collection|plus|parametres|degustations|sommelier|acces|securite|imports|sauvegarde|ia|conseils|invites|avis|statistiques|qualite)(/[A-Za-z0-9-]*)?(\?onglet=[a-z]+)?$#', $retour)) {
            $request->session()->put('url.intended', url($retour));
        }

        $user = $request->user();
        $strong = $request->boolean('fort');

        return view('gestion.auth.confirm-password', [
            'strong' => $strong,
            'passkeyAvailable' => ! $strong && $user instanceof User && $user->hasPasskeysEnabled(),
        ]);
    }

    public function store(Request $request, TwoFactorAuthenticationProvider $provider): RedirectResponse|JsonResponse
    {
        $request->validate([
            'password' => ['required', 'string'],
            'code' => ['required', 'string'],
        ]);

        $user = $request->user();
        $code = preg_replace('/\D/', '', (string) $request->input('code'));

        // Le code n'est vérifié (et donc consommé) que si le mot de passe est correct.
        $ok = Hash::check((string) $request->input('password'), (string) $user->password)
            && $code !== ''
            && $provider->verify(decrypt($user->two_factor_secret), $code);

        if (! $ok) {
            AuditLog::record('auth.confirm_failed', $user, ['method' => 'password_totp']);

            throw ValidationException::withMessages(['password' => 'Mot de passe ou code incorrect.']);
        }

        RecentAuth::markConfirmed($request, strong: true);
        $request->session()->regenerate();
        AuditLog::record('auth.confirmed', $user, ['method' => 'password_totp']);

        // Le jeton CSRF change avec la session : la page restée ouverte en a besoin pour reprendre l'action.
        return $request->expectsJson() ? response()->json(['csrf' => $request->session()->token()]) : redirect()->intended('/gestion/acces');
    }
}
