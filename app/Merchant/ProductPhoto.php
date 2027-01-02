<?php

namespace App\Merchant;

use App\Ai\Label\BottleReading;
use App\Ai\Label\EditionSection;
use App\Ai\VisualProposal;
use App\Models\Bottle;
use App\Models\Media;
use App\Support\BottlePhoto;
use App\Support\DuplicateFinder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Photo de la bouteille publiée par le producteur ou une source lue (décision 0105), proposée quand le détourage de la photo de
 * l'hôte n'aboutit pas. Jamais une autre édition, jamais une image fabriquée. Elle ne remplace seule la photo que si tous les
 * repères concordent ET que son usage est explicitement permis ; sinon l'hôte confirme les deux. Les originaux restent.
 */
final class ProductPhoto
{
    public const ENGINE = 'photo_source';

    private const HOURS = 24;

    /** Repères que la page doit écrire pour que la photo soit sûre. */
    private const MARKS = ['abv' => 'degré', 'volume_ml' => 'contenance', 'age_years' => 'âge', 'vintage' => 'millésime', 'bottled_year' => 'année d’embouteillage', 'edition' => 'édition', 'batch' => 'lot'];

    /** Autres repères envoyés à la recherche : changés depuis, ils désignent une autre bouteille. */
    private const EXTRA = ['bottler' => '', 'expression' => '', 'age_statement' => '', 'cask' => ''];

    public function __construct(private PublicFetch $fetch) {}

    /**
     * Photos proposables des pages déjà lues, la plus sûre d'abord. Aucune requête n'est faite ici.
     *
     * @param  array<string, scalar>  $known
     * @param  list<array{url: string, site: string, text: string, photo?: ?array{url: string, name: string, license: ?string}}>  $pages
     * @return list<array<string, mixed>>
     */
    public static function offers(string $name, array $known, array $pages): array
    {
        $out = [];
        foreach ($pages as $p) {
            $photo = $p['photo'] ?? null;
            $unsure = $photo === null ? null : self::doubts($name, $known, $photo['name'], $p['text']);
            if ($unsure === null) {
                continue;
            }
            $preview = MerchantImage::token($photo['url']);
            if ($preview === null) {
                continue;
            }
            $rights = self::allowed($photo['license'], $p['site']);
            $token = Str::random(40);
            $sure = $unsure === [] && $rights !== null;
            // La page et les repères comparés suivent le jeton : la fiche enregistrée est jugée de nouveau avant toute copie.
            Cache::put('photo-source:'.$token, ['image' => $photo['url'], 'page' => $p['url'], 'site' => $p['site'], 'license' => $photo['license'], 'rights' => $rights, 'name' => $name, 'known' => array_intersect_key($known, self::MARKS + self::EXTRA), 'product' => $photo['name'], 'text' => $p['text']], now()->addHours(self::HOURS));
            $out[] = ['token' => $token, 'preview' => $preview, 'site' => $p['site'], 'page' => $p['url'], 'name' => $photo['name'], 'unsure' => $unsure, 'rights' => $rights, 'sure' => $sure];
        }
        usort($out, fn (array $a, array $b) => [! $a['sure'], count($a['unsure'])] <=> [! $b['sure'], count($b['unsure'])]);

        return array_slice($out, 0, 3);
    }

    /**
     * Repères d'édition que la page n'écrit pas, ou que la fiche ne connaît pas ; null : une autre bouteille.
     *
     * @param  array<string, scalar|null>  $known
     * @return ?list<string>
     */
    private static function doubts(string $name, array $known, string $product, string $text): ?array
    {
        $abv = is_numeric($known['abv'] ?? null) ? (float) $known['abv'] : null;
        $degree = EditionSection::degrees($text)[0] ?? null;
        $both = $abv !== null && $degree !== null;
        // Le produit photographié doit porter le nom, sans mot étranger : une édition ressemblante n'est pas proposée.
        if (! EditionSection::same($name, $product, $both ? $abv : null, $both ? $degree : null)) {
            return null;
        }
        $unsure = $both ? [] : ['degré'];
        foreach (self::MARKS as $key => $label) {
            $value = trim((string) ($known[$key] ?? ''));
            if ($key !== 'abv' && ($value === '' ? $key === 'volume_ml' : ! BottleReading::written($key, $value, $product.' '.$text))) {
                $unsure[] = $label;
            }
        }

        return $unsure;
    }

    /**
     * Un repère qui a servi à la comparaison et qui a changé depuis : la photo est celle d'une autre bouteille.
     *
     * @param  array<string, scalar>  $before
     */
    private static function changed(Bottle $bottle, array $before): bool
    {
        foreach ($before as $key => $value) {
            $now = $bottle->getAttribute($key);
            if (is_numeric($value) ? ! is_numeric($now) || abs((float) $now - (float) $value) >= 0.05 : DuplicateFinder::normalize((string) $now) !== DuplicateFinder::normalize((string) $value)) {
                return true;
            }
        }

        return false;
    }

    /** Ce qui permet l'usage sans autre question : une licence libre qui admet le détourage, ou un site autorisé par les hôtes. */
    private static function allowed(?string $license, string $site): ?string
    {
        if ($license !== null && preg_match('#\Ahttps?://creativecommons\.org/(?:licenses/(by|by-sa|by-nc|by-nc-sa)/|publicdomain/)#i', $license, $m)) {
            return isset($m[1]) ? 'Licence CC '.strtoupper($m[1]) : 'Domaine public';
        }

        $sites = (array) config('entretemps.photos.authorised_sites', []);
        if ($license !== null && preg_match('#creativecommons\.org/licenses/[a-z-]*nd#i', $license) === 1) {
            return null;
        }

        return array_intersect(['*', $site], $sites) !== [] ? 'Site autorisé par les hôtes' : null;
    }

    /** Copie privée de la photo choisie. Si elle est déjà sur fond transparent, elle devient la photo ; sinon l'écran la détoure. */
    public function import(Bottle $bottle, string $token, bool $confirmed): Media
    {
        $refuse = fn (string $why) => throw ValidationException::withMessages(['token' => $why]);
        $from = Cache::get('photo-source:'.$token);
        if (! is_array($from)) {
            $refuse('Cette proposition de photo a expiré : relancez la recherche.');
        }
        $doubts = self::doubts($bottle->name, $bottle->only(array_keys(self::MARKS)), $from['product'], $from['text']);
        if ($doubts === null || DuplicateFinder::normalize($from['name']) !== DuplicateFinder::normalize($bottle->name) || self::changed($bottle, $from['known'])) {
            $refuse('La fiche ne décrit plus la bouteille de cette photo : relancez la recherche.');
        }
        // Jugé sur la fiche enregistrée : un repère ajouté depuis, que la page n'écrit pas, rend la décision à l'hôte.
        $sure = $doubts === [] && $from['rights'] !== null;
        if (! $sure && ! $confirmed) {
            $refuse(($doubts === [] ? '' : 'À comparer : '.implode(', ', $doubts).'. ').'Confirmez que cette photo montre exactement la bouteille'.($from['rights'] === null ? ' et que son usage est permis.' : '.'));
        }
        $file = (string) tempnam(sys_get_temp_dir(), 'source');
        try {
            file_put_contents($file, $this->fetch->image($from['image']));
            $image = BottlePhoto::decode($file);
        } catch (OfferUnreadable|RuntimeException) {
            $refuse('La photo de ce site n’a pas pu être lue : la vôtre est gardée.');
        } finally {
            @unlink($file);
        }
        if (imagesx($image) < 200 || imagesy($image) < 400) {
            $refuse('La photo de ce site est trop petite : la vôtre est gardée.');
        }
        $path = "media/{$bottle->uuid}/".($uuid = (string) Str::uuid7()).'.webp';
        $bytes = BottlePhoto::webp($image, 92);
        BottlePhoto::put($path, $bytes);
        $media = Media::query()->create([
            'uuid' => $uuid, 'bottle_id' => $bottle->id, 'kind' => 'label', 'is_reference' => true, 'variant' => 'master', 'path' => $path, 'mime' => 'image/webp',
            'width' => imagesx($image), 'height' => imagesy($image), 'has_alpha' => BottlePhoto::hasTransparency($image), 'sha256' => hash('sha256', $bytes),
            'guest_visible' => false, 'is_primary' => false, 'origin' => 'external', 'rights_holder' => mb_substr($from['site'], 0, 120),
            'rights_license' => $from['license'] === null ? null : mb_substr($from['license'], 0, 120),
            'processing' => ['page' => $from['page'], 'image' => $from['image'], 'site' => $from['site'], 'confirmed_by_host' => $confirmed && ! $sure, 'retrieved_at' => now()->toDateString()],
        ]);
        if ($media->has_alpha) {
            $group = fn () => Media::query()->where('bottle_id', $bottle->id)->where('kind', 'harmonized')->where('needs_owner_review', true)->where('processing->engine', self::ENGINE);
            try {
                VisualProposal::approveGroup($bottle->id, $group(), VisualProposal::storeGroup($bottle, $image, ['engine' => self::ENGINE, 'original' => $uuid], $group()));
            } catch (\Throwable $e) {
                // La photo en place n'a pas été touchée : seule la nouvelle copie s'en va.
                $media->delete();
                Storage::disk('local')->delete($path);
                throw $e;
            }
        }
        self::settle($bottle, $uuid);

        return $media;
    }

    /** Retour à la photo de l'hôte : son détourage s'il y en a un, sinon la photo entière. Rien n'est effacé. */
    public function restore(Bottle $bottle): void
    {
        $original = $bottle->media()->where('kind', 'original')->latest('id')->first();
        $mine = $original === null ? null : $bottle->media()->where('kind', 'harmonized')->where('needs_owner_review', false)
            ->where(fn ($q) => $q->where('derived_from_id', $original->id)->orWhere('processing->original', $original->uuid))->get();
        if ($mine === null || $mine->isEmpty()) {
            throw ValidationException::withMessages(['photo' => 'Aucune photo de votre part à remettre.']);
        }
        $cut = $mine->where('derived_from_id', null)->sortByDesc('id')->first();
        $ids = ($cut ? $mine->where('source_sha256', $cut->source_sha256) : $mine)->pluck('id');
        DB::transaction(function () use ($bottle, $ids) {
            Bottle::query()->whereKey($bottle->id)->lockForUpdate()->firstOrFail();
            $bottle->media()->where('kind', 'harmonized')->whereNotIn('id', $ids)->update(['is_primary' => false]);
            Media::query()->whereIn('id', $ids)->update(['is_primary' => true]);
        });
    }

    /**
     * Anciennes photos d'une source et leurs visuels, effacés seulement quand plus rien ne s'appuie sur eux : la photo affichée
     * et celle qui attend son détourage ($waiting) restent. Un remplacement qui échoue laisse donc la photo en place.
     */
    public static function settle(Bottle $bottle, ?string $waiting = null): void
    {
        $paths = DB::transaction(function () use ($bottle, $waiting) {
            Bottle::query()->whereKey($bottle->id)->lockForUpdate()->firstOrFail();
            $shown = Media::query()->where('bottle_id', $bottle->id)->where('kind', 'harmonized')->where('is_primary', true)->first()?->processing['original'] ?? null;
            $refs = Media::query()->where('bottle_id', $bottle->id)->references()->get();
            // L'hôte a repris sa photo et rien n'attend : la photo de la source reste à sa disposition.
            $keep = array_filter([$waiting, $shown]);
            $old = $refs->pluck('uuid')->intersect($keep)->isEmpty() ? collect() : $refs->whereNotIn('uuid', $keep);
            if ($old->isEmpty()) {
                return [];
            }
            $gone = $old->concat(Media::query()->where('bottle_id', $bottle->id)->where('kind', 'harmonized')->whereIn('processing->original', $old->pluck('uuid')->all())->get());
            Media::query()->whereIn('id', $gone->pluck('id'))->delete();

            return $gone->pluck('path')->all();
        });
        VisualProposal::afterCommitDelete($paths);
    }
}
