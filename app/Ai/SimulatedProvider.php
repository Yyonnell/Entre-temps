<?php

namespace App\Ai;

use App\Models\AiJob;
use App\Models\Media;
use App\Support\BottlePhoto;
use GdImage;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Moteur simulé : aucune IA, aucun réseau, aucun coût. Il dépose des propositions fictives et
 * déterministes, marquées comme telles, et un visuel « détouré » obtenu en effaçant le fond
 * uni de la photo, pour éprouver tout le parcours (file, propositions, revue champ par champ,
 * visuel transparent, coûts) sur TEST avant de brancher un vrai moteur.
 */
final class SimulatedProvider implements AiProvider
{
    public const NAME = 'simule';

    public const SOURCE = 'Moteur simulé (aucune IA, donnée fictive)';

    public const SOURCE_URL = 'https://exemple.invalid/simulation';

    public function __construct(private ProposalWriter $writer) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function billable(): bool
    {
        return false;
    }

    public function estimate(AiJob $job): float
    {
        return 0.0;
    }

    public function unavailableReason(): ?string
    {
        return null;
    }

    public function dispatch(array $jobs): void
    {
        foreach ($jobs as $job) {
            $label = mb_substr((string) $job->bottle->name, 0, 60);
            $this->writer->store($job, [
                ['field' => 'name', 'value' => 'Bouteille simulée ('.$label.')', 'source_label' => self::SOURCE, 'confidence' => 0.2, 'estimate' => true],
                ['field' => 'country', 'value' => 'Pays fictif', 'source_label' => self::SOURCE, 'confidence' => 0.2, 'estimate' => true],
                ['field' => 'abv', 'value' => 43, 'source_label' => self::SOURCE.' : étiquette', 'source_url' => self::SOURCE_URL, 'confidence' => 0.9, 'estimate' => false],
                ['field' => 'character', 'value' => 'Proposition simulée pour « '.$label.' »', 'source_label' => self::SOURCE, 'confidence' => 0.1, 'estimate' => true],
                ['field' => 'description', 'value' => 'Texte fictif produit par le moteur simulé : à remplacer par une description sourcée.', 'source_label' => self::SOURCE, 'confidence' => 0.1, 'estimate' => true],
            ]);
            $error = null;
            if ($image = $this->cutout($job)) {
                try {
                    VisualProposal::store($job, $image, 'simule');
                } catch (ValidationException $e) {
                    $error = 'Visuel simulé refusé par le contrôle : '.collect($e->errors())->flatten()->implode(' ');
                }
            }
            $this->writer->finish($job, null, 0.0);
            if ($error) {
                $job->forceFill(['error' => mb_substr($error, 0, 500)])->save();
            }
        }
    }

    /** « Détourage » simulé : fond de la couleur des coins rendu transparent (photo sur fond uni). */
    private function cutout(AiJob $job): ?GdImage
    {
        $media = Media::query()->where('bottle_id', $job->bottle_id)->where('kind', 'original')->latest('id')->first()
            ?? Media::query()->where('bottle_id', $job->bottle_id)->where('kind', 'harmonized')->where('needs_owner_review', false)
                ->orderByRaw("FIELD(variant, 'master', 'detail', 'thumb')")->first();
        if (! $media || ! Storage::disk('local')->exists($media->path)) {
            return null;
        }
        $src = BottlePhoto::decode(Storage::disk('local')->path($media->path));
        if (BottlePhoto::hasTransparency($src)) {
            return $src; // déjà détouré (visuels de démonstration)
        }
        $scale = min(1, 600 / max(imagesx($src), imagesy($src)));
        $w = max(1, (int) round(imagesx($src) * $scale));
        $h = max(1, (int) round(imagesy($src) * $scale));
        $img = imagecreatetruecolor($w, $h);
        imagealphablending($img, false);
        imagesavealpha($img, true);
        imagecopyresampled($img, $src, 0, 0, 0, 0, $w, $h, imagesx($src), imagesy($src));
        $c = imagecolorat($img, 0, 0);
        [$r0, $g0, $b0] = [($c >> 16) & 0xFF, ($c >> 8) & 0xFF, $c & 0xFF];
        $clear = imagecolorallocatealpha($img, 0, 0, 0, 127);
        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                $p = imagecolorat($img, $x, $y);
                if (abs((($p >> 16) & 0xFF) - $r0) + abs((($p >> 8) & 0xFF) - $g0) + abs(($p & 0xFF) - $b0) < 60) {
                    imagesetpixel($img, $x, $y, $clear);
                }
            }
        }

        return $img;
    }
}
