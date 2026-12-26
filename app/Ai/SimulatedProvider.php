<?php

namespace App\Ai;

use App\Ai\Label\LabelResponse;
use App\Models\AiJob;
use App\Quality\QualityActions;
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
            if ($job->kind !== 'identification') {
                // Action qualité (lot 6g) : propositions textuelles fictives, ni identité ni visuel.
                $this->writer->store($job, self::qualityItems($job->kind, $label));
                $this->writer->finish($job, null, 0.0);

                continue;
            }
            // Lecture d'étiquette fictive passée par le même analyseur que le moteur réel (décision 0030).
            $reading = LabelResponse::parse((string) json_encode(['readable' => true, 'note' => 'simulation', 'fields' => [
                ['field' => 'name', 'value' => 'Bouteille simulée ('.$label.')', 'confidence' => 0.2, 'seen_on_label' => true],
                ['field' => 'country', 'value' => 'Pays fictif', 'confidence' => 0.2, 'seen_on_label' => true],
                ['field' => 'abv', 'value' => '43 % vol.', 'confidence' => 0.2, 'seen_on_label' => true],
            ]]), self::SOURCE);
            $this->writer->store($job, [
                ...$reading['items'],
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

    /** @return list<array{field: string, value: string, source_label: string, confidence: float, estimate: bool}> */
    private static function qualityItems(string $kind, string $label): array
    {
        $item = fn (string $field, string $value) => ['field' => $field, 'value' => $value, 'source_label' => self::SOURCE, 'confidence' => 0.1, 'estimate' => true];

        return match ($kind) {
            QualityActions::VERIFY => [$item('character', 'Vérification simulée pour « '.$label.' » : aucune source réelle consultée.')],
            QualityActions::IMPROVE => [$item('description', 'Description améliorée fictive (moteur simulé) pour « '.$label.' » : à remplacer par un texte sourcé.')],
            default => [$item('description', 'Description fictive (moteur simulé) pour « '.$label.' » : à remplacer par un texte sourcé.')],
        };
    }

    /**
     * « Détourage » simulé, par le même chemin que le moteur réel : un MASQUE (fond de la couleur des
     * coins = noir, reste = blanc) appliqué à la photo originale par MaskComposite.
     */
    private function cutout(AiJob $job): ?GdImage
    {
        $media = TaskPhoto::source($job);
        if (! $media) {
            return null;
        }
        // Résolution de travail bornée AVANT toute allocation du masque (un original peut atteindre 40 Mpx) ;
        // le compositing est le même que pour le moteur réel.
        $src = self::workingCopy(BottlePhoto::decode(Storage::disk('local')->path($media->path)));
        $w = imagesx($src);
        $h = imagesy($src);
        $mask = imagecreatetruecolor($w, $h);
        if (BottlePhoto::hasTransparency($src)) {
            imagefill($mask, 0, 0, imagecolorallocate($mask, 255, 255, 255)); // déjà détouré (démonstration)

            return MaskComposite::compose($src, $mask);
        }
        $c = imagecolorat($src, 0, 0);
        [$r0, $g0, $b0] = [($c >> 16) & 0xFF, ($c >> 8) & 0xFF, $c & 0xFF];
        $white = imagecolorallocate($mask, 255, 255, 255);
        $step = 1;
        for ($y = 0; $y < $h; $y += $step) {
            for ($x = 0; $x < $w; $x += $step) {
                $p = imagecolorat($src, $x, $y);
                if (abs((($p >> 16) & 0xFF) - $r0) + abs((($p >> 8) & 0xFF) - $g0) + abs(($p & 0xFF) - $b0) >= 60) {
                    imagefilledrectangle($mask, $x, $y, $x + $step - 1, $y + $step - 1, $white);
                }
            }
        }

        return MaskComposite::compose($src, $mask);
    }

    private const WORKING_SIDE = 800;

    private static function workingCopy(GdImage $src): GdImage
    {
        $scale = min(1, self::WORKING_SIDE / max(imagesx($src), imagesy($src)));
        if ($scale === 1) {
            return $src;
        }
        $w = max(1, (int) round(imagesx($src) * $scale));
        $h = max(1, (int) round(imagesy($src) * $scale));
        $out = imagecreatetruecolor($w, $h);
        imagealphablending($out, false);
        imagesavealpha($out, true);
        imagecopyresampled($out, $src, 0, 0, 0, 0, $w, $h, imagesx($src), imagesy($src));
        imagedestroy($src);

        return $out;
    }
}
