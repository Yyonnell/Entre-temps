<?php

namespace Tests\Support;

use CBOR\ByteStringObject;
use CBOR\MapItem;
use CBOR\MapObject;
use CBOR\NegativeIntegerObject;
use CBOR\TextStringObject;
use CBOR\UnsignedIntegerObject;
use OpenSSLAsymmetricKey;

/**
 * Authentificateur WebAuthn logiciel pour les tests (ES256, attestation « none »).
 * Produit les mêmes structures qu'un téléphone ou un ordinateur : les contrôles
 * du serveur (défi, origine, domaine, vérification de l'utilisateur, signature,
 * compteur) sont donc réellement exercés. Aucune donnée biométrique n'existe ici
 * non plus : seule une clé publique est transmise.
 */
class SoftAuthenticator
{
    private OpenSSLAsymmetricKey $key;

    public readonly string $credentialId;

    private ?string $userHandle = null;

    private int $counter = 0;

    /** Domaine auquel la clé est liée lors de l'inscription (le navigateur ne l'utilise que là). */
    private ?string $scopeRpId = null;

    public function __construct(
        public string $origin,
        public string $rpId,
    ) {
        $this->key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        $this->credentialId = random_bytes(32);
    }

    public static function b64url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    public static function unb64url(string $value): string
    {
        return base64_decode(strtr($value, '-_', '+/'));
    }

    /**
     * Réponse à `navigator.credentials.create()`.
     *
     * @param  array<string, mixed>  $options  options JSON reçues du serveur
     * @return array<string, mixed>
     */
    public function create(array $options, bool $userVerified = true, ?string $origin = null): array
    {
        $this->userHandle = self::unb64url($options['user']['id']);
        $rpId = $options['rp']['id'] ?? $this->rpId;
        $this->scopeRpId = $rpId;

        $details = openssl_pkey_get_details($this->key)['ec'];
        $cose = MapObject::create([
            MapItem::create(UnsignedIntegerObject::create(1), UnsignedIntegerObject::create(2)),   // kty : EC2
            MapItem::create(UnsignedIntegerObject::create(3), NegativeIntegerObject::create(-7)),  // alg : ES256
            MapItem::create(NegativeIntegerObject::create(-1), UnsignedIntegerObject::create(1)), // crv : P-256
            MapItem::create(NegativeIntegerObject::create(-2), ByteStringObject::create(str_pad($details['x'], 32, "\0", STR_PAD_LEFT))),
            MapItem::create(NegativeIntegerObject::create(-3), ByteStringObject::create(str_pad($details['y'], 32, "\0", STR_PAD_LEFT))),
        ]);

        $flags = 0x01 | 0x40 | ($userVerified ? 0x04 : 0);
        $authData = hash('sha256', $rpId, true)
            .chr($flags)
            .pack('N', $this->counter)
            .str_repeat("\0", 16)
            .pack('n', strlen($this->credentialId)).$this->credentialId
            .(string) $cose;

        $attestation = MapObject::create([
            MapItem::create(TextStringObject::create('fmt'), TextStringObject::create('none')),
            MapItem::create(TextStringObject::create('attStmt'), MapObject::create()),
            MapItem::create(TextStringObject::create('authData'), ByteStringObject::create($authData)),
        ]);

        $clientData = json_encode([
            'type' => 'webauthn.create',
            'challenge' => $options['challenge'],
            'origin' => $origin ?? $this->origin,
            'crossOrigin' => false,
        ], JSON_UNESCAPED_SLASHES);

        return [
            'id' => self::b64url($this->credentialId),
            'rawId' => self::b64url($this->credentialId),
            'type' => 'public-key',
            'clientExtensionResults' => [],
            'response' => [
                'clientDataJSON' => self::b64url($clientData),
                'attestationObject' => self::b64url((string) $attestation),
                'transports' => ['internal'],
            ],
        ];
    }

    /**
     * Réponse à `navigator.credentials.get()`.
     *
     * @param  array<string, mixed>  $options  options JSON reçues du serveur
     * @return array<string, mixed>
     */
    public function get(array $options, bool $userVerified = true, ?string $origin = null, ?string $rpId = null): array
    {
        $this->counter++;
        $flags = 0x01 | ($userVerified ? 0x04 : 0);
        $authData = hash('sha256', $rpId ?? $this->scopeRpId ?? $this->rpId, true).chr($flags).pack('N', $this->counter);

        $clientData = json_encode([
            'type' => 'webauthn.get',
            'challenge' => $options['challenge'],
            'origin' => $origin ?? $this->origin,
            'crossOrigin' => false,
        ], JSON_UNESCAPED_SLASHES);

        openssl_sign($authData.hash('sha256', $clientData, true), $signature, $this->key, OPENSSL_ALGO_SHA256);

        return [
            'id' => self::b64url($this->credentialId),
            'rawId' => self::b64url($this->credentialId),
            'type' => 'public-key',
            'clientExtensionResults' => [],
            'response' => [
                'clientDataJSON' => self::b64url($clientData),
                'authenticatorData' => self::b64url($authData),
                'signature' => self::b64url($signature),
                'userHandle' => $this->userHandle !== null ? self::b64url($this->userHandle) : null,
            ],
        ];
    }
}
