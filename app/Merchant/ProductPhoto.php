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
        $abv = is_numeric($known['abv'] ?? null) ? (float) $known['abv'] : null;
        $out = [];
        foreach ($pages as $p) {
            $photo = $p['photo'] ?? null;
            $degree = EditionSection::degrees($p['text'])[0] ?? null;
            $both = $abv !== null && $degree !== null;
            // Le produit photographié doit porter le nom, sans mot étranger : une édition ressemblante n'est pas proposée.
            if ($photo === null || ! EditionSection::same($name, $photo['name'], $both ? $abv : null, $both ? $degree : null)) {
                continue;
            }
            $told = $photo['name'].' '.$p['text'];
            $unsure = $both ? [] : ['degré'];
            foreach (['age_years' => 'âge', 'volume_ml' => 'contenance', 'vintage' => 'millésime'] as $key => $label) {
                if (isset($known[$key]) ? ! BottleReading::written($key, (string) $known[$key], $told) : $key === 'volume_ml') {
                    $unsure[] = $label;
                }
            }
            $preview = MerchantImage::token($photo['url']);
            if ($preview === null) {
                continue;
            }
            $rights = self::allowed($photo['license'], $p['site']);
            $token = Str::random(40);
            $sure = $unsure === [] && $rights !== null;
            Cache::put('photo-source:'.$token, ['image' => $photo['url'], 'page' => $p['url'], 'site' => $p['site'], 'license' => $photo['license'], 'sure' => $sure, 'name' => $name, 'abv' => $abv], now()->addHours(self::HOURS));
            $out[] = ['token' => $token, 'preview' => $preview, 'site' => $p['site'], 'page' => $p['url'], 'name' => $photo['name'], 'unsure' => $unsure, 'rights' => $rights, 'sure' => $sure];
        }
        usort($out, fn (array $a, array $b) => [! $a['sure'], count($a['unsure'])] <=> [! $b['sure'], count($b['unsure'])]);

        return array_slice($out, 0, 3);
    }

    /** Ce qui permet l'usage sans autre question : une licence libre qui admet le détourage, ou un site autorisé par les hôtes. */
    private static function allowed(?string $license, string $site): ?string
    {
        if ($license !== null && preg_match('#\Ahttps?://creativecommons\.org/(?:licenses/(by|by-sa|by-nc|by-nc-sa)/|publicdomain/)#i', $license, $m)) {
            return isset($m[1]) ? 'Licence CC '.strtoupper($m[1]) : 'Domaine public';
        }

        return in_array($site, (array) config('entretemps.photos.authorised_sites', []), true) ? 'Site autorisé par les hôtes' : null;
    }

    /** Copie privée de la photo choisie. Si elle est déjà sur fond transparent, elle devient la photo ; sinon l'écran la détoure. */
    public function import(Bottle $bottle, string $token, bool $confirmed): Media
    {
        $refuse = fn (string $why) => throw ValidationException::withMessages(['token' => $why]);
        $from = Cache::get('photo-source:'.$token);
        if (! is_array($from)) {
            $refuse('Cette proposition de photo a expiré : relancez la recherche.');
        }
        $same = DuplicateFinder::normalize($from['name']) === DuplicateFinder::normalize($bottle->name) && ($from['abv'] === null || ($bottle->abv !== null && abs((float) $bottle->abv - $from['abv']) < 0.05));
        if (! $same) {
            $refuse('La fiche ne décrit plus la bouteille de cette photo : relancez la recherche.');
        }
        if (! $from['sure'] && ! $confirmed) {
            $refuse('Confirmez que cette photo montre exactement la bouteille et que son usage est permis.');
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
        $this->clear($bottle);
        $path = "media/{$bottle->uuid}/".($uuid = (string) Str::uuid7()).'.webp';
        $bytes = BottlePhoto::webp($image, 92);
        BottlePhoto::put($path, $bytes);
        $media = Media::query()->create([
            'uuid' => $uuid, 'bottle_id' => $bottle->id, 'kind' => 'reference', 'variant' => 'master', 'path' => $path, 'mime' => 'image/webp',
            'width' => imagesx($image), 'height' => imagesy($image), 'has_alpha' => BottlePhoto::hasTransparency($image), 'sha256' => hash('sha256', $bytes),
            'guest_visible' => false, 'is_primary' => false, 'origin' => 'external', 'rights_holder' => mb_substr($from['site'], 0, 120),
            'rights_license' => $from['license'] === null ? null : mb_substr($from['license'], 0, 120),
            'processing' => ['page' => $from['page'], 'image' => $from['image'], 'site' => $from['site'], 'confirmed_by_host' => $confirmed && ! $from['sure'], 'retrieved_at' => now()->toDateString()],
        ]);
        if ($media->has_alpha) {
            $group = fn () => Media::query()->where('bottle_id', $bottle->id)->where('kind', 'harmonized')->where('needs_owner_review', true)->where('processing->engine', self::ENGINE);
            VisualProposal::approveGroup($bottle->id, $group(), VisualProposal::storeGroup($bottle, $image, ['engine' => self::ENGINE, 'original' => $uuid], $group()));
        }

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

    /** Ancienne photo d'une source et ses visuels : remplacés, jamais cumulés. */
    private function clear(Bottle $bottle): void
    {
        $refs = $bottle->media()->where('kind', 'reference')->get();
        if ($refs->isEmpty()) {
            return;
        }
        $visuals = $bottle->media()->where('kind', 'harmonized')->whereIn('processing->original', $refs->pluck('uuid')->all())->get();
        if ($visuals->contains('is_primary', true) && $bottle->media()->where('kind', 'original')->exists()) {
            $this->restore($bottle);
        }
        $old = $refs->concat($visuals);
        Media::query()->whereIn('id', $old->pluck('id'))->delete();
        Storage::disk('local')->delete($old->pluck('path')->all());
    }
}
