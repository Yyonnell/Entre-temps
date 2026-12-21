<?php

namespace App\Http\Controllers\Gestion;

use App\Http\Controllers\Controller;
use App\Import\EtifValidator;
use App\Import\ImportAnalyzer;
use App\Import\ImportApplier;
use App\Import\ImportReverter;
use App\Import\PackageReader;
use App\Models\Category;
use App\Models\ImportBatch;
use App\Models\ImportItem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Écrans de revue des imports (lot 1c-2). Administrateur avec TOTP confirmé ;
 * appliquer et annuler exigent en plus une confirmation récente (passkey ou
 * mot de passe + code). Le moteur garantit verrou et sauvegarde.
 */
class ImportController extends Controller
{
    /** Champs corrigeables directement à l'écran (chemin dans la fiche ETIF). */
    private const EDITABLE = [
        'identity.name', 'identity.brand', 'identity.expression', 'identity.producer', 'identity.distillery',
        'identity.region', 'identity.abv', 'identity.volume_ml', 'identity.age_statement', 'identity.vintage',
        'identity.edition', 'identity.batch', 'identity.cask', 'identity.subcategory', 'identity.category',
        'tasting.description', 'tasting.nose', 'tasting.palate', 'tasting.finish', 'story.title', 'story.text',
        'preparation_status',
    ];

    public function index(): JsonResponse
    {
        $batches = ImportBatch::query()->latest('id')->limit(50)->get();

        return response()->json(['batches' => $batches->map(fn (ImportBatch $b) => $this->batchRow($b))->values()]);
    }

    public function store(Request $request, ImportAnalyzer $analyzer): JsonResponse
    {
        $maxKb = (int) ceil((int) config('entretemps.import_max_bytes') / 1024);
        $request->validate(['archive' => ['required', 'file', 'mimes:zip', "max:{$maxKb}"]], [], ['archive' => 'archive']);
        $file = $request->file('archive');
        $sha = hash_file('sha256', $file->getRealPath());
        try {
            $dir = PackageReader::extract($file->getRealPath(), storage_path('app/private/imports/'.Str::uuid7()));
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        $batch = $analyzer->analyze($dir, $sha);

        return response()->json(['batch' => $this->batchRow($batch)], 201);
    }

    public function show(ImportBatch $batch): JsonResponse
    {
        $items = $batch->items()->with('bottle:id,uuid,name')->orderBy('id')->get();

        return response()->json([
            'batch' => $this->batchRow($batch) + ['report' => $batch->report],
            'items' => $items->map(fn (ImportItem $i) => $this->itemRow($batch, $i))->values(),
            'categories' => Category::query()->whereNull('parent_id')->orderBy('sort_order')->get(['slug', 'name'])
                ->map(fn ($c) => ['key' => $c->slug, 'label' => $c->name]),
        ]);
    }

    /** Image du dossier en attente (original ou visuel), servie à l'administrateur seulement. */
    public function media(ImportBatch $batch, string $record, string $media): BinaryFileResponse
    {
        $item = $batch->items()->where('record_id', $record)->firstOrFail();
        $entry = collect($item->payload['media'] ?? [])->firstWhere('id', $media);
        abort_if($entry === null || $batch->storage_path === null, 404);
        $path = $batch->storage_path.'/'.$entry['file'];
        abort_unless(EtifValidator::inside($batch->storage_path, $path) && is_file($path), 404);
        $mime = EtifValidator::sniffMime($path);
        abort_unless(in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true), 415);

        return response()->file($path, [
            'Content-Type' => $mime, 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'",
        ]);
    }

    /** Correction directe d'une fiche (brouillon, bloquée ou validable) avant application. */
    public function update(Request $request, ImportBatch $batch, string $record, ImportAnalyzer $analyzer): JsonResponse
    {
        $item = $batch->items()->where('record_id', $record)->firstOrFail();
        $data = $request->validate(['changes' => ['required', 'array', 'max:30']]);
        $payload = $item->payload;
        foreach ($data['changes'] as $path => $value) {
            abort_unless(in_array($path, self::EDITABLE, true), 422, "Champ non modifiable ici : {$path}");
            abort_unless($value === null || is_scalar($value), 422);
            $value = is_string($value) ? trim($value) : $value;
            if ($value === '' || $value === null) {
                Arr::forget($payload, $path);
            } else {
                Arr::set($payload, $path, $value);
            }
        }
        try {
            $item = $analyzer->revise($item, $payload);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        return response()->json(['item' => $this->itemRow($batch, $item->refresh())]);
    }

    /** Bouteille cible choisie explicitement parmi les correspondances (null : retirer le choix). */
    public function target(Request $request, ImportBatch $batch, string $record, ImportAnalyzer $analyzer): JsonResponse
    {
        $item = $batch->items()->where('record_id', $record)->firstOrFail();
        $data = $request->validate(['bottle' => ['present', 'nullable', 'uuid']]);
        try {
            $item = $analyzer->target($item, $data['bottle']);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['item' => $this->itemRow($batch, $item->refresh())]);
    }

    /** Réanalyse des fiches en attente ou bloquées (ex. notes après import du catalogue). */
    public function refresh(ImportBatch $batch, ImportAnalyzer $analyzer): JsonResponse
    {
        abort_if($batch->status === 'reverted' || $batch->status === 'rejected', 409, 'Dossier annulé ou refusé.');

        return response()->json(['counts' => $analyzer->refresh($batch)]);
    }

    public function apply(Request $request, ImportBatch $batch, ImportApplier $applier): JsonResponse
    {
        $data = $request->validate([
            'records' => ['required', 'array', 'min:1', 'max:500'],
            'records.*' => ['string', 'max:120'],
            'tokens' => ['required', 'array'],
            'tokens.*' => ['string', 'size:64'],
            'decisions' => ['array'],
            'decisions.*' => ['in:create,update,skip,attach'],
            'approve_media' => ['array'],
            'approve_media.*' => ['array'],
            'approve_media.*.*' => ['string', 'max:20'],
            'accept_fields' => ['array'],
            'accept_fields.*' => ['array'],
            'accept_fields.*.*' => ['string', 'max:60'],
            'validate_story' => ['array'],
            'validate_story.*' => ['string', 'max:120'],
            'accept_external_ratings' => ['array'],
            'accept_external_ratings.*' => ['string', 'max:120'],
            'publish' => ['boolean'],
        ]);
        try {
            $out = $applier->apply($batch, $data['records'], Arr::except($data, ['records']));
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        return response()->json(['result' => $out, 'batch' => $this->batchRow($batch->refresh())]);
    }

    public function revertPreview(ImportBatch $batch, ImportReverter $reverter): JsonResponse
    {
        return response()->json(['plan' => Arr::except($reverter->preview($batch), ['_kept_ids']), 'revertible' => $batch->isRevertible()]);
    }

    public function revert(ImportBatch $batch, ImportReverter $reverter): JsonResponse
    {
        try {
            $plan = $reverter->revert($batch);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        return response()->json(['plan' => $plan, 'batch' => $this->batchRow($batch->refresh())]);
    }

    /** Dossier en attente jamais appliqué : abandonné, fichiers supprimés. */
    public function destroy(ImportBatch $batch): JsonResponse
    {
        abort_if($batch->items()->whereIn('status', ['validated', 'reverted'])->exists(), 409, 'Dossier déjà appliqué : l’annuler plutôt.');
        if ($batch->storage_path && str_starts_with($batch->storage_path, storage_path('app/private/imports/'))) {
            File::deleteDirectory($batch->storage_path);
        }
        $batch->delete();

        return response()->json(['ok' => true]);
    }

    private function batchRow(ImportBatch $b): array
    {
        $counts = $b->items()->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');

        return [
            'id' => $b->uuid, 'title' => $b->title, 'kind' => $b->package_kind, 'formatVersion' => $b->format_version,
            'status' => $b->status, 'createdAt' => $b->created_at?->toIso8601String(), 'appliedAt' => $b->applied_at?->toIso8601String(),
            'revertibleUntil' => $b->revertible_until?->toIso8601String(), 'revertible' => $b->isRevertible(),
            'counts' => $counts,
        ];
    }

    private function itemRow(ImportBatch $batch, ImportItem $i): array
    {
        $p = $i->payload ?? [];
        $url = fn (string $id) => url("/gestion/api/imports/{$batch->uuid}/items/{$i->record_id}/media/{$id}");
        $media = collect($p['media'] ?? [])->map(fn ($m) => [
            'id' => $m['id'], 'kind' => $m['kind'], 'url' => $url($m['id']), 'derivedFrom' => $m['derived_from'] ?? null,
            'generative' => ($m['processing']['method'] ?? null) === 'generative_edit', 'primary' => (bool) ($m['primary'] ?? false),
            'width' => $m['width'] ?? null, 'height' => $m['height'] ?? null,
        ])->values();
        $priv = $p['private'] ?? [];

        return [
            'recordId' => $i->record_id, 'status' => $i->status, 'decision' => $i->decision,
            'reviewToken' => ImportAnalyzer::token($i), 'chosenTarget' => $i->checks['chosen_target'] ?? null,
            'errors' => $i->checks['errors'] ?? [], 'warnings' => $i->checks['warnings'] ?? [], 'info' => $i->checks['info'] ?? [],
            'quality' => $p['quality'] ?? null, 'matches' => $i->matches, 'diff' => $i->diff,
            'bottle' => $i->bottle ? ['id' => $i->bottle->uuid, 'name' => $i->bottle->name] : null,
            'identity' => $p['identity'] ?? null, 'tasting' => $p['tasting'] ?? null,
            'story' => isset($p['story']) ? Arr::only($p['story'], ['title', 'text']) : null,
            'preparationStatus' => $p['preparation_status'] ?? null,
            'externalRatings' => count($p['external_ratings'] ?? []), 'sources' => count($p['sources'] ?? []),
            'media' => $media,
            'target' => $p['target'] ?? null,
            'private' => $priv ? [
                'ratings' => count($priv['ratings'] ?? []), 'acquisitions' => count($priv['acquisitions'] ?? []),
                'marketPriceChf' => $priv['market_price_chf'] ?? null, 'favorite' => (bool) ($priv['favorite'] ?? false),
                'notes' => isset($priv['notes']),
            ] : null,
            'appliedAt' => $i->applied_at?->toIso8601String(),
        ];
    }
}
