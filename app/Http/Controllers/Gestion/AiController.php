<?php

namespace App\Http\Controllers\Gestion;

use App\Ai\AiBudget;
use App\Ai\AiDispatcher;
use App\Ai\AiLedger;
use App\Ai\AiSettings;
use App\Ai\ProposalApplier;
use App\Http\Controllers\Controller;
use App\Models\AiJob;
use App\Models\AiToken;
use App\Models\AuditLog;
use App\Models\Bottle;
use App\Models\Category;
use App\Models\Media;
use App\Support\BottlePhoto;
use App\Support\DuplicateFinder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/** Plus › IA : réglages, coûts, jeton de la tâche, file des demandes et propositions (lot 2a). */
class AiController extends Controller
{
    public function __construct(private AiDispatcher $dispatcher) {}

    public function index(): JsonResponse
    {
        $provider = $this->dispatcher->provider();
        $jobs = AiJob::query()->with(['bottle:id,uuid,name', 'proposals'])->latest('id')->limit(30)->get();

        return response()->json([
            'settings' => AiSettings::all(),
            'provider' => ['name' => $provider->name(), 'billable' => $provider->billable(), 'unavailable' => $provider->unavailableReason()],
            'usage' => AiBudget::summary(),
            'tokens' => AiToken::query()->whereNull('revoked_at')->latest('id')->get(['id', 'name', 'last_used_at', 'created_at']),
            'jobs' => $jobs->map(fn (AiJob $j) => [
                'id' => $j->uuid,
                'bottle' => ['id' => $j->bottle->uuid, 'name' => $j->bottle->name],
                'kind' => $j->kind,
                'status' => $j->status,
                'provider' => $j->provider,
                'attempts' => $j->attempts,
                'estimated_cost_chf' => $j->estimated_cost_chf,
                'actual_cost_chf' => $j->actual_cost_chf,
                'error' => $j->error,
                'created_at' => $j->created_at,
                'proposals' => $j->proposals->map(fn ($p) => $p->only(['field', 'value', 'source_label', 'source_url', 'confidence', 'is_estimate', 'status']))->all(),
            ])->all(),
        ]);
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'provider' => ['required', Rule::in(AiSettings::PROVIDERS)],
            'monthly_cap_chf' => ['required', 'numeric', 'min:0', 'max:1000'],
            'job_cap_chf' => ['required', 'numeric', 'min:0', 'max:100'],
            'alert_percent' => ['required', 'integer', 'min:1', 'max:100'],
            'daily_jobs' => ['required', 'integer', 'min:0', 'max:100'],
            'batch_size' => ['required', 'integer', 'min:1', 'max:10'],
            'max_attempts' => ['required', 'integer', 'min:1', 'max:5'],
        ]);
        AiSettings::put($data);
        AuditLog::record('ai.settings', null, AiSettings::all());

        return $this->index();
    }

    public function request(Request $request): JsonResponse
    {
        $data = $request->validate([
            'bottle' => ['required', 'uuid'],
            'kind' => ['required', Rule::in(AiJob::KINDS)],
        ]);
        $bottle = Bottle::query()->where('uuid', $data['bottle'])->whereNull('archived_at')->firstOrFail();
        try {
            $job = $this->dispatcher->request($bottle, $data['kind']);
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['bottle' => $e->getMessage()]);
        }

        return response()->json(['id' => $job->uuid, 'status' => $job->status], $job->wasRecentlyCreated ? 201 : 200);
    }

    /**
     * Ajout par photo (2b) : une fiche-brouillon privée par photo (jamais publiée), puis une
     * demande d'identification chacune. L'envoi reste un geste séparé (« Lancer l'envoi »).
     */
    public function photos(Request $request): JsonResponse
    {
        $data = $request->validate([
            'photos' => ['required', 'array', 'min:1', 'max:10'],
            'photos.*' => ['required', 'file', 'max:20480'],
            'category' => ['required', 'string', Rule::exists('categories', 'slug')->whereNull('parent_id')],
        ], ['photos.max' => '10 photos au plus par envoi.']);
        if (! AiSettings::all()['enabled']) {
            throw ValidationException::withMessages(['photos' => 'La saisie assistée est désactivée (Plus › IA).']);
        }
        $category = Category::query()->where('slug', $data['category'])->firstOrFail();
        $created = [];
        $errors = [];
        foreach ($request->file('photos') as $i => $file) {
            try {
                $bottle = DB::transaction(function () use ($category, $file, $i) {
                    $bottle = Bottle::query()->create([
                        'uuid' => (string) Str::uuid7(), 'status' => Bottle::STATUS_AVAILABLE, 'category_id' => $category->id,
                        'name' => 'À identifier — photo du '.now()->format('d.m.Y H:i').' ('.($i + 1).')',
                        'draft_source' => 'photo_ia', 'published_at' => null,
                    ]);
                    BottlePhoto::store($bottle, $file);

                    return $bottle;
                });
            } catch (RuntimeException $e) {
                $errors[] = 'Photo '.($i + 1).' : '.$e->getMessage();

                continue;
            }
            $job = $this->dispatcher->request($bottle, 'identification');
            $created[] = ['bottle' => $bottle->uuid, 'job' => $job->uuid];
        }
        AuditLog::record('ai.photo_drafts', null, ['created' => count($created), 'errors' => count($errors)]);

        return response()->json(['created' => $created, 'errors' => $errors], $created ? 201 : 422);
    }

    /** Revue d'une demande : valeurs actuelles, propositions, visuel en attente, doublons possibles. */
    public function show(AiJob $job): JsonResponse
    {
        $job->load(['bottle.category', 'bottle.media', 'proposals']);
        $bottle = $job->bottle;
        $current = [];
        foreach ($job->proposals as $p) {
            $current[$p->field] = $bottle->getAttribute($p->field);
        }
        $name = $job->proposals->firstWhere('field', 'name')?->value ?? $bottle->name;
        $found = DuplicateFinder::find(['category_id' => $bottle->category_id, 'name' => (string) $name], $bottle->id);
        $row = fn (Bottle $b) => ['id' => $b->uuid, 'name' => $b->name];

        return response()->json([
            'job' => ['id' => $job->uuid, 'status' => $job->status, 'provider' => $job->provider, 'error' => $job->error],
            'bottle' => ['id' => $bottle->uuid, 'name' => $bottle->name, 'category' => $bottle->category?->slug, 'draft' => $bottle->draft_source !== null, 'published' => $bottle->published_at !== null],
            'current' => $current,
            'proposals' => $job->proposals->sortBy('id')->values()->map(fn ($p) => $p->only(['field', 'value', 'source_label', 'source_url', 'confidence', 'is_estimate', 'status']))->all(),
            'photos' => $bottle->media->whereIn('variant', ['detail'])->values()->map(fn (Media $m) => [
                'id' => $m->uuid, 'kind' => $m->kind, 'needsReview' => (bool) $m->needs_owner_review, 'transparent' => (bool) $m->has_alpha,
                'url' => route('media.show', $m),
            ])->all(),
            'original' => ($o = $bottle->media->firstWhere('kind', 'original')) ? route('media.show', $o) : null,
            'duplicates' => ['same' => array_map($row, $found['same']), 'similar' => array_map($row, $found['similar'])],
        ]);
    }

    public function decide(Request $request, AiJob $job, ProposalApplier $applier): JsonResponse
    {
        $data = $request->validate([
            'accept' => ['present', 'array', 'max:30'], 'accept.*' => ['string', 'max:40'],
            'refuse' => ['present', 'array', 'max:30'], 'refuse.*' => ['string', 'max:40'],
        ]);

        return response()->json($applier->decide($job, array_values(array_unique($data['accept'])), array_values(array_unique($data['refuse']))));
    }

    /** Refus du visuel proposé : ses trois tailles sont supprimées (la photo d'origine reste). */
    public function refuseVisual(AiJob $job): JsonResponse
    {
        $pending = $job->bottle->media()->where('kind', 'harmonized')->where('needs_owner_review', true)->get();
        if ($pending->isEmpty()) {
            throw ValidationException::withMessages(['visual' => 'Aucun visuel en attente.']);
        }
        $paths = $pending->pluck('path')->all();
        $job->bottle->media()->whereIn('id', $pending->pluck('id'))->delete();
        Storage::disk('local')->delete($paths);
        AuditLog::record('ai.visual_refused', $job->bottle, ['job' => $job->uuid]);

        return response()->json(['ok' => true]);
    }

    public function launch(): JsonResponse
    {
        try {
            $result = $this->dispatcher->launch();
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['launch' => $e->getMessage()]);
        }

        return response()->json($result);
    }

    public function cancel(AiJob $job): JsonResponse
    {
        DB::transaction(function () use ($job) {
            $fresh = AiJob::query()->whereKey($job->id)->lockForUpdate()->firstOrFail();
            if (! in_array($fresh->status, AiJob::OPEN, true)) {
                throw ValidationException::withMessages(['job' => 'Demande déjà close.']);
            }
            $job->forceFill(['status' => AiJob::CANCELLED, 'finished_at' => now()])->save();
        });

        return response()->json(['status' => $job->status]);
    }

    /** Saisie d'un coût réel constaté (facture), distinct de l'estimation. */
    public function actualCost(Request $request, AiJob $job): JsonResponse
    {
        $data = $request->validate(['actual_cost_chf' => ['required', 'numeric', 'min:0', 'max:1000']]);
        $job->forceFill(['actual_cost_chf' => $data['actual_cost_chf']])->save();
        AiLedger::actual($job, (float) $data['actual_cost_chf']);

        return response()->json(['actual_cost_chf' => $job->actual_cost_chf]);
    }

    /** Le jeton n'est montré qu'une fois ; seule son empreinte est gardée. Un seul jeton actif. */
    public function createToken(Request $request): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:80']]);
        AiToken::query()->whereNull('revoked_at')->update(['revoked_at' => now()]);
        $raw = 'etia_'.Str::random(48);
        $token = AiToken::query()->create(['name' => $data['name'], 'token_hash' => hash('sha256', $raw)]);
        AuditLog::record('ai.token_created', null, ['id' => $token->id]);

        return response()->json(['id' => $token->id, 'token' => $raw], 201);
    }

    public function revokeToken(AiToken $token): JsonResponse
    {
        $token->forceFill(['revoked_at' => $token->revoked_at ?? now()])->save();
        AuditLog::record('ai.token_revoked', null, ['id' => $token->id]);

        return response()->json(['ok' => true]);
    }
}
