{{--
    Charte commune de tous les e-mails (décision 0058) : en-tête et pied noirs, corps ivoire, accents dorés, un seul
    bouton principal. Logo joint au message : aucune image distante, donc aucun suivi d'ouverture.
    Sections : titre, apercu (résumé de la boîte de réception), contenu, note. Variables facultatives : bouton, url.
--}}
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light only">
    <meta name="supported-color-schemes" content="light only">
    <title>@yield('titre')</title>
    <style>
        @media (max-width: 480px) {
            .bloc { padding-left: 22px !important; padding-right: 22px !important; }
            .bouton { display: block !important; text-align: center !important; }
        }
    </style>
</head>
<body style="margin: 0; padding: 0; background: #E9E1D3;">
<div style="display: none; max-height: 0; overflow: hidden;">@yield('apercu')</div>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background: #E9E1D3;">
    <tr>
        <td align="center" style="padding: 24px 12px;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width: 560px; background: #FBF6EC;">
                <tr>
                    <td align="center" bgcolor="#19181C" style="padding: 26px 24px; background: #19181C; border-bottom: 3px solid #D6AD67;">
                        <img src="{{ $message->embed(resource_path('images/marque/logo-email.png')) }}" width="260" height="69" alt="L’Entre-Temps" style="display: block; border: 0; max-width: 100%; height: auto; color: #D6AD67; font: 22px Georgia, serif;">
                    </td>
                </tr>
                <tr>
                    <td class="bloc" style="padding: 34px 40px 30px; font-family: Georgia, 'Times New Roman', serif; font-size: 17px; line-height: 1.6; color: #2B2730;">
                        <h1 style="margin: 0 0 18px; font-size: 26px; line-height: 1.25; font-weight: normal; color: #19181C;">@yield('titre')</h1>
                        @yield('contenu')
                        @isset($url)
                            <p style="margin: 28px 0;">
                                <a class="bouton" href="{{ $url }}" style="display: inline-block; padding: 14px 28px; background: #D6AD67; border-radius: 8px; color: #19181C; font-family: Helvetica, Arial, sans-serif; font-size: 16px; font-weight: bold; text-decoration: none;">@yield('bouton')</a>
                            </p>
                        @endisset
                        @hasSection('note')
                            <p style="margin: 0 0 22px; font-size: 15px; color: #5E5664;">@yield('note')</p>
                        @endif
                        <p style="margin: 0;">Au plaisir de trinquer avec toi,<br><em style="font-size: 20px; color: #7A5A22;">Lionel</em></p>
                    </td>
                </tr>
                <tr>
                    <td align="center" bgcolor="#19181C" style="padding: 20px 24px; background: #19181C; font-family: Georgia, serif; font-size: 15px; font-style: italic; color: #D6AD67;">
                        L’harmonie des sens
                    </td>
                </tr>
            </table>
        </td>
    </tr>
</table>
</body>
</html>
