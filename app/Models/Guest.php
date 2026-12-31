<?php

namespace App\Models;

use Illuminate\Auth\Authenticatable as AuthenticatableTrait;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Laravel\Passkeys\Contracts\PasskeyUser;

/**
 * Invité identifié pour Mon carnet. Jamais authentifié auprès de la garde Laravel :
 * le contrat PasskeyUser sert seulement à générer les options d'inscription WebAuthn.
 */
class Guest extends Model implements PasskeyUser
{
    use AuthenticatableTrait;

    protected $guarded = ['id'];

    protected $hidden = ['id'];

    protected function casts(): array
    {
        return ['last_login_at' => 'datetime', 'email_verified_at' => 'datetime'];
    }

    public function sessions(): HasMany
    {
        return $this->hasMany(GuestSession::class);
    }

    public function tastings(): HasMany
    {
        return $this->hasMany(GuestTasting::class);
    }

    /** Inscriptions aux dégustations organisées (lot 6e-2). */
    public function tastingParticipations(): HasMany
    {
        return $this->hasMany(TastingEventParticipant::class);
    }

    public function favorites(): HasMany
    {
        return $this->hasMany(GuestFavorite::class);
    }

    public function profile(): HasOne
    {
        return $this->hasOne(GuestProfile::class);
    }

    /** Analyses de Charles gardées dans son profil (décision 0096). */
    public function tasteEnrichments(): HasMany
    {
        return $this->hasMany(TasteEnrichment::class);
    }

    public function credential(): HasOne
    {
        return $this->hasOne(GuestCredential::class);
    }

    public function passkeys(): HasMany
    {
        return $this->hasMany(GuestPasskey::class);
    }

    public function hasPasskeysEnabled(): bool
    {
        return true;
    }

    public function getPasskeyUserHandle(): string
    {
        // Identifiant opaque propre à l'invité, distinct de celui de l'administrateur.
        return 'invite:'.$this->uuid;
    }

    public function getPasskeyDisplayName(): string
    {
        return 'Mon carnet — L’Entre-Temps';
    }

    public function getPasskeyUsername(): string
    {
        return $this->email;
    }

    /** Repère opaque de l'invité pour l'interface : jamais un moyen d'authentification. */
    public function interfaceRef(): string
    {
        return substr(hash_hmac('sha256', 'carnet|'.$this->uuid, (string) config('app.key')), 0, 16);
    }

    /** Nom montré aux hôtes : prénom, complété par l'adresse masquée (plusieurs invités peuvent partager un prénom). */
    public function hostName(): string
    {
        return $this->first_name === null ? $this->maskedEmail() : "{$this->first_name} ({$this->maskedEmail()})";
    }

    /** Adresse masquée pour l'affichage (« l•••@exemple.ch »). */
    public function maskedEmail(): string
    {
        [$local, $domain] = array_pad(explode('@', $this->email, 2), 2, '');

        return mb_substr($local, 0, 1).'•••@'.$domain;
    }
}
