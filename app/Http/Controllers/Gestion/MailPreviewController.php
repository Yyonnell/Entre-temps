<?php

namespace App\Http\Controllers\Gestion;

use App\Http\Controllers\Controller;
use App\Mail\GuestHostLinkMail;
use App\Mail\GuestLoginLinkMail;
use App\Mail\GuestWelcomeMail;
use Illuminate\Http\Response;
use Illuminate\Mail\Mailable;

/**
 * Aperçus des e-mails (décision 0058) : administrateur avec TOTP confirmé, jamais en production. Exemples fictifs ;
 * aucun envoi, aucun jeton créé, aucune donnée d'invité lue.
 */
class MailPreviewController extends Controller
{
    /** Seul un texte manifestement fictif remplace les jetons. */
    private const FAKE_TOKEN = 'exemple-fictif';

    /** @return array<string, array{label: string, mail: Mailable}> */
    private static function models(): array
    {
        $url = rtrim((string) config('app.url'), '/').'/';

        return [
            'bienvenue' => ['label' => 'Bienvenue', 'mail' => new GuestWelcomeMail($url)],
            'mot-de-passe' => ['label' => 'Mot de passe oublié', 'mail' => new GuestLoginLinkMail($url.'#carnet='.self::FAKE_TOKEN, 24)],
            'lien-hote' => ['label' => 'Lien envoyé par un hôte', 'mail' => new GuestHostLinkMail($url.'#carnet='.self::FAKE_TOKEN, 24)],
        ];
    }

    public static function available(): bool
    {
        return ! app()->isProduction();
    }

    public function index(): Response
    {
        abort_unless(self::available(), 404);

        return response()->view('gestion.apercus-emails', ['models' => self::models()]);
    }

    public function show(string $model, string $format): Response
    {
        abort_unless(self::available(), 404);
        $mail = self::models()[$model]['mail'] ?? abort(404);
        if ($format === 'texte') {
            return response($this->text($mail), 200, ['Content-Type' => 'text/plain; charset=UTF-8']);
        }

        // Styles en ligne nécessaires aux e-mails : autorisés sur cette seule page, sans script ni ressource distante.
        return response($mail->render(), 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Content-Security-Policy' => "default-src 'none'; img-src data:; style-src 'unsafe-inline'; form-action 'none'; base-uri 'none'; frame-ancestors 'none'",
        ]);
    }

    private function text(Mailable $mail): string
    {
        return html_entity_decode(view((string) $mail->content()->text, $mail->buildViewData())->render(), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
}
