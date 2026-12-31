<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Bottle;
use App\Models\BottleArchiveEvent;
use App\Models\FieldProvenance;
use App\Models\Media;
use App\Models\Setting;
use App\Models\User;
use App\Support\BottlePhoto;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Sous-lot 1b-B : collection de Lionel (API d'administration). */
class CollectionAdminTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ReferenceDataSeeder::class);
        $this->admin = $this->makeAdmin();
        Storage::fake('local');
    }

    /** Requête d'invité : sans l'administrateur, avec le seul cookie de carte. */
    private function asGuest(string $cookie): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withCredentials()->withUnencryptedCookie(config('entretemps.card_cookie'), $cookie);
    }

    private function payload(array $over = []): array
    {
        return array_merge([
            'category' => 'whisky',
            'name' => 'Glen Fictif 12 ans',
            'brand' => 'Glen Fictif',
            'age_years' => 12,
            'abv' => 46,
            'volume_ml' => 700,
            'description' => 'Fruité et miellé.',
            'families' => ['fruite'],
            'tags' => ['miel', 'poire'],
            'axes' => ['intensite' => ['value' => 3, 'certainty' => 'estimated'], 'fume' => ['value' => 0, 'certainty' => 'sourced']],
            'type_details' => ['peat_level' => 'none', 'inconnu' => 'x'],
            'published' => true,
        ], $over);
    }

    private function create(array $over = []): Bottle
    {
        $id = $this->actingAs($this->admin)->postJson('/gestion/api/collection/bottles', $this->payload($over))
            ->assertCreated()->json('bottle.id');

        return Bottle::query()->where('uuid', $id)->firstOrFail();
    }

    public static function collectionRoutes(): array
    {
        return [
            ['GET', '/gestion/api/collection/bottles'],
            ['POST', '/gestion/api/collection/bottles'],
            ['GET', '/gestion/api/collection/meta'],
            ['GET', '/gestion/api/collection/settings'],
            ['PUT', '/gestion/api/collection/settings'],
            ['GET', '/gestion/api/collection/preview'],
            ['GET', '/gestion/api/collection/carte'],
            ['POST', '/gestion/api/collection/bulk'],
        ];
    }

    #[DataProvider('collectionRoutes')]
    public function test_collection_routes_require_admin(string $method, string $uri): void
    {
        $this->json($method, $uri)->assertUnauthorized();
    }

    #[DataProvider('collectionRoutes')]
    public function test_collection_routes_require_confirmed_totp(string $method, string $uri): void
    {
        $user = User::query()->create(['name' => 'X', 'email' => 'x@test.invalid', 'password' => self::ADMIN_PASSWORD]);
        $this->actingAs($user)->json($method, $uri)->assertForbidden();
    }

    public function test_card_session_does_not_open_the_collection_api(): void
    {
        [, $token] = $this->newLink();
        $cookie = $this->openCardSession($token);
        $this->asGuest($cookie)
            ->getJson('/gestion/api/collection/bottles')->assertUnauthorized();
    }

    public function test_manual_creation_stores_the_full_record(): void
    {
        $b = $this->create();
        $this->assertSame('available', $b->status);
        $this->assertNotNull($b->published_at);
        $this->assertSame(['peat_level' => 'none'], $b->type_details, 'clés inconnues ignorées');
        $this->assertSame(['fruite'], $b->aromaFamilies->pluck('key')->all());
        $this->assertEqualsCanonicalizing(['miel', 'poire'], $b->tags->pluck('label')->all());
        $axes = $b->axisValues()->with('axis')->get()->mapWithKeys(fn ($v) => [$v->axis->key => $v->value])->all();
        $this->assertEqualsCanonicalizing(['intensite' => 3, 'fume' => 0], $axes, 'absent (0) conservé, inconnu non créé');
        $this->assertSame(2, count($axes));
        $this->assertDatabaseHas('audit_log', ['action' => 'bottle.created', 'target_id' => $b->uuid]);

        // Visible tout de suite sur la carte.
        [, $token] = $this->newLink();
        $cookie = $this->openCardSession($token);
        $this->asGuest($cookie)->getJson('/api/card/bottles')
            ->assertJsonPath('bottles.0.name', 'Glen Fictif 12 ans');
    }

    public function test_validation_errors_are_in_french_and_values_are_bounded(): void
    {
        $this->actingAs($this->admin)->postJson('/gestion/api/collection/bottles', $this->payload([
            'name' => '', 'abv' => 120, 'axes' => ['intensite' => ['value' => 6]],
        ]))->assertUnprocessable()->assertJsonValidationErrors(['name', 'abv', 'axes.intensite.value']);
    }

    public function test_identical_reference_is_refused_unless_confirmed(): void
    {
        $this->create();
        $r = $this->actingAs($this->admin)->postJson('/gestion/api/collection/bottles', $this->payload(['name' => 'glen fictif 12 ANS']))
            ->assertStatus(409);
        $this->assertCount(1, $r->json('duplicates.same'));

        $this->actingAs($this->admin)->postJson('/gestion/api/collection/bottles', $this->payload(['confirm_duplicate' => true]))
            ->assertCreated();
        $this->assertSame(2, Bottle::query()->count());
    }

    public function test_different_vintage_or_edition_is_not_a_duplicate_but_is_reported(): void
    {
        $this->create();
        $this->actingAs($this->admin)->postJson('/gestion/api/collection/bottles', $this->payload(['edition' => 'Édition 2024']))
            ->assertCreated();
        $this->actingAs($this->admin)->postJson('/gestion/api/collection/duplicates', [
            'category' => 'whisky', 'name' => 'Glen Fictif 12 ans', 'brand' => 'Glen Fictif', 'age_years' => 12,
            'abv' => 46, 'volume_ml' => 700, 'vintage' => 2010,
        ])->assertOk()->assertJsonCount(0, 'same')->assertJsonCount(2, 'similar');
    }

    /** Décision 0091 : une saisie incomplète, sans contradiction, demande confirmation ; rien n'est fusionné. */
    public function test_an_incomplete_entry_that_may_be_the_same_bottle_needs_a_confirmation(): void
    {
        $this->create();
        $vague = $this->payload(['volume_ml' => null, 'abv' => null]);
        $r = $this->actingAs($this->admin)->postJson('/gestion/api/collection/bottles', $vague)->assertStatus(409)
            ->assertJsonCount(0, 'duplicates.same')->assertJsonCount(1, 'duplicates.possible');
        $this->assertSame(['la contenance', 'le degré'], $r->json('duplicates.possible.0.unsaid'));

        // Une seule valeur contraire suffit : c'est une autre bouteille.
        $this->actingAs($this->admin)->postJson('/gestion/api/collection/bottles', $this->payload(['volume_ml' => 500, 'abv' => null]))->assertCreated();
        $id = $this->actingAs($this->admin)->postJson('/gestion/api/collection/bottles', ['confirm_duplicate' => true] + $vague)->assertCreated()->json('bottle.id');
        // Modifier une fiche existante reste possible sans cette question.
        $this->actingAs($this->admin)->putJson("/gestion/api/collection/bottles/{$id}", ['description' => 'Autre'] + $vague)->assertOk();
    }

    public function test_editing_a_record_does_not_flag_itself_as_duplicate(): void
    {
        $b = $this->create();
        $this->actingAs($this->admin)->putJson("/gestion/api/collection/bottles/{$b->uuid}", $this->payload(['description' => 'Modifié']))
            ->assertOk()->assertJsonPath('bottle.form.description', 'Modifié');
    }

    public function test_changed_story_must_be_validated_again(): void
    {
        $b = $this->create(['story_text' => 'Une histoire fictive.', 'story_validated' => true]);
        $this->assertNotNull($b->story_validated_at);
        $this->actingAs($this->admin)->putJson("/gestion/api/collection/bottles/{$b->uuid}", $this->payload([
            'story_text' => 'Une autre histoire.', 'story_validated' => false,
        ]))->assertOk()->assertJsonPath('bottle.storyValidated', false)->assertJsonPath('bottle.card.story', null);
    }

    public function test_story_checkbox_left_ticked_does_not_validate_a_changed_story(): void
    {
        $b = $this->create(['story_title' => 'Titre fictif', 'story_text' => 'Une histoire fictive.', 'story_validated' => true]);
        $url = "/gestion/api/collection/bottles/{$b->uuid}";
        $base = ['story_title' => 'Titre fictif', 'story_text' => 'Une histoire fictive.'];

        // Modification sans rapport : la validation reste.
        $this->actingAs($this->admin)->putJson($url, $this->payload($base + ['description' => 'Autre', 'story_validated' => true]))
            ->assertOk()->assertJsonPath('bottle.storyValidated', true);
        // Texte modifié, case restée cochée : validation perdue.
        $this->actingAs($this->admin)->putJson($url, $this->payload(['story_title' => 'Titre fictif', 'story_text' => 'Texte modifié.', 'story_validated' => true]))
            ->assertOk()->assertJsonPath('bottle.storyValidated', false)->assertJsonPath('bottle.card.story', null);
        // Titre seul modifié : validation perdue aussi.
        $this->actingAs($this->admin)->putJson($url, $this->payload(['story_title' => 'Titre fictif', 'story_text' => 'Texte modifié.', 'story_validated' => true]))
            ->assertOk()->assertJsonPath('bottle.storyValidated', true);
        $this->actingAs($this->admin)->putJson($url, $this->payload(['story_title' => 'Nouveau titre', 'story_text' => 'Texte modifié.', 'story_validated' => true]))
            ->assertOk()->assertJsonPath('bottle.storyValidated', false);
        // Revalidation explicite après modification.
        $this->actingAs($this->admin)->putJson($url, $this->payload(['story_title' => 'Titre 3', 'story_text' => 'Texte 3.', 'story_validated' => true, 'story_revalidated' => true]))
            ->assertOk()->assertJsonPath('bottle.storyValidated', true);
    }

    public function test_editing_keeps_source_ids_provenance_and_external_rating_links(): void
    {
        $b = $this->create(['sources' => [
            ['type' => 'official', 'title' => 'Fiche officielle fictive', 'url' => 'https://exemple.invalid/a'],
            ['type' => 'specialist', 'title' => 'Guide fictif'],
        ]]);
        [$official, $guide] = $b->sources()->orderBy('id')->get()->all();
        $rating = $b->externalRatings()->create(['score' => 90, 'scale_max' => 100, 'reviewer' => 'Fictif', 'source_id' => $guide->id]);
        $prov = FieldProvenance::query()->create(['bottle_id' => $b->id, 'field' => 'abv', 'certainty' => 'sourced', 'confidence' => 'high']);
        $prov->sources()->attach($official->id);

        $this->actingAs($this->admin)->putJson("/gestion/api/collection/bottles/{$b->uuid}", $this->payload(['description' => 'Modifié', 'sources' => [
            ['id' => $official->id, 'type' => 'official', 'title' => 'Fiche officielle fictive (titre corrigé)', 'url' => 'https://exemple.invalid/a'],
            ['id' => $guide->id, 'type' => 'specialist', 'title' => 'Guide fictif'],
            ['type' => 'label', 'title' => 'Étiquette'],
        ]]))->assertOk()->assertJsonPath('bottle.form.sources.0.id', $official->id);

        $this->assertSame(3, $b->sources()->count());
        $this->assertSame('Fiche officielle fictive (titre corrigé)', $official->fresh()->title);
        $this->assertSame($guide->id, $rating->fresh()->source_id, 'lien avec l’avis externe conservé');
        $this->assertSame([$official->id], $prov->fresh()->sources()->pluck('sources.id')->all(), 'provenance conservée');

        // Une source retirée est la seule supprimée ; un id d'une autre bouteille ne la touche pas.
        $other = $this->create(['name' => 'Autre fictif', 'brand' => null, 'sources' => [['type' => 'official', 'title' => 'Source d’une autre bouteille']]]);
        $foreign = $other->sources()->first();
        $this->actingAs($this->admin)->putJson("/gestion/api/collection/bottles/{$b->uuid}", $this->payload(['sources' => [
            ['id' => $official->id, 'type' => 'official', 'title' => 'Fiche officielle fictive (titre corrigé)'],
            ['id' => $foreign->id, 'type' => 'official', 'title' => 'Tentative'],
        ]]))->assertOk();
        $this->assertNull($guide->fresh());
        $this->assertNull($rating->fresh()->source_id);
        $this->assertNotNull($official->fresh());
        $this->assertSame('Source d’une autre bouteille', $foreign->fresh()->title);
        $this->assertSame($other->id, $foreign->fresh()->bottle_id);
    }

    public function test_editing_unrelated_fields_keeps_axis_certainty(): void
    {
        $b = $this->create(['axes' => [
            'intensite' => ['value' => 3, 'certainty' => 'sourced'],
            'fume' => ['value' => 1, 'certainty' => 'verified_by_owner'],
        ]]);
        $url = "/gestion/api/collection/bottles/{$b->uuid}";
        // Formulaire renvoyé avec certitude omise et un autre champ modifié.
        $this->actingAs($this->admin)->putJson($url, $this->payload(['description' => 'Autre', 'axes' => [
            'intensite' => ['value' => 3], 'fume' => ['value' => 1],
        ]]))->assertOk()
            ->assertJsonPath('bottle.form.axes.intensite.certainty', 'sourced')
            ->assertJsonPath('bottle.form.axes.fume.certainty', 'verified_by_owner');
        // Requête sans axes : rien n'est touché.
        $payload = $this->payload(['description' => 'Encore']);
        unset($payload['axes']);
        $this->actingAs($this->admin)->putJson($url, $payload)->assertOk()->assertJsonPath('bottle.form.axes.fume.value', 1);
        // Axe vidé explicitement : retiré, les autres restent.
        $this->actingAs($this->admin)->putJson($url, $this->payload(['axes' => ['fume' => ['value' => null]]]))->assertOk()
            ->assertJsonPath('bottle.form.axes.intensite.certainty', 'sourced')
            ->assertJsonMissingPath('bottle.form.axes.fume');
    }

    public function test_archive_removes_from_card_immediately_and_undo_restores(): void
    {
        $b = $this->create();
        [, $token] = $this->newLink();
        $cookie = $this->openCardSession($token);
        $card = fn () => $this->asGuest($cookie)->getJson('/api/card/bottles');
        $card()->assertJsonCount(1, 'bottles');

        $this->actingAs($this->admin)->postJson("/gestion/api/collection/bottles/{$b->uuid}/archive")
            ->assertOk()->assertJsonPath('bottle.status', 'finished');
        $card()->assertJsonCount(0, 'bottles');

        $this->actingAs($this->admin)->postJson("/gestion/api/collection/bottles/{$b->uuid}/restore", ['undo' => true])
            ->assertOk()->assertJsonPath('bottle.status', 'available');
        $card()->assertJsonCount(1, 'bottles');

        $this->assertSame(['archived', 'undone'], BottleArchiveEvent::query()->orderBy('id')->pluck('action')->all());
        $this->assertDatabaseHas('audit_log', ['action' => 'bottle.archive_undone']);
    }

    public function test_lists_are_split_by_status(): void
    {
        $a = $this->create();
        $this->create(['name' => 'Autre fictif', 'brand' => null]);
        $this->actingAs($this->admin)->postJson("/gestion/api/collection/bottles/{$a->uuid}/archive");

        $this->actingAs($this->admin)->getJson('/gestion/api/collection/bottles')
            ->assertJsonCount(1, 'bottles')->assertJsonPath('counts', ['available' => 1, 'finished' => 1]);
        $this->actingAs($this->admin)->getJson('/gestion/api/collection/bottles?status=finished')
            ->assertJsonPath('bottles.0.id', $a->uuid);
    }

    public function test_hard_delete_requires_recent_confirmation_and_exact_name(): void
    {
        $b = $this->create();
        $b->ownerRatings()->create(['rated_on' => '2026-12-01', 'score_100' => 90]);

        $this->actingAs($this->admin)->deleteJson("/gestion/api/collection/bottles/{$b->uuid}", ['confirm_name' => $b->name])
            ->assertStatus(423); // confirmation récente (mot de passe + TOTP) exigée

        $this->actingAs($this->admin)->withSession(['auth.password_confirmed_at' => time()])
            ->getJson("/gestion/api/collection/bottles/{$b->uuid}/deletion-impact")->assertJsonPath('impact.ratings', 1);

        $this->actingAs($this->admin)->withSession(['auth.password_confirmed_at' => time()])
            ->deleteJson("/gestion/api/collection/bottles/{$b->uuid}", ['confirm_name' => 'autre'])->assertUnprocessable();

        $this->actingAs($this->admin)->withSession(['auth.password_confirmed_at' => time()])
            ->deleteJson("/gestion/api/collection/bottles/{$b->uuid}", ['confirm_name' => $b->name])->assertOk();

        $this->assertDatabaseMissing('bottles', ['uuid' => $b->uuid]);
        $this->assertDatabaseCount('owner_ratings', 0);
        // L'historique survit : uuid et nom conservés.
        $this->assertDatabaseHas('bottle_archive_events', ['bottle_uuid' => $b->uuid, 'action' => 'deleted', 'bottle_id' => null]);
        $this->assertDatabaseHas('audit_log', ['action' => 'bottle.deleted', 'target_id' => $b->uuid]);
    }

    public function test_photo_upload_keeps_original_private_and_strips_metadata(): void
    {
        $b = $this->create();
        $file = UploadedFile::fake()->image('bouteille.jpg', 900, 1600);

        $r = $this->actingAs($this->admin)->post("/gestion/api/collection/bottles/{$b->uuid}/photo", ['photo' => $file], ['Accept' => 'application/json'])
            ->assertOk();
        $photos = collect($r->json('bottle.photos'));
        $this->assertSame(['original', 'harmonized', 'harmonized', 'harmonized'], $photos->pluck('kind')->all());
        $this->assertFalse($photos->firstWhere('kind', 'original')['guestVisible']);
        $master = Media::query()->where('kind', 'harmonized')->where('variant', 'master')->firstOrFail();
        $this->assertSame([1600, 2000], [$master->width, $master->height], 'cadrage 4:5');
        $this->assertSame('none', Media::query()->where('kind', 'harmonized')->value('processing_method'));

        foreach (Media::all() as $m) {
            $bytes = Storage::disk('local')->get($m->path);
            $this->assertStringStartsWith('RIFF', $bytes, 'ré-encodé en WebP');
            $this->assertStringNotContainsString('Exif', $bytes);
            $this->assertStringNotContainsString('GPS', $bytes);
        }

        // La carte ne voit que l'image publiable, jamais l'original.
        [, $token] = $this->newLink();
        $cookie = $this->openCardSession($token);
        $original = Media::query()->where('kind', 'original')->firstOrFail();
        $thumb = Media::query()->where('kind', 'harmonized')->where('variant', 'thumb')->firstOrFail();
        $this->asGuest($cookie)->get("/media/{$original->uuid}")->assertNotFound();
        $this->asGuest($cookie)->get("/media/{$thumb->uuid}")->assertOk();
    }

    public function test_photo_with_gps_exif_loses_it(): void
    {
        $b = $this->create();
        $path = base_path('tests/fixtures/gps-fictif.jpg');
        if (! is_file($path)) {
            $this->markTestSkipped('Fixture GPS absente.');
        }
        $this->assertArrayHasKey('GPSLatitude', (array) exif_read_data($path), 'la fixture fictive porte bien des coordonnées');
        $this->actingAs($this->admin)->post("/gestion/api/collection/bottles/{$b->uuid}/photo", [
            'photo' => new UploadedFile($path, 'gps.jpg', 'image/jpeg', null, true),
        ], ['Accept' => 'application/json'])->assertOk();
        foreach (Media::all() as $m) {
            $bytes = Storage::disk('local')->get($m->path);
            $this->assertStringStartsWith('RIFF', $bytes);
            $this->assertStringNotContainsString('Exif', $bytes);
            $this->assertStringNotContainsString('FictifCam', $bytes);
        }
        // Orientation EXIF appliquée (300 × 500 tourné d'un quart de tour).
        $original = Media::query()->where('kind', 'original')->firstOrFail();
        $this->assertSame([500, 300], [$original->width, $original->height]);
    }

    public function test_replacing_photo_removes_previous_files(): void
    {
        $b = $this->create();
        $send = fn () => $this->actingAs($this->admin)->post("/gestion/api/collection/bottles/{$b->uuid}/photo", [
            'photo' => UploadedFile::fake()->image('b.png', 400, 600),
        ], ['Accept' => 'application/json'])->assertOk();
        $send();
        $old = Media::query()->pluck('path')->all();
        $send();
        $this->assertSame(4, Media::query()->count());
        foreach ($old as $p) {
            Storage::disk('local')->assertMissing($p);
        }
    }

    /** Recette 22.12 : un remplacement en échec laisse la fiche publiée et son ancienne photo intactes. */
    public function test_failed_replacement_keeps_published_bottle_and_previous_photo(): void
    {
        $b = $this->create();
        $url = "/gestion/api/collection/bottles/{$b->uuid}/photo";
        $this->actingAs($this->admin)->post($url, ['photo' => UploadedFile::fake()->image('b.png', 400, 600)], ['Accept' => 'application/json'])->assertOk();
        $b->forceFill(['published_at' => now()])->save();
        $before = Media::query()->orderBy('id')->pluck('path', 'id')->all();

        $this->actingAs($this->admin)->post($url, [
            'photo' => UploadedFile::fake()->createWithContent('photo.jpg', 'pas une image'),
        ], ['Accept' => 'application/json'])->assertUnprocessable();

        $this->assertSame($before, Media::query()->orderBy('id')->pluck('path', 'id')->all());
        foreach ($before as $path) {
            Storage::disk('local')->assertExists($path);
        }
        $this->assertNotNull($b->refresh()->published_at);
    }

    /** Décision 0015 : un visuel détouré garde son fond transparent dans toutes les variantes. */
    public function test_transparent_png_keeps_alpha_in_every_variant(): void
    {
        $b = $this->create();
        $img = imagecreatetruecolor(400, 600);
        imagealphablending($img, false);
        imagesavealpha($img, true);
        imagefill($img, 0, 0, imagecolorallocatealpha($img, 0, 0, 0, 127));
        imagefilledrectangle($img, 150, 50, 250, 550, imagecolorallocatealpha($img, 180, 110, 40, 0));
        $path = tempnam(sys_get_temp_dir(), 'alpha').'.png';
        imagepng($img, $path);

        $this->actingAs($this->admin)->post("/gestion/api/collection/bottles/{$b->uuid}/photo", [
            'photo' => new UploadedFile($path, 'detoure.png', 'image/png', null, true),
        ], ['Accept' => 'application/json'])->assertOk();

        $media = Media::query()->where('bottle_id', $b->id)->get();
        $this->assertCount(4, $media);
        foreach ($media as $m) {
            $this->assertTrue($m->has_alpha, "{$m->kind}/{$m->variant} sans transparence");
            $out = imagecreatefromstring(Storage::disk('local')->get($m->path));
            $this->assertSame(127, (imagecolorat($out, 0, 0) >> 24) & 0x7F, 'coin non transparent');
            $this->assertSame(0, (imagecolorat($out, intdiv(imagesx($out), 2), intdiv(imagesy($out), 2)) >> 24) & 0x7F, 'bouteille altérée');
        }
        @unlink($path);
    }

    /** Même cadrage pour l'import ETIF (fill 1.0) : la transparence d'un visuel détouré est conservée. */
    public function test_import_framing_keeps_transparency(): void
    {
        $img = imagecreatetruecolor(300, 300);
        imagealphablending($img, false);
        imagesavealpha($img, true);
        imagefill($img, 0, 0, imagecolorallocatealpha($img, 0, 0, 0, 127));
        imagefilledrectangle($img, 120, 20, 180, 280, imagecolorallocatealpha($img, 200, 120, 50, 0));
        $framed = BottlePhoto::frame($img, 400, 500, 1.0);
        $this->assertTrue(BottlePhoto::hasTransparency($framed));
        $decoded = imagecreatefromstring(BottlePhoto::webp($framed, 86));
        $this->assertSame(127, (imagecolorat($decoded, 0, 0) >> 24) & 0x7F);
        // Marges transparentes retirées : la bouteille occupe toute la hauteur du cadre, sans être coupée.
        $this->assertSame(0, (imagecolorat($framed, 200, 3) >> 24) & 0x7F);
        $this->assertSame(0, (imagecolorat($framed, 200, 496) >> 24) & 0x7F);
    }

    public function test_opaque_photo_keeps_anthracite_background(): void
    {
        $b = $this->create();
        $this->actingAs($this->admin)->post("/gestion/api/collection/bottles/{$b->uuid}/photo", [
            'photo' => UploadedFile::fake()->image('b.jpg', 400, 400),
        ], ['Accept' => 'application/json'])->assertOk();
        $this->assertFalse(Media::query()->where('bottle_id', $b->id)->get()->contains('has_alpha', true));
    }

    public function test_non_image_upload_is_refused(): void
    {
        $b = $this->create();
        $this->actingAs($this->admin)->post("/gestion/api/collection/bottles/{$b->uuid}/photo", [
            'photo' => UploadedFile::fake()->createWithContent('photo.jpg', '<?php echo 1;'),
        ], ['Accept' => 'application/json'])->assertUnprocessable();
        $this->assertSame(0, Media::query()->count());
    }

    public function test_ratings_quick_or_detailed_with_value_for_money(): void
    {
        $b = $this->create();
        $url = "/gestion/api/collection/bottles/{$b->uuid}/ratings";
        $this->actingAs($this->admin)->postJson($url, ['rated_on' => '2026-12-01'])->assertUnprocessable();
        $this->actingAs($this->admin)->postJson($url, ['rated_on' => '2026-12-01', 'score_100' => 88, 'value_for_money_10' => 7])->assertOk();
        $r = $this->actingAs($this->admin)->postJson($url, [
            'rated_on' => '2026-12-10',
            'detail_20' => ['nose' => 18, 'palate' => 17.5, 'finish' => 17.5, 'balance' => 19, 'pleasure' => 20],
            'comment' => 'Superbe.',
        ])->assertOk();
        $this->assertSame(92, $r->json('bottle.private.ratings.0.score100'), 'somme du détail');
        $this->assertSame(7, $r->json('bottle.private.ratings.1.valueForMoney10'));
        $this->assertSame(17.5, $r->json('bottle.private.ratings.0.detail20.palate'));
        $this->actingAs($this->admin)->postJson($url, ['rated_on' => '2026-12-11', 'detail_20' => ['nose' => 21]])->assertUnprocessable();
        $this->actingAs($this->admin)->postJson($url, ['rated_on' => '2026-12-11', 'detail_20' => [
            'nose' => 17.3, 'palate' => 17, 'finish' => 17, 'balance' => 17, 'pleasure' => 17,
        ]])->assertUnprocessable();
        $this->actingAs($this->admin)->postJson($url, ['rated_on' => now()->addDay()->toDateString(), 'score_100' => 80])->assertUnprocessable();
    }

    public function test_child_records_cannot_be_reached_through_another_bottle(): void
    {
        $a = $this->create();
        $b = $this->create(['name' => 'Autre fictif', 'brand' => null]);
        $rating = $a->ownerRatings()->create(['rated_on' => '2026-12-01', 'score_100' => 90]);
        $this->actingAs($this->admin)->deleteJson("/gestion/api/collection/bottles/{$b->uuid}/ratings/{$rating->id}")->assertNotFound();
        $this->assertDatabaseHas('owner_ratings', ['id' => $rating->id]);
    }

    public function test_owner_note_and_acquisitions_are_private(): void
    {
        $b = $this->create();
        $this->actingAs($this->admin)->putJson("/gestion/api/collection/bottles/{$b->uuid}/owner-note", [
            'favorite' => true, 'repurchase_intent' => 'yes', 'notes' => 'CANARI-NOTE-1B', 'market_price_chf' => 987.65,
        ])->assertOk()->assertJsonPath('bottle.private.favorite', true)->assertJsonPath('bottle.private.marketPriceChf', 987.65);
        $this->actingAs($this->admin)->putJson("/gestion/api/collection/bottles/{$b->uuid}/owner-note", ['market_price_chf' => 1.234])->assertUnprocessable();
        $this->actingAs($this->admin)->postJson("/gestion/api/collection/bottles/{$b->uuid}/acquisitions", [
            'price_chf' => 123.45, 'acquired_on' => '2026-11-01', 'supplier' => 'CANARI-FOURNISSEUR-1B', 'comment' => 'CANARI-ACHAT-1B',
        ])->assertOk()->assertJsonPath('bottle.private.acquisitions.0.priceChf', 123.45);
        $b->ownerRatings()->create(['rated_on' => '2026-12-01', 'score_100' => 91, 'comment' => 'CANARI-COMMENTAIRE-1B', 'value_for_money' => 9]);

        [, $token] = $this->newLink();
        $cookie = $this->openCardSession($token);
        $body = $this->asGuest($cookie)->getJson('/api/card/bottles')->assertOk()->getContent();
        foreach (['CANARI-NOTE-1B', 'CANARI-FOURNISSEUR-1B', 'CANARI-ACHAT-1B', 'CANARI-COMMENTAIRE-1B', '123.45', '987.65', 'marketPrice', 'favorite', 'repurchase', 'valueForMoney', '"owner"', '"hosts"'] as $needle) {
            $this->assertStringNotContainsString($needle, $body);
        }
    }

    public function test_visibility_settings_are_independent_and_immediate(): void
    {
        $b = $this->create();
        $b->ownerRatings()->create(['rated_on' => '2026-12-01', 'score_100' => 91, 'comment' => 'Mon avis fictif.']);
        [, $token] = $this->newLink();
        $cookie = $this->openCardSession($token);
        $card = fn () => $this->asGuest($cookie)->getJson('/api/card/bottles');

        $this->actingAs($this->admin)->getJson('/gestion/api/collection/settings')
            ->assertExactJson(['settings' => ['show_owner_scores' => false, 'show_owner_comments' => false]]);

        $this->actingAs($this->admin)->putJson('/gestion/api/collection/settings', ['show_owner_scores' => true])->assertOk();
        $card()->assertJsonPath('bottles.0.hosts', [['key' => 'h1', 'name' => 'ton hôte', 'score' => 91, 'comment' => null, 'favorite' => null]]);

        $this->actingAs($this->admin)->putJson('/gestion/api/collection/settings', ['show_owner_scores' => false, 'show_owner_comments' => true]);
        $card()->assertJsonPath('bottles.0.hosts', [['key' => 'h1', 'name' => 'ton hôte', 'score' => null, 'comment' => 'Mon avis fictif.', 'favorite' => null]]);
        $this->assertFalse(Setting::bool('show_owner_scores'));
        $this->assertSame(3, AuditLog::query()->where('action', 'setting.updated')->count());
    }

    public function test_preview_matches_the_guest_projection(): void
    {
        $b = $this->create();
        $b->acquisitions()->create(['price_chf' => 99, 'supplier' => 'CANARI-APERCU']);
        $body = $this->actingAs($this->admin)->getJson('/gestion/api/collection/preview')->assertOk()
            ->assertJsonPath('bottles.0.id', $b->uuid)->getContent();
        $this->assertStringNotContainsString('CANARI-APERCU', $body);
        $this->assertStringNotContainsString('"form"', $body);
    }

    public function test_bulk_category_and_status(): void
    {
        $a = $this->create();
        $b = $this->create(['name' => 'Autre fictif', 'brand' => null]);
        $this->actingAs($this->admin)->postJson('/gestion/api/collection/bulk', [
            'ids' => [$a->uuid, $b->uuid], 'action' => 'category', 'category' => 'rhum',
        ])->assertOk()->assertJsonPath('changed', 2);
        $this->assertNull($a->refresh()->type_details, 'champs de l’ancien type retirés');
        $this->assertSame('rhum', $a->category->slug);

        $this->actingAs($this->admin)->postJson('/gestion/api/collection/bulk', [
            'ids' => [$a->uuid, $b->uuid], 'action' => 'status', 'status' => 'finished',
        ])->assertJsonPath('changed', 2);
        $this->assertSame(2, Bottle::query()->where('status', 'finished')->whereNotNull('archived_at')->count());
        $this->assertSame(2, BottleArchiveEvent::query()->where('action', 'archived')->count());
    }

    public function test_categories_tags_and_synonyms(): void
    {
        $b = $this->create();
        $this->actingAs($this->admin)->postJson('/gestion/api/collection/categories', ['label' => 'Islay', 'parent' => 'whisky'])
            ->assertCreated();
        $this->actingAs($this->admin)->putJson("/gestion/api/collection/bottles/{$b->uuid}", $this->payload(['subcategory' => 'whisky-islay']))
            ->assertOk()->assertJsonPath('bottle.card.subcategory', 'Islay');
        // Une sous-catégorie d'une autre catégorie est ignorée.
        $this->actingAs($this->admin)->putJson("/gestion/api/collection/bottles/{$b->uuid}", $this->payload(['category' => 'rhum', 'subcategory' => 'whisky-islay']))
            ->assertOk()->assertJsonPath('bottle.card.subcategory', null);
        $this->actingAs($this->admin)->putJson("/gestion/api/collection/bottles/{$b->uuid}", $this->payload(['subcategory' => 'whisky-islay']));

        $this->actingAs($this->admin)->deleteJson('/gestion/api/collection/categories/whisky-islay')->assertUnprocessable();
        $this->actingAs($this->admin)->putJson('/gestion/api/collection/categories/whisky', ['label' => 'Whiskies'])->assertOk();
        $this->assertDatabaseHas('categories', ['slug' => 'whisky', 'name' => 'Whiskies']);

        $tag = $b->tags()->where('label', 'miel')->firstOrFail();
        $this->actingAs($this->admin)->putJson("/gestion/api/collection/tags/{$tag->id}", ['family' => 'fruite'])->assertOk();
        $meta = $this->actingAs($this->admin)->postJson("/gestion/api/collection/tags/{$tag->id}/synonyms", ['term' => 'mielleux'])
            ->assertCreated()->json('tags');
        $this->assertSame('mielleux', collect($meta)->firstWhere('label', 'miel')['synonyms'][0]['term']);
        $this->actingAs($this->admin)->postJson("/gestion/api/collection/tags/{$tag->id}/synonyms", ['term' => 'Miel'])->assertUnprocessable();
        $this->assertSame('synonym', collect($meta)->firstWhere('label', 'miel')['synonyms'][0]['kind']);

        // Lot 6d : une association aromatique se crée ou se requalifie, sans devenir un synonyme de recherche.
        $meta = $this->actingAs($this->admin)->postJson("/gestion/api/collection/tags/{$tag->id}/synonyms", ['term' => 'gourmand', 'kind' => 'association'])
            ->assertCreated()->json('tags');
        $assoc = collect(collect($meta)->firstWhere('label', 'miel')['synonyms'])->firstWhere('term', 'gourmand');
        $this->assertSame('association', $assoc['kind']);
        $this->actingAs($this->admin)->putJson("/gestion/api/collection/synonyms/{$assoc['id']}", ['kind' => 'synonym'])->assertOk();
        $this->assertDatabaseHas('tag_synonyms', ['id' => $assoc['id'], 'kind' => 'synonym']);
        $this->actingAs($this->admin)->putJson("/gestion/api/collection/synonyms/{$assoc['id']}", ['kind' => 'autre'])->assertUnprocessable();
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->putJson("/gestion/api/collection/synonyms/{$assoc['id']}", ['kind' => 'association'])->assertUnauthorized();
    }
}
