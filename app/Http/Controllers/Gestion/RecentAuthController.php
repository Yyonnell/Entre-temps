<?php

namespace App\Http\Controllers\Gestion;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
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
 */
class RecentAuthController extends Controller
{
    public function show(Request $request): View
    {
        // Retour vers l'écran d'origine après confirmation (chemin interne /gestion/… seulement).
        $back = (string) $request->query('retour', '');
        if (preg_match('#^/gestion/(collection|plus|acces|imports|sauvegarde)(/[A-Za-z0-9-]*)?$#', $back)) {
            $request->session()->put('url.intended', $back);
        }

        return view('gestion.auth.confirm-password');
    }

    public function store(Request $request, TwoFactorAuthenticationProvider $provider): RedirectResponse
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
            AuditLog::record('auth.confirm_failed', $user);

            throw ValidationException::withMessages(['password' => 'Mot de passe ou code incorrect.']);
        }

        $request->session()->put('auth.password_confirmed_at', time());
        $request->session()->regenerate();
        AuditLog::record('auth.confirmed', $user);

        return redirect()->intended('/gestion/acces');
    }
}
