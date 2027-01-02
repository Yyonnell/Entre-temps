<?php

namespace App\Http\Controllers\Gestion\Collection;

use App\Cutout\LocalCutout;
use App\Hosts\CardHosts;
use App\Http\Controllers\Card\CardCatalogController;
use App\Http\Controllers\Controller;
use App\Http\Requests\BottleRequest;
use App\Http\Resources\AdminBottleResource;
use App\Http\Resources\PublicBottleResource;
use App\Models\AuditLog;
use App\Models\Bottle;
use App\Models\BottleArchiveEvent;
use App\Models\Category;
use App\Support\BottlePhoto;
use App\Support\BottleWriter;
use App\Support\DuplicateFinder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/** Collection de Lionel : liste, fiche privée, saisie manuelle, archivage, suppression. */
class BottleController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $status = $request->query('status') === Bottle::STATUS_FINISHED ? Bottle::STATUS_FINISHED : Bottle::STATUS_AVAILABLE;
        $bottles = Bottle::query()->where('status', $status)
            ->with(['category', 'media', 'ownerRatings', 'ownerNote', 'hostNotes'])
            ->orderBy($status === Bottle::STATUS_FINISHED ? 'archived_at' : 'name', $status === Bottle::STATUS_FINISHED ? 'desc' : 'asc')
            ->get();

        return response()->json([
            'bottles' => $bottles->map(AdminBottleResource::row(...))->values(),
            'counts' => [
                'available' => Bottle::query()->where('status', Bottle::STATUS_AVAILABLE)->count(),
                'finished' => Bottle::query()->where('status', Bottle::STATUS_FINISHED)->count(),
            ],
        ]);
    }

    /**
     * « Ma carte » (décision 0095) : toutes les références, disponibles, non publiées ou terminées, dans la forme de la carte des
     * invités, avec l'état et l'avis de l'hôte connecté à part. Réservée à la gestion : jamais servie à une session de carte.
     */
    public function card(Request $request): JsonResponse
    {
        $bottles = Bottle::query()->with(AdminBottleResource::WITH)->orderBy('name')->get();
        $hosts = CardHosts::preview();

        return response()->json([
            'bottles' => $bottles->map(fn (Bottle $b) => (new PublicBottleResource($b, $hosts))->toArray($request))->values(),
            'own' => (object) $bottles->mapWithKeys(fn (Bottle $b) => [$b->uuid => array_intersect_key(
                AdminBottleResource::row($b), ['status' => 1, 'published' => 1, 'score' => 1, 'favorite' => 1],
            )])->all(),
            ...CardCatalogController::reference($bottles),
        ]);
    }

    public function show(Bottle $bottle): JsonResponse
    {
        return response()->json(['bottle' => new AdminBottleResource($bottle->load(AdminBottleResource::WITH))]);
    }

    public function store(BottleRequest $request): JsonResponse
    {
        $data = $request->validated();
        // Deux envois simultanés de la même fiche (double appui, reprise après coupure) : le second attend, puis voit le premier.
        $bottle = Cache::lock('bottle-create', 20)->block(10, fn () => $this->duplicates($data, null) ?? BottleWriter::save(null, $data));
        if ($bottle instanceof JsonResponse) {
            return $bottle;
        }
        AuditLog::record('bottle.created', $bottle, ['duplicate_confirmed' => (bool) ($data['confirm_duplicate'] ?? false)]);

        return response()->json(['bottle' => new AdminBottleResource($bottle->load(AdminBottleResource::WITH))], 201);
    }

    public function update(BottleRequest $request, Bottle $bottle): JsonResponse
    {
        $data = $request->validated();
        if ($conflict = $this->duplicates($data, $bottle)) {
            return $conflict;
        }
        $bottle = BottleWriter::save($bottle, $data);
        AuditLog::record('bottle.updated', $bottle);

        return response()->json(['bottle' => new AdminBottleResource($bottle->load(AdminBottleResource::WITH))]);
    }

    /** Marquer « Terminée » : retirée de la carte dès la requête suivante. */
    public function archive(Bottle $bottle): JsonResponse
    {
        if ($bottle->status !== Bottle::STATUS_FINISHED) {
            $bottle->forceFill(['status' => Bottle::STATUS_FINISHED, 'archived_at' => now()])->save();
            BottleArchiveEvent::log($bottle, 'archived');
            AuditLog::record('bottle.archived', $bottle);
        }

        return response()->json(['bottle' => AdminBottleResource::row($bottle->load(['category', 'media', 'ownerRatings', 'ownerNote', 'hostNotes']))]);
    }

    /**
     * Remettre « Disponible ». `undo` = annulation dans les 10 secondes suivant
     * l'archivage (journalisée comme telle).
     */
    public function restore(Request $request, Bottle $bottle): JsonResponse
    {
        if ($bottle->status !== Bottle::STATUS_AVAILABLE) {
            $undo = $request->boolean('undo');
            $bottle->forceFill(['status' => Bottle::STATUS_AVAILABLE, 'archived_at' => null])->save();
            BottleArchiveEvent::log($bottle, $undo ? 'undone' : 'restored');
            AuditLog::record($undo ? 'bottle.archive_undone' : 'bottle.restored', $bottle);
        }

        return response()->json(['bottle' => AdminBottleResource::row($bottle->load(['category', 'media', 'ownerRatings', 'ownerNote', 'hostNotes']))]);
    }

    /** Conséquences d'une suppression définitive, affichées avant confirmation. */
    public function deletionImpact(Bottle $bottle): JsonResponse
    {
        return response()->json(['impact' => [
            'name' => $bottle->name,
            'onCard' => $bottle->isOnCard(),
            'ratings' => $bottle->ownerRatings()->count(),
            'acquisitions' => $bottle->acquisitions()->count(),
            'photos' => $bottle->media()->count(),
            'sources' => $bottle->sources()->count(),
        ]]);
    }

    /**
     * Suppression définitive, exceptionnelle (confirmation récente exigée par la
     * route). Supprime la fiche, ses données privées et ses fichiers ; l'historique
     * d'archivage et le journal sont conservés (nom et uuid).
     */
    public function destroy(Request $request, Bottle $bottle): JsonResponse
    {
        abort_unless($request->input('confirm_name') === $bottle->name, 422, 'Saisissez le nom exact de la référence pour confirmer.');

        $paths = $bottle->media()->pluck('path')->all();
        DB::transaction(function () use ($bottle) {
            BottleArchiveEvent::log($bottle, 'deleted');
            AuditLog::record('bottle.deleted', $bottle, ['name' => $bottle->name]);
            $bottle->delete();
        });
        Storage::disk('local')->delete($paths);

        return response()->json(['deleted' => true]);
    }

    public function photo(Request $request, Bottle $bottle): JsonResponse
    {
        $request->validate(['photo' => ['required', 'file', 'max:20480']]);
        try {
            BottlePhoto::store($bottle, $request->file('photo'));
        } catch (RuntimeException $e) {
            abort(422, $e->getMessage());
        }
        AuditLog::record('bottle.photo_replaced', $bottle);

        return response()->json(['bottle' => new AdminBottleResource($bottle->refresh()->load(AdminBottleResource::WITH))]);
    }

    /** Correction manuelle du cadrage de la photo publiable ; l'original privé reste intact. */
    public function reframePhoto(Request $request, Bottle $bottle): JsonResponse
    {
        $v = $request->validate([
            'rotate' => ['required', 'integer', 'in:0,90,180,270'],
            'crop' => ['required', 'array:x,y,w,h'],
            'crop.x' => ['required', 'numeric', 'between:0,0.8'],
            'crop.y' => ['required', 'numeric', 'between:0,0.8'],
            'crop.w' => ['required', 'numeric', 'between:0.2,1'],
            'crop.h' => ['required', 'numeric', 'between:0.2,1'],
        ]);
        $crop = array_map('floatval', $v['crop']);
        if ($crop['x'] + $crop['w'] > 1.0001 || $crop['y'] + $crop['h'] > 1.0001) {
            abort(422, 'La zone retenue dépasse la photo.');
        }
        try {
            BottlePhoto::reframe($bottle, ['rotate' => (int) $v['rotate'], 'crop' => $crop]);
        } catch (RuntimeException $e) {
            abort(422, $e->getMessage());
        }
        AuditLog::record('bottle.photo_reframed', $bottle);

        return response()->json(['bottle' => new AdminBottleResource($bottle->refresh()->load(AdminBottleResource::WITH))]);
    }

    public function destroyPhoto(Bottle $bottle): JsonResponse
    {
        $paths = $bottle->media()->pluck('path')->all();
        $bottle->media()->delete();
        Storage::disk('local')->delete($paths);
        AuditLog::record('bottle.photo_removed', $bottle);

        return response()->json(['bottle' => new AdminBottleResource($bottle->refresh()->load(AdminBottleResource::WITH))]);
    }

    /**
     * Validation ultérieure d'un visuel harmonisé importé (retouche générative) :
     * ses trois tailles deviennent visibles des invités ; il devient principal s'il n'y en a pas.
     */
    public function approveVisual(Bottle $bottle, string $media): JsonResponse
    {
        // Les visuels proposés par la saisie assistée se valident dans leur revue (Plus › IA), liés à leur demande ;
        // ceux du détourage local, par leur propre validation (CutoutController).
        $imported = fn ($q) => $q->where('kind', 'harmonized')->where('needs_owner_review', true)->whereNull('processing->ai_job')
            ->where(fn ($w) => $w->whereNull('processing->engine')->orWhere('processing->engine', '<>', LocalCutout::ENGINE));
        $one = $imported($bottle->media()->where('uuid', $media))->firstOrFail();
        $group = $imported($bottle->media())->where('source_sha256', $one->source_sha256)->get();
        $primary = ! $bottle->media()->where('is_primary', true)->where('guest_visible', true)->exists();
        foreach ($group as $m) {
            $m->forceFill(['guest_visible' => true, 'needs_owner_review' => false, 'is_primary' => $primary])->save();
        }
        AuditLog::record('bottle.visual_approved', $bottle, ['media' => $one->uuid]);

        return response()->json(['bottle' => new AdminBottleResource($bottle->refresh()->load(AdminBottleResource::WITH))]);
    }

    /** Vérification à la volée pendant la saisie (avant envoi). */
    public function checkDuplicates(Request $request): JsonResponse
    {
        $data = $request->validate([
            'category' => ['required', 'string'], 'name' => ['required', 'string', 'max:200'], 'except' => ['nullable', 'uuid'],
        ] + collect(['brand', 'producer', 'distillery', 'expression', 'age_statement', 'edition', 'batch'])
            ->mapWithKeys(fn ($f) => [$f => ['nullable', 'string', 'max:200']])->all()
          + collect(['age_years', 'vintage', 'volume_ml'])->mapWithKeys(fn ($f) => [$f => ['nullable', 'integer']])->all()
          + ['abv' => ['nullable', 'numeric']]);
        $except = isset($data['except']) ? Bottle::query()->where('uuid', $data['except'])->value('id') : null;
        $found = $this->find($data, $except);

        return response()->json($found ?? ['same' => [], 'possible' => [], 'similar' => []]);
    }

    /** 409 avec les candidats si une référence identique, ou peut-être la même, existe et que Lionel n'a pas confirmé. */
    private function duplicates(array $data, ?Bottle $bottle): ?JsonResponse
    {
        if ($data['confirm_duplicate'] ?? false) {
            return null;
        }
        $found = $this->find($data, $bottle?->id);
        // À la création, une saisie incomplète peut désigner une bouteille déjà présente : c'est à l'hôte de trancher.
        if ($found === null || ($found['same'] === [] && ($bottle !== null || $found['possible'] === []))) {
            return null;
        }

        return response()->json([
            'message' => $found['same'] !== [] ? 'Une référence identique existe déjà.' : 'Cette bouteille est peut-être déjà dans la collection.',
            'duplicates' => $found,
        ], 409);
    }

    /** @return array{same: list<array<string, mixed>>, possible: list<array<string, mixed>>, similar: list<array<string, mixed>>}|null */
    private function find(array $data, ?int $exceptId): ?array
    {
        $category = Category::query()->where('slug', $data['category'])->first();
        if ($category === null) {
            return null;
        }
        $found = DuplicateFinder::find(['category_id' => $category->id] + $data, $exceptId);
        $present = fn (Bottle $b) => AdminBottleResource::row($b->load(['category', 'media', 'ownerRatings', 'ownerNote', 'hostNotes']));

        $possible = $similar = [];
        foreach ($found['similar'] as $b) {
            $unsaid = DuplicateFinder::unsaid(['category_id' => $category->id] + $data, $b);
            if ($unsaid === []) {
                $similar[] = $present($b);
            } else {
                $possible[] = $present($b) + ['unsaid' => $unsaid];
            }
        }

        return ['same' => array_map($present, $found['same']), 'possible' => $possible, 'similar' => $similar];
    }
}
