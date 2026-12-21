<?php

namespace App\Support;

use Laravel\Passkeys\Actions\GenerateRegistrationOptions;
use Laravel\Passkeys\Passkeys;
use Webauthn\PublicKeyCredentialRpEntity;

/**
 * Options d'inscription d'une clé d'accès administrateur.
 *
 * Reprend les choix du paquet (clé découvrable, vérification de l'utilisateur
 * obligatoire, attestation « none », ES256 puis RS256) et donne un nom lisible
 * au service dans le gestionnaire de clés de l'appareil. Le nom indique
 * l'environnement hors production : une clé TEST ne se confond pas avec la clé
 * définitive (et elle est de toute façon liée au domaine TEST).
 */
class AdminRegistrationOptions extends GenerateRegistrationOptions
{
    protected function relyingParty(): PublicKeyCredentialRpEntity
    {
        $name = 'L’Entre-Temps';

        if (! app()->environment('production')) {
            $name .= ' ('.strtoupper((string) app()->environment()).')';
        }

        return PublicKeyCredentialRpEntity::create(name: $name, id: Passkeys::relyingPartyId());
    }
}
