<?php

namespace Database\Seeders;

use App\Models\Acquisition;
use App\Models\Bottle;
use App\Models\FieldProvenance;
use App\Models\OwnerBottleNote;
use App\Models\OwnerRating;
use App\Models\Source;
use App\Models\User;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * Données des tests de bout en bout : démonstration + administrateur de test
 * au secret TOTP connu + valeurs « canari » privées qui ne doivent JAMAIS
 * apparaître côté invités. Réservé aux environnements local, testing et e2e.
 */
class E2eSeeder extends Seeder
{
    public const ADMIN_EMAIL = 'admin@e2e.invalid';

    public const ADMIN_PASSWORD = 'e2e-mot-de-passe-123';

    /** Secret TOTP base32 public, utilisé uniquement par les tests. */
    public const ADMIN_TOTP_SECRET = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';

    public const CANARY_PRICE = '987654.32';

    public const CANARY_COMMENT = 'CANARI-PRIVE-7f3a9c';

    public const CANARY_SUPPLIER = 'CANARI-FOURNISSEUR-51be';

    public function run(): void
    {
        if (! app()->environment('local', 'testing', 'e2e')) {
            throw new RuntimeException('E2eSeeder réservé aux environnements local, testing et e2e.');
        }

        $this->call(DemoSeeder::class);

        User::query()->create([
            'name' => 'Administrateur E2E',
            'email' => self::ADMIN_EMAIL,
            'password' => self::ADMIN_PASSWORD,
        ])->forceFill([
            'two_factor_secret' => encrypt(self::ADMIN_TOTP_SECRET),
            'two_factor_recovery_codes' => encrypt(json_encode(['e2e-secours-0001', 'e2e-secours-0002'])),
            'two_factor_confirmed_at' => now(),
        ])->save();

        $bottle = Bottle::query()->orderBy('id')->firstOrFail();
        Acquisition::query()->create([
            'bottle_id' => $bottle->id, 'price_chf' => self::CANARY_PRICE,
            'supplier' => self::CANARY_SUPPLIER, 'comment' => self::CANARY_COMMENT, 'is_demo' => true,
        ]);
        OwnerRating::query()->create([
            'bottle_id' => $bottle->id, 'rated_on' => now()->toDateString(),
            'score_100' => 77, 'comment' => self::CANARY_COMMENT, 'is_demo' => true,
        ]);

        // Champs privés du modèle de fiche 1b : jamais visibles des invités.
        OwnerBottleNote::query()->create([
            'bottle_id' => $bottle->id, 'favorite' => true, 'repurchase_intent' => 'yes',
            'notes' => self::CANARY_COMMENT, 'is_demo' => true,
        ]);
        $source = Source::query()->create([
            'bottle_id' => $bottle->id, 'type' => 'merchant', 'title' => 'Source de test',
            'url' => 'javascript:alert(1)', 'excerpt' => self::CANARY_COMMENT,
            'notes' => self::CANARY_SUPPLIER, 'is_demo' => true,
        ]);
        FieldProvenance::query()->create([
            'bottle_id' => $bottle->id, 'field' => 'purchase.price', 'certainty' => 'verified_by_owner',
            'note' => self::CANARY_COMMENT,
        ])->sources()->attach($source->id);
        // Caractéristique inconnue de la catégorie : ignorée par CategoryFields.
        $bottle->update(['type_details' => [...$bottle->type_details, 'secret_key' => self::CANARY_COMMENT]]);
    }
}
