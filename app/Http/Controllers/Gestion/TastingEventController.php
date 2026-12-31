<?php

namespace App\Http\Controllers\Gestion;

use App\Http\Controllers\Controller;
use App\Http\Resources\AdminBottleResource;
use App\Models\AuditLog;
use App\Models\Bottle;
use App\Models\Category;
use App\Models\Guest;
use App\Models\TastingEvent;
use App\Models\TastingEventBottle;
use App\Models\TastingEventDevice;
use App\Models\TastingEventParticipant;
use App\Services\CardAccess;
use App\Services\QrCode;
use App\Support\Perceptions;
use App\Tasting\GroupTaste;
use App\Tasting\Participation;
use App\Tasting\RouteSuggester;
use App\Tasting\TastingResults;
use App\Tasting\TastingSheet;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Dégustations organisées, côté gestion (lot 6e-1, CDC v0.17 §6) : événement, sélection ordonnée
 * de références disponibles, mode et révélation. Administrateur avec TOTP confirmé. Lot 6e-2 : lien
 * de participation, résultats du groupe et invariant de fin (une dégustation terminée ne se rouvre
 * pas et ne remasque rien).
 */
class TastingEventController extends Controller
{
    public function __construct(private readonly Participation $participation) {}

    public function index(): JsonResponse
    {
        $events = TastingEvent::query()->withCount(['items', 'devices', 'participants as joined_count' => fn ($q) => $q->joined()])
            ->orderByRaw('held_on IS NULL')->orderByDesc('held_on')->orderByDesc('id')->get();

        return response()->json([
            'events' => $events->map(fn (TastingEvent $e) => $this->summary($e) + ['bottles' => $e->items_count, 'participants' => $e->joined_count + $e->devices_count])->values(),
            // Références sélectionnables : disponibles et validées (pas de brouillon).
            'available' => Bottle::query()->where('status', Bottle::STATUS_AVAILABLE)->whereNull('draft_source')
                ->with(['category:id,name', 'media'])->orderBy('name')->get(['id', 'uuid', 'name', 'category_id'])
                ->map(fn (Bottle $b) => ['id' => $b->uuid, 'name' => $b->name, 'category' => $b->category?->name, 'thumb' => AdminBottleResource::thumb($b)])->values(),
            // Catégories réellement disponibles, pour composer un parcours.
            'categories' => Category::query()->withCount(['bottles' => fn ($q) => $q->where('status', Bottle::STATUS_AVAILABLE)->whereNull('draft_source')])->orderBy('sort_order')->get()
                ->where('bottles_count', '>', 0)->map(fn (Category $c) => ['key' => $c->slug, 'label' => $c->name, 'count' => $c->bottles_count])->values(),
            'modes' => TastingEvent::MODES,
            'levels' => TastingEvent::LEVELS,
            'max_bottles' => TastingEvent::MAX_BOTTLES,
            // Invités ayant Mon carnet, à choisir ou non ; « profil » : actif et partagé avec les hôtes.
            'guests' => Guest::query()->with('profile')->orderBy('first_name')->orderBy('email')->get()
                ->map(fn (Guest $g) => ['id' => $g->uuid, 'name' => $g->hostName(), 'profile' => (bool) ($g->profile?->enabled && $g->profile->shared)])->values(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);
        $guests = $this->chosenGuests($request);

        return DB::transaction(function () use ($data, $guests) {
            $event = TastingEvent::query()->create(['uuid' => (string) Str::uuid()] + $data);
            $this->inviteAll($event, $guests);
            AuditLog::record('tasting_event.created', $event);

            return response()->json(['event' => $this->present($event->refresh())], 201);
        });
    }

    public function show(TastingEvent $event): JsonResponse
    {
        return response()->json(['event' => $this->present($event)]);
    }

    public function update(Request $request, TastingEvent $event): JsonResponse
    {
        $data = $this->validated($request, true);

        // Revue 1/2 de la PR 76 : même verrou que l'ajout et le parcours, conditions relues après acquisition.
        return DB::transaction(function () use ($event, $data) {
            $event = TastingEvent::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();
            // Revue ChatGPT de la PR 56 : une dégustation terminée reste terminée, dans son mode, pour l'historique.
            if ($event->isFinished() && ($data['status'] !== 'terminee' || $data['mode'] !== $event->mode)) {
                throw ValidationException::withMessages(['status' => 'Dégustation terminée : elle ne peut être ni rouverte ni changée de mode.']);
            }
            $starting = $event->status === 'brouillon' && $data['status'] === 'en_cours';
            $ending = ! $event->isFinished() && $data['status'] === 'terminee';
            $ending && $this->participation->markServed($event);
            $event->update($data + ($ending ? ['service_tracked' => true] : []));
            // Début : les invités arrivent sur le premier verre. Ce n'est pas encore un geste de l'hôte : rien n'est servi.
            if ($starting && $event->currentGlass($event->items()->get()) === null) {
                $event->items()->first()?->update(['current_at' => now()]);
            }
            if ($event->isFinished()) {
                // Plus de participation possible : les liens sont révoqués.
                $event->links()->active()->update(['revoked_at' => now()]);
            }
            // Fin de l'événement : tout est dévoilé, l'historique reste lisible.
            if ($event->status === 'terminee') {
                $event->items()->whereNull('revealed_at')->update(['revealed_at' => now()]);
            } else {
                // Mode rendu aveugle en cours de route : ce qui n'est pas dévoilé quitte les carnets.
                $event->items()->get()->reject(fn (TastingEventBottle $i) => $event->isRevealed($i))->each(fn (TastingEventBottle $i) => $this->participation->withdraw($i));
            }
            $this->participation->fillNotebooks($event);
            AuditLog::record('tasting_event.updated', $event);

            return response()->json(['event' => $this->present($event->refresh())]);
        });
    }

    public function destroy(TastingEvent $event): JsonResponse
    {
        AuditLog::record('tasting_event.deleted', null, ['title' => $event->title]);
        $event->delete();

        return response()->json(['deleted' => true]);
    }

    /**
     * Reprend une configuration (décision 0068) : réglages et références encore disponibles, dans leur ordre. Ni date,
     * ni participants, avis, QR, accès, révélation ou résultats : la copie est un brouillon neuf.
     */
    public function duplicate(TastingEvent $event): JsonResponse
    {
        return DB::transaction(function () use ($event) {
            $copy = TastingEvent::query()->create([
                'uuid' => (string) Str::uuid(), 'title' => Str::limit($event->title, 110, '').' (copie)', 'status' => 'brouillon',
            ] + $event->only(['theme', 'level', 'mode', 'notes']));
            $kept = $event->items()->with('bottle')->get()->filter(fn (TastingEventBottle $i) => $i->bottle?->status === Bottle::STATUS_AVAILABLE && $i->bottle->draft_source === null)->values();
            foreach ($kept as $i => $item) {
                $copy->items()->create(['bottle_id' => $item->bottle_id, 'bottle_name' => $item->bottle->name, 'position' => $i + 1]);
            }
            AuditLog::record('tasting_event.duplicated', $copy, ['from' => $event->uuid]);

            return response()->json(['event' => $this->present($copy->refresh()), 'left_out' => $event->items()->count() - $kept->count()], 201);
        });
    }

    public function addBottle(Request $request, TastingEvent $event): JsonResponse
    {
        $data = $request->validate(['bottle' => ['required', 'uuid']]);

        return DB::transaction(function () use ($event, $data) {
            $event = TastingEvent::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();
            $this->editable($event);
            $bottle = Bottle::query()->where('uuid', $data['bottle'])->where('status', Bottle::STATUS_AVAILABLE)->whereNull('draft_source')->first();
            if (! $bottle) {
                throw ValidationException::withMessages(['bottle' => 'Seule une référence disponible et validée peut être ajoutée.']);
            }
            if ($event->items()->where('bottle_id', $bottle->id)->exists()) {
                throw ValidationException::withMessages(['bottle' => 'Cette référence fait déjà partie de la dégustation.']);
            }
            if ($event->items()->count() >= TastingEvent::MAX_BOTTLES) {
                throw ValidationException::withMessages(['bottle' => 'Au plus '.TastingEvent::MAX_BOTTLES.' références par dégustation.']);
            }
            $event->items()->create([
                'bottle_id' => $bottle->id, 'bottle_name' => $bottle->name,
                'position' => (int) $event->items()->max('position') + 1,
            ]);
            $this->participation->fillNotebooks($event);

            return response()->json(['event' => $this->present($event)], 201);
        });
    }

    /** Parcours proposé (lot 9F, décision 0053) : lecture seule, rien n'est écrit. */
    public function proposeRoute(Request $request, TastingEvent $event): JsonResponse
    {
        $data = $request->validate([
            'nombre' => ['nullable', 'integer', 'between:'.RouteSuggester::MIN.','.RouteSuggester::MAX],
            'categorie' => ['nullable', 'string', Rule::exists('categories', 'slug')],
            // Tenir compte ou non des profils partagés des invités choisis (décision 0063).
            'profils' => ['nullable', 'boolean'],
        ]);
        $tastes = ($data['profils'] ?? false) ? GroupTaste::of($event) : null;

        return response()->json(RouteSuggester::suggest($event, (int) ($data['nombre'] ?? 5), $data['categorie'] ?? null, $tastes));
    }

    /**
     * Applique le parcours vu par l'hôte, dans son ordre : seulement sur une dégustation modifiable et encore
     * vide (aucun écrasement d'une sélection existante), avec des références toutes autorisées.
     */
    public function applyRoute(Request $request, TastingEvent $event): JsonResponse
    {
        $data = $request->validate([
            'categorie' => ['nullable', 'string', Rule::exists('categories', 'slug')],
            'bottles' => ['required', 'array', 'min:'.($request->filled('categorie') ? 1 : RouteSuggester::MIN), 'max:'.RouteSuggester::MAX],
            'bottles.*' => ['required', 'uuid', 'distinct'],
        ]);

        return DB::transaction(function () use ($event, $data) {
            $event = TastingEvent::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();
            $this->editable($event);
            if ($event->items()->exists()) {
                return response()->json(['code' => 'parcours_existant', 'message' => 'La dégustation a déjà une sélection : elle est conservée. Retirez-la d’abord pour appliquer un parcours.'], 409);
            }
            $bottles = RouteSuggester::authorised($data['categorie'] ?? null)->whereIn('uuid', $data['bottles'])->get()->keyBy('uuid');
            if ($bottles->count() !== count($data['bottles'])) {
                throw ValidationException::withMessages(['bottles' => 'Ce parcours n’est plus valable : une référence n’est plus disponible, ou n’est pas de la catégorie choisie. Proposez-en un nouveau.']);
            }
            foreach (array_values($data['bottles']) as $i => $uuid) {
                $b = $bottles[$uuid];
                $event->items()->create(['bottle_id' => $b->id, 'bottle_name' => $b->name, 'position' => $i + 1]);
            }
            $this->participation->fillNotebooks($event);
            AuditLog::record('tasting_event.route_applied', null, ['event' => $event->uuid, 'bottles' => count($data['bottles'])]);

            return response()->json(['event' => $this->present($event)], 201);
        });
    }

    public function removeBottle(TastingEvent $event, int $item): JsonResponse
    {
        return DB::transaction(function () use ($event, $item) {
            $event = TastingEvent::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();
            $this->editable($event);
            $model = $this->item($event, $item);
            $this->participation->withdraw($model);
            $model->delete();
            $this->renumber($event, $event->items()->pluck('id')->all());

            return response()->json(['event' => $this->present($event)]);
        });
    }

    /** Nouvel ordre : la liste exacte des références de l'événement. */
    public function reorder(Request $request, TastingEvent $event): JsonResponse
    {
        $data = $request->validate(['order' => ['required', 'array'], 'order.*' => ['integer']]);

        return DB::transaction(fn () => $this->reorderLocked(TastingEvent::query()->whereKey($event->id)->lockForUpdate()->firstOrFail(), $data));
    }

    /** @param  array{order: list<int>}  $data */
    private function reorderLocked(TastingEvent $event, array $data): JsonResponse
    {
        $this->editable($event);
        $current = $event->items()->pluck('id')->sort()->values()->all();
        $wanted = collect($data['order'])->map(fn ($v) => (int) $v);
        if ($wanted->sort()->values()->all() !== $current) {
            throw ValidationException::withMessages(['order' => 'L’ordre doit reprendre chaque référence de la dégustation une seule fois.']);
        }
        $this->renumber($event, $wanted->all());

        return response()->json(['event' => $this->present($event)]);
    }

    /** Révèle ou masque une référence (modes à l'aveugle et à révélation progressive). */
    public function reveal(Request $request, TastingEvent $event, int $item): JsonResponse
    {
        $data = $request->validate(['revealed' => ['required', 'boolean']]);
        if ($event->isFinished()) {
            throw ValidationException::withMessages(['revealed' => 'Dégustation terminée : toutes les références restent dévoilées.']);
        }
        if ($event->mode === TastingEvent::MODE_CLASSIC) {
            throw ValidationException::withMessages(['revealed' => 'Mode classique : toutes les références sont visibles.']);
        }
        DB::transaction(function () use ($event, $item, $data) {
            $event = TastingEvent::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();
            $model = $this->item($event, $item);
            $model->update(['revealed_at' => $data['revealed'] ? now() : null]);
            $data['revealed'] ? $this->participation->fillNotebooks($event) : $this->participation->withdraw($model);
        });

        return response()->json(['event' => $this->present($event)]);
    }

    /** Verre en cours sur l'écran des invités (décision 0069). Ne dévoile rien et ne ferme aucun verre précédent. */
    public function step(Request $request, TastingEvent $event): JsonResponse
    {
        $data = $request->validate(['item' => ['required', 'integer']]);

        return DB::transaction(function () use ($event, $data) {
            $event = TastingEvent::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();
            if ($event->status !== 'en_cours') {
                throw ValidationException::withMessages(['item' => 'La dégustation n’est pas en cours.']);
            }
            self::setCurrent($event, $this->item($event, $data['item']));

            return response()->json(['event' => $this->present($event)]);
        });
    }

    private static function setCurrent(TastingEvent $event, TastingEventBottle $item): void
    {
        // Verre quitté et verre choisi : servis tous les deux, une fois pour toutes. Un verre sauté ne l'est pas.
        $event->items()->whereNull('served_at')->where(fn ($q) => $q->whereNotNull('current_at')->orWhere('id', $item->id))->update(['served_at' => now()]);
        $event->items()->update(['current_at' => null]);
        $item->update(['current_at' => now()]);
    }

    /** Montre ou retire les résultats du groupe aux invités ; l'hôte les voit toujours. */
    public function showResults(Request $request, TastingEvent $event): JsonResponse
    {
        $data = $request->validate(['shown' => ['required', 'boolean']]);
        if ($event->status === 'brouillon') {
            throw ValidationException::withMessages(['shown' => 'La dégustation n’a pas encore commencé.']);
        }
        $event->update(['results_shown' => $data['shown']]);

        return response()->json(['event' => $this->present($event)]);
    }

    /** Révélation progressive : dévoile la prochaine référence dans l'ordre. */
    public function revealNext(TastingEvent $event): JsonResponse
    {
        if ($event->mode === TastingEvent::MODE_CLASSIC) {
            throw ValidationException::withMessages(['revealed' => 'Mode classique : toutes les références sont visibles.']);
        }
        $next = $event->items()->whereNull('revealed_at')->first();
        if (! $next) {
            throw ValidationException::withMessages(['revealed' => 'Toutes les références sont déjà dévoilées.']);
        }
        $next->update(['revealed_at' => now()]);
        $this->participation->fillNotebooks($event);

        return response()->json(['event' => $this->present($event)]);
    }

    /**
     * Nouveau lien de participation (lot 6e-2) : les précédents sont révoqués. L'URL et le QR ne
     * sont montrés qu'une fois ; seule l'empreinte du jeton est conservée (table jamais exportée).
     */
    public function createLink(TastingEvent $event, QrCode $qr): JsonResponse
    {
        $this->editable($event);
        if ($event->access_closed_at !== null) {
            throw ValidationException::withMessages(['event' => 'Accès coupé : rétablissez-le avant de créer un QR.']);
        }
        $token = CardAccess::newRandomToken();
        $event->links()->active()->update(['revoked_at' => now()]);
        $event->links()->create(['token_hash' => CardAccess::hash($token)]);
        AuditLog::record('tasting_event.link_created', $event);
        $url = rtrim((string) config('app.url'), '/').'/#degustation='.$token;

        return response()->json(['url' => $url, 'qr' => $qr->svg($url), 'event' => $this->present($event)], 201);
    }

    /** Ajoute des invités ayant Mon carnet : ils retrouvent la dégustation dans leur carnet, sans e-mail ni QR. */
    public function invite(Request $request, TastingEvent $event): JsonResponse
    {
        $guests = $this->chosenGuests($request, true);

        return DB::transaction(function () use ($event, $guests) {
            $event = TastingEvent::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();
            $this->editable($event);
            $this->inviteAll($event, $guests);

            return response()->json(['event' => $this->present($event)], 201);
        });
    }

    /** Coupe ou rétablit l'accès d'une personne ; une invitation jamais ouverte est simplement retirée. */
    public function participantAccess(Request $request, TastingEvent $event, int $participant): JsonResponse
    {
        $data = $request->validate(['open' => ['required', 'boolean']]);
        $model = $event->participants()->whereKey($participant)->firstOrFail();
        if (! $data['open'] && $model->pending) {
            $model->delete();

            return $this->accessChanged($event, false);
        }

        return $this->setAccess($event, $model, $data['open']);
    }

    /** Même geste pour un appareil sans compte. */
    public function deviceAccess(Request $request, TastingEvent $event, int $device): JsonResponse
    {
        $data = $request->validate(['open' => ['required', 'boolean']]);

        return $this->setAccess($event, $event->devices()->whereKey($device)->firstOrFail(), $data['open']);
    }

    private function setAccess(TastingEvent $event, TastingEventParticipant|TastingEventDevice $model, bool $open): JsonResponse
    {
        $model->forceFill(['revoked_at' => $open ? null : ($model->revoked_at ?? now())])->save();
        // Accès rétabli après la fin : le carnet reçoit les verres qu'il attendait.
        $open && $this->participation->fillNotebooks($event);

        return $this->accessChanged($event, $open);
    }

    private function accessChanged(TastingEvent $event, bool $open): JsonResponse
    {
        AuditLog::record($open ? 'tasting_event.participant_restored' : 'tasting_event.participant_revoked', $event);

        return response()->json(['event' => $this->present($event)]);
    }

    /** Coupe ou rétablit l'accès de tous. La coupure révoque aussi le QR : en rouvrir l'accès en demande un nouveau. */
    public function access(Request $request, TastingEvent $event): JsonResponse
    {
        $data = $request->validate(['open' => ['required', 'boolean']]);

        return DB::transaction(function () use ($event, $data) {
            $event = TastingEvent::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();
            $event->forceFill(['access_closed_at' => $data['open'] ? null : ($event->access_closed_at ?? now())])->save();
            if (! $data['open']) {
                $event->links()->active()->update(['revoked_at' => now()]);
            }
            $this->participation->fillNotebooks($event);
            AuditLog::record($data['open'] ? 'tasting_event.access_opened' : 'tasting_event.access_closed', $event);

            return response()->json(['event' => $this->present($event)]);
        });
    }

    /** @return Collection<int, Guest> */
    private function chosenGuests(Request $request, bool $required = false): Collection
    {
        $data = $request->validate([
            'guests' => [$required ? 'required' : 'sometimes', 'array', 'max:60'],
            'guests.*' => ['required', 'uuid', 'distinct'],
        ]);
        $wanted = $data['guests'] ?? [];
        $guests = $wanted === [] ? new Collection : Guest::query()->whereIn('uuid', $wanted)->get();
        if ($guests->count() !== count($wanted)) {
            throw ValidationException::withMessages(['guests' => 'Un de ces invités n’a plus de carnet : actualisez la page.']);
        }

        return $guests;
    }

    /** @param  Collection<int, Guest>  $guests */
    private function inviteAll(TastingEvent $event, Collection $guests): void
    {
        foreach ($guests as $guest) {
            // Déjà participant : rien ne change, un accès coupé le reste.
            $event->participants()->firstOrCreate(['guest_id' => $guest->id], ['pending' => true, 'joined_at' => now()]);
        }
    }

    public function revokeLink(TastingEvent $event): JsonResponse
    {
        $event->links()->active()->update(['revoked_at' => now()]);
        AuditLog::record('tasting_event.link_revoked', $event);

        return response()->json(['event' => $this->present($event)]);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, bool $update = false): array
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:120'],
            'held_on' => ['nullable', 'date'],
            'theme' => ['nullable', 'string', 'max:300'],
            'level' => ['nullable', Rule::in(TastingEvent::LEVELS)],
            'mode' => ['required', Rule::in(TastingEvent::MODES)],
            'notes' => ['nullable', 'string', 'max:5000'],
            'status' => [$update ? 'required' : 'prohibited', Rule::in(TastingEvent::STATUSES)],
        ]);
        $data['title'] = trim($data['title']);

        return $data;
    }

    private function editable(TastingEvent $event): void
    {
        if ($event->status === 'terminee') {
            throw ValidationException::withMessages(['event' => 'Dégustation terminée : sa sélection est conservée telle quelle.']);
        }
    }

    private function item(TastingEvent $event, int $id): TastingEventBottle
    {
        return $event->items()->whereKey($id)->firstOrFail();
    }

    /** @param  list<int>  $ids */
    private function renumber(TastingEvent $event, array $ids): void
    {
        foreach (array_values($ids) as $i => $id) {
            TastingEventBottle::query()->whereKey($id)->where('tasting_event_id', $event->id)->update(['position' => $i + 1]);
        }
    }

    /** @return array<string, mixed> */
    private function summary(TastingEvent $e): array
    {
        return [
            'id' => $e->uuid, 'title' => $e->title, 'held_on' => $e->held_on?->toDateString(), 'theme' => $e->theme,
            'level' => $e->level, 'mode' => $e->mode, 'status' => $e->status, 'notes' => $e->notes,
            'created_at' => $e->created_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    private function present(TastingEvent $e): array
    {
        $items = $e->items()->with('bottle.category:id,name', 'bottle.media', 'ratings', 'deviceRatings')->get();
        $current = $e->currentGlass($items);
        $people = $e->participants()->joined()->count() + $e->devices()->count();

        return $this->summary($e) + [
            'participants' => $people,
            'results_shown' => $e->showsResults(),
            'axes' => Perceptions::axes(),
            // Verre en cours, avec sa fiche pour l'hôte, dévoilé ou non.
            'current' => $current?->id,
            'sheet' => $current?->bottle ? TastingSheet::of($current->bottle) : null,
            'access_open' => $e->access_closed_at === null,
            'people' => $this->people($e),
            'link_active' => $e->links()->active()->exists(),
            'items' => $items->map(fn (TastingEventBottle $i) => [
                'item' => $i->id, 'position' => $i->position, 'name' => $i->bottle_name,
                'bottle' => $i->bottle?->uuid, 'category' => $i->bottle?->category?->name,
                'thumb' => $i->bottle ? AdminBottleResource::thumb($i->bottle) : null,
                'finished' => $i->bottle ? $i->bottle->status !== Bottle::STATUS_AVAILABLE : null,
                'revealed' => $e->isRevealed($i),
                // Appréciations des invités, distinctes de celles de Lionel ; commentaires sans nom.
                'results' => TastingResults::of($i, $people),
                // Participants qui en ont fini avec ce verre : avis donné, ou verre non goûté. Un nombre, jamais des noms.
                'answered' => $i->ratings->toBase()->merge($i->deviceRatings)->filter(fn ($r) => $r->hasOpinion() || $r->kept_out)->count(),
            ])->values(),
        ];
    }

    /**
     * Personnes admises ou invitées, sans leurs appréciations : celles-ci restent groupées et sans nom.
     *
     * @return list<array<string, mixed>>
     */
    private function people(TastingEvent $e): array
    {
        $accounts = $e->participants()->with('guest')->orderBy('id')->get()->map(fn (TastingEventParticipant $p) => [
            'id' => $p->id, 'name' => $p->guest->hostName(), 'account' => true, 'guest' => $p->guest->uuid,
            'joined' => ! $p->pending, 'open' => $p->revoked_at === null,
        ]);
        $devices = $e->devices()->orderBy('id')->get()->values()->map(fn (TastingEventDevice $d, int $i) => [
            'id' => $d->id, 'name' => $d->display_name ?? 'Invité '.($i + 1), 'account' => false, 'guest' => null,
            'joined' => true, 'open' => $d->revoked_at === null,
        ]);

        return [...$accounts, ...$devices];
    }
}
