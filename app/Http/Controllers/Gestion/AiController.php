<?php

namespace App\Http\Controllers\Gestion;

use App\Ai\AiBudget;
use App\Ai\AiDispatcher;
use App\Ai\AiLedger;
use App\Ai\AiPayload;
use App\Ai\AiProviders;
use App\Ai\AiSettings;
use App\Ai\AiUsage;
use App\Ai\AuditRules;
use App\Ai\Live\LiveEngine;
use App\Ai\ProposalApplier;
use App\Ai\ProposalWriter;
use App\Ai\SimulatedProvider;
use App\Ai\TrialScope;
use App\Ai\VisualProposal;
use App\Http\Controllers\Controller;
use App\Models\AiJob;
use App\Models\AiProposal;
use App\Models\AiToken;
use App\Models\AuditLog;
use App\Models\Bottle;
use App\Models\Category;
use App\Models\FieldProvenance;
use App\Models\Media;
use App\Models\Source;
use App\Support\BottlePhoto;
use App\Support\DuplicateFinder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/** Saisie assistée : pilotage et coûts (page IA), demandes et propositions (fiche, ajout, contrôle qualité). */
class AiController extends Controller
{
    private const JOBS_PER_PAGE = 50;

    public function __construct(private AiDispatcher $dispatcher) {}

    public function index(): JsonResponse
    {
        $provider = $this->dispatcher->provider();

        return response()->json([
            'settings' => AiSettings::all(),
            'provider' => ['name' => $provider->name(), 'billable' => $provider->billable(), 'unavailable' => $provider->unavailableReason()],
            'providers' => app(AiProviders::class)->describe(),
            'usage' => AiBudget::summary(),
            // Décision 0070 : un seul état pour tous les écrans, et l'issue des derniers appels.
            'live' => app(LiveEngine::class)->state()->toArray(AiUsage::SOMMELIER),
            'calls' => AiLedger::recent(),
            'trial' => ['until' => TrialScope::until()?->toIso8601String(), 'mine' => TrialScope::allows(), 'hours' => TrialScope::HOURS, 'lasting' => TrialScope::lasting()],
            // IA de la carte pour les invités (décision 0081) : proposée ici, choisie, effectivement utilisable.
            'guests' => ['allowed' => TrialScope::guestsAllowed(), 'on' => AiSettings::all()['guests_enabled'], 'active' => (bool) config('entretemps.guest_ai.enabled') && AiSettings::all()['enabled'] && TrialScope::guests()],
            // Ce qui est envoyé au moteur (lot 6f) : décrit à partir de la liste blanche réelle, AiPayload::FIELDS.
            'payload' => AiPayload::describe(),
            'tokens' => AiToken::query()->whereNull('revoked_at')->latest('id')->get(['id', 'name', 'last_used_at', 'created_at']),
        ]);
    }

    /** Six mois du registre des coûts, jusqu'au mois demandé : lecture seule, aucun appel au moteur (décision 0100). */
    public function history(Request $request): JsonResponse
    {
        $data = $request->validate(['jusque' => ['required', 'date_format:Y-m', 'after_or_equal:2020-01', 'before_or_equal:'.now()->format('Y-m')]]);

        return response()->json(['history' => AiLedger::history(6, Carbon::createFromFormat('!Y-m', $data['jusque'])), 'first_month' => AiLedger::firstMonth()]);
    }

    /**
     * Demandes d'IA et de contrôle mécanique (décision 0077) : ce qui attend un envoi, une réponse ou une décision, page par
     * page et sans limite d'ancienneté, puis à part les dernières closes. Lues par les parcours d'origine.
     */
    public function jobs(Request $request): JsonResponse
    {
        $data = $request->validate(['bottle' => ['nullable', 'uuid'], 'kind' => ['nullable', Rule::in([...AiJob::KINDS, 'audit'])], 'page' => ['nullable', 'integer', 'min:1', 'max:100000']]);
        $query = AiJob::query()->with(['bottle:id,uuid,name'])->withCount(['proposals as pending' => fn ($q) => $q->where('status', 'proposee')])
            ->when($data['bottle'] ?? null, fn ($q, $id) => $q->whereHas('bottle', fn ($b) => $b->where('uuid', $id)))
            ->when($data['kind'] ?? null, fn ($q, $kind) => $q->where('kind', $kind));
        $visuals = Media::query()->where('needs_owner_review', true)->whereNotNull('processing->ai_job')->pluck('processing')
            ->map(fn ($p) => is_array($p) ? ($p['ai_job'] ?? null) : null)->filter()->unique()->values()->all();
        $todo = fn ($q) => $q->whereIn('status', AiJob::OPEN)->orWhereIn('uuid', $visuals)
            ->orWhere(fn ($q) => $q->where('status', AiJob::DONE)->whereHas('proposals', fn ($p) => $p->where('status', 'proposee')));
        $total = (clone $query)->where($todo)->count();
        $pages = max(1, (int) ceil($total / self::JOBS_PER_PAGE));
        $page = min($pages, (int) ($data['page'] ?? 1));
        $open = (clone $query)->where($todo)->latest('id')->forPage($page, self::JOBS_PER_PAGE)->get();
        $jobs = $open->concat((clone $query)->whereNotIn('id', AiJob::query()->select('id')->where($todo))->latest('id')->limit(10)->get());
        $provider = $this->dispatcher->provider();
        $waiting = (clone $query)->where('status', AiJob::PENDING)->count();
        $settings = AiSettings::all();

        return response()->json([
            'engine' => [
                'enabled' => $settings['enabled'], 'label' => collect(app(AiProviders::class)->describe())->firstWhere('name', $provider->name())['label'] ?? $provider->name(), 'billable' => $provider->billable(),
                'unavailable' => $provider->unavailableReason(), 'estimate_chf' => $provider->billable() ? $provider->estimate(new AiJob(['kind' => AiJob::IDENTIFICATION])) : 0.0,
            ],
            // En attente dans ce périmètre, et ce qu'un envoi en prendrait vraiment maintenant (envoi groupé, limite du jour).
            'waiting' => $waiting, 'next' => min($waiting, $settings['batch_size'], max(0, $settings['daily_jobs'] - AiBudget::jobsToday())),
            'todo_total' => $total, 'page' => $page, 'pages' => $pages,
            'jobs' => $jobs->map(fn (AiJob $j) => [
                'id' => $j->uuid, 'bottle' => ['id' => $j->bottle->uuid, 'name' => $j->bottle->name], 'kind' => $j->kind, 'status' => $j->status,
                'provider' => $j->provider, 'estimated_cost_chf' => $j->estimated_cost_chf, 'actual_cost_chf' => $j->actual_cost_chf,
                'error' => $j->error, 'pending' => (int) $j->getAttribute('pending'), 'visual' => in_array($j->uuid, $visuals, true),
                'todo' => $open->contains($j), 'created_at' => $j->created_at,
            ])->values()->all(),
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
            // Plafonds facultatifs par usage (lot 6f) : vide = seul le plafond global s'applique.
            'cap_enrichissement_chf' => ['nullable', 'numeric', 'min:0', 'max:1000'],
            'cap_sommelier_chf' => ['nullable', 'numeric', 'min:0', 'max:1000'],
            'cap_invites_chf' => ['nullable', 'numeric', 'min:0', 'max:1000'],
        ]);
        AiSettings::put($data);
        AuditLog::record('ai.settings', null, AiSettings::all());

        return $this->index();
    }

    /** Ouverture du moteur réel (décisions 0065 et 0077) : l'hôte accepte l'envoi de ses propres données utiles. */
    public function openTrial(Request $request): JsonResponse
    {
        $request->validate(['accord' => ['required', 'accepted']]);
        TrialScope::open($request->user());
        AuditLog::record('ai.trial_opened', null, ['hours' => TrialScope::lasting() ? null : TrialScope::HOURS]);

        return $this->index();
    }

    public function closeTrial(Request $request): JsonResponse
    {
        TrialScope::close($request->user());
        AuditLog::record('ai.trial_closed');

        return $this->index();
    }

    /** IA de la carte ouverte aux invités (décision 0081) : seulement par un hôte qui utilise lui-même l'IA. */
    public function openGuests(Request $request): JsonResponse
    {
        $request->validate(['accord' => ['required', 'accepted']]);
        abort_unless(TrialScope::guestsAllowed(), 404);
        if (! config('entretemps.guest_ai.enabled')) {
            throw ValidationException::withMessages(['accord' => 'Le sommelier de la carte est coupé sur ce serveur (GUEST_AI_ADVISOR).']);
        }
        if (! TrialScope::allows()) {
            throw ValidationException::withMessages(['accord' => 'Allumez d’abord l’IA pour vous.']);
        }
        AiSettings::put(['guests_enabled' => true]);
        AuditLog::record('ai.guests_opened');

        return $this->index();
    }

    public function closeGuests(): JsonResponse
    {
        AiSettings::put(['guests_enabled' => false]);
        AuditLog::record('ai.guests_closed');

        return $this->index();
    }

    public function request(Request $request): JsonResponse
    {
        $data = $request->validate([
            'bottle' => ['required', 'uuid'],
            // Revue ChatGPT de la PR 58 : les actions qualité passent seulement par /ia/qualite,
            // avec estimation validée et exclusion des brouillons simulés.
            'kind' => ['required', Rule::in([AiJob::IDENTIFICATION])],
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
     * Audit par règles (2d) : gratuit et local, indépendant du moteur et de l'interrupteur IA.
     * Toutes les fiches non archivées, ou une sélection ; chaque correction reste à valider.
     */
    public function audit(Request $request, ProposalWriter $writer): JsonResponse
    {
        $data = $request->validate(['bottles' => ['nullable', 'array', 'max:500'], 'bottles.*' => ['uuid']]);
        $query = Bottle::query()->whereNull('archived_at')->orderBy('id');
        if (! empty($data['bottles'])) {
            $query->whereIn('uuid', $data['bottles']);
        }
        $result = DB::transaction(fn () => AuditRules::run($query->get(), $writer));
        AuditLog::record('ai.audit_rules', null, ['audited' => $result['audited'], 'with_proposals' => count($result['jobs'])]);

        return response()->json($result + ['with_proposals' => count($result['jobs'])]);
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
            'bottle' => [
                'id' => $bottle->uuid, 'name' => $bottle->name, 'category' => $bottle->category?->slug, 'draft' => $bottle->draft_source !== null,
                'simulation' => $bottle->draft_source === Bottle::DRAFT_SIMULATION, 'published' => $bottle->published_at !== null,
            ],
            'values' => $current,
            // Lot 9F : valeurs existantes que la proposition remplacerait, avec le jeton à renvoyer pour confirmer.
            'replacing' => in_array($job->provider, [SimulatedProvider::NAME, AuditRules::NAME], true) ? [] : collect($job->proposals)->filter(fn ($p) => ProposalApplier::replaces($current[$p->field] ?? null, $p->value))
                ->mapWithKeys(fn ($p) => [$p->field => ['token' => ProposalApplier::token($current[$p->field]), 'sourced' => $p->source_url !== null && ! $p->is_estimate]])->all(),
            'proposals' => $job->proposals->sortBy('id')->values()->map(fn ($p) => $p->only(['field', 'value', 'source_label', 'source_url', 'confidence', 'is_estimate', 'status']))->all(),
            // Photo principale actuelle et visuel en attente de CETTE demande seulement.
            'current' => ($c = $bottle->media->where('kind', 'harmonized')->where('variant', 'detail')->where('is_primary', true)->where('needs_owner_review', false)->sortByDesc('id')->first())
                ? ['url' => route('media.show', $c), 'transparent' => (bool) $c->has_alpha] : null,
            'visual' => ($v = VisualProposal::group($job)->where('variant', 'detail')->first())
                ? ['source' => $v->source_sha256, 'url' => route('media.show', $v), 'transparent' => (bool) $v->has_alpha, 'simulated' => ($v->processing['engine'] ?? null) === SimulatedProvider::NAME]
                : null,
            'original' => ($o = $bottle->media->firstWhere('kind', 'original')) ? route('media.show', $o) : null,
            'duplicates' => ['same' => array_map($row, $found['same']), 'similar' => array_map($row, $found['similar'])],
        ]);
    }

    public function decide(Request $request, AiJob $job, ProposalApplier $applier): JsonResponse
    {
        $data = $request->validate([
            'accept' => ['present', 'array', 'max:30'], 'accept.*' => ['string', 'max:40'],
            'refuse' => ['present', 'array', 'max:30'], 'refuse.*' => ['string', 'max:40'],
            'replace' => ['sometimes', 'array', 'max:30'], 'replace.*' => ['string', 'size:64'],
        ]);

        return response()->json($applier->decide($job, array_values(array_unique($data['accept'])), array_values(array_unique($data['refuse'])), $data['replace'] ?? []));
    }

    /** Validation du visuel exact de la demande (empreinte vue dans la revue) : il devient la photo principale. */
    public function approveVisual(Request $request, AiJob $job): JsonResponse
    {
        $data = $request->validate(['source' => ['required', 'string', 'size:64']]);
        VisualProposal::approve($job, $data['source']);
        AuditLog::record('ai.visual_approved', $job->bottle, ['job' => $job->uuid]);

        return response()->json(['ok' => true]);
    }

    /** Refus du visuel exact de la demande : ses trois tailles sont supprimées ; les autres visuels restent. */
    public function refuseVisual(Request $request, AiJob $job): JsonResponse
    {
        $data = $request->validate(['source' => ['required', 'string', 'size:64']]);
        VisualProposal::refuse($job, $data['source']);
        AuditLog::record('ai.visual_refused', $job->bottle, ['job' => $job->uuid]);

        return response()->json(['ok' => true]);
    }

    /**
     * Sortie explicite de la simulation : refusée tant qu'un champ garde sa valeur simulée.
     * Les provenances et la source fictives, et les visuels simulés, sont alors retirés ;
     * la fiche redevient un brouillon photo ordinaire, publiable par le parcours habituel.
     */
    public function leaveSimulation(Bottle $bottle): JsonResponse
    {
        $removed = DB::transaction(function () use ($bottle) {
            $bottle = Bottle::query()->whereKey($bottle->id)->lockForUpdate()->firstOrFail();
            if ($bottle->draft_source !== Bottle::DRAFT_SIMULATION) {
                throw ValidationException::withMessages(['bottle' => 'Cette fiche ne contient pas de données simulées.']);
            }
            // Preuve durable : les provenances « SIMULÉE » (sauvegardées et restaurées avec la fiche).
            // Chaque champ marqué doit avoir sa proposition simulée acceptée (file IA, vidée par une
            // restauration) pour vérifier que sa valeur a été remplacée ; sans preuve, la fiche reste
            // définitivement privée.
            $marked = FieldProvenance::query()->where('bottle_id', $bottle->id)->where('note', ProposalApplier::SIMULATION_NOTE)->pluck('field')
                ->map(fn (string $f) => Str::after($f, '.'))->unique()->values();
            $accepted = AiProposal::query()->where('bottle_id', $bottle->id)->where('status', 'acceptee')
                ->whereHas('job', fn ($q) => $q->where('provider', SimulatedProvider::NAME))->get()->groupBy('field');
            $unproven = $marked->reject(fn (string $f) => $accepted->has($f))->all();
            if ($unproven) {
                throw ValidationException::withMessages(['bottle' => 'Valeurs simulées sans preuve de remplacement ('.implode(', ', $unproven).', file IA effacée par une restauration) : cette fiche reste privée ; recréez une fiche réelle.']);
            }
            $still = $marked->filter(fn (string $f) => $accepted->get($f)->contains(
                fn (AiProposal $p) => AuditRules::clean((string) $bottle->getAttribute($f)) === AuditRules::clean((string) $p->value) || (is_numeric($p->value) && is_numeric($bottle->getAttribute($f)) && (float) $bottle->getAttribute($f) === (float) $p->value)
            ))->values()->all();
            if ($still) {
                throw ValidationException::withMessages(['bottle' => 'Valeurs encore simulées à remplacer : '.implode(', ', $still).'.']);
            }
            FieldProvenance::query()->where('bottle_id', $bottle->id)->where('note', ProposalApplier::SIMULATION_NOTE)->delete();
            Source::query()->where('bottle_id', $bottle->id)->where('title', ProposalApplier::SIMULATION_SOURCE)->delete();
            $simulated = Media::query()->where('bottle_id', $bottle->id)->where('processing->engine', SimulatedProvider::NAME)->get();
            Media::query()->whereIn('id', $simulated->pluck('id'))->delete();
            // Photo principale rendue à la dernière photo réelle visible, s'il n'y en a plus.
            if (! Media::query()->where('bottle_id', $bottle->id)->where('is_primary', true)->where('guest_visible', true)->exists()) {
                $latest = Media::query()->where('bottle_id', $bottle->id)->where('kind', 'harmonized')->where('guest_visible', true)->latest('id')->value('source_sha256');
                $q = Media::query()->where('bottle_id', $bottle->id)->where('kind', 'harmonized')->where('guest_visible', true);
                $latest !== null ? $q->where('source_sha256', $latest)->update(['is_primary' => true]) : $q->latest('id')->limit(3)->update(['is_primary' => true]);
            }
            $bottle->forceFill(['draft_source' => Bottle::DRAFT_PHOTO])->save();

            return $simulated->pluck('path');
        });
        VisualProposal::afterCommitDelete($removed);
        AuditLog::record('ai.simulation_left', $bottle);

        return response()->json(['ok' => true]);
    }

    public function launch(Request $request): JsonResponse
    {
        // `jobs` : seulement les demandes nées de ce geste ; `bottle` : celles d'une fiche ; sinon, l'envoi global du contrôle qualité.
        $data = $request->validate(['bottle' => ['nullable', 'uuid'], 'jobs' => ['sometimes', 'required', 'array', 'min:1', 'max:10'], 'jobs.*' => ['required', 'uuid', 'distinct']]);
        $only = isset($data['bottle']) ? Bottle::query()->where('uuid', $data['bottle'])->firstOrFail() : null;
        try {
            $result = $this->dispatcher->launch($only, isset($data['jobs']) ? array_values($data['jobs']) : null);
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
        $data = $request->validate([
            'actual_cost_chf' => ['required', 'numeric', 'min:0', 'max:1000'],
            'final_invoice' => ['sometimes', 'boolean'],
        ]);
        DB::transaction(function () use ($job, $data) {
            $fresh = AiJob::query()->whereKey($job->id)->lockForUpdate()->firstOrFail();
            // Réduire un engagement exige une facture définitive confirmée, sur une demande close :
            // ni l'annulation ni un changement de statut ne prouvent le coût final.
            if ((float) $data['actual_cost_chf'] < AiLedger::totalFor($fresh)) {
                if (in_array($fresh->status, AiJob::OPEN, true)) {
                    throw ValidationException::withMessages(['actual_cost_chf' => 'Demande encore ouverte : le coût engagé ne peut pas être réduit avant sa clôture.']);
                }
                if (! ($data['final_invoice'] ?? false)) {
                    throw ValidationException::withMessages(['final_invoice' => 'Réduire le coût engagé exige de confirmer une facture définitive.']);
                }
            }
            $job->forceFill(['actual_cost_chf' => $data['actual_cost_chf']])->save();
            AiLedger::actual($fresh, (float) $data['actual_cost_chf']);
        });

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
