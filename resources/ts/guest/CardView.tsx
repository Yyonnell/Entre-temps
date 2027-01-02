import { useDeferredValue, useEffect, useMemo, useRef, useState, type ReactNode } from 'react';
import { Icon } from '../shared/Icon';
import { AROMA_ICONS } from './aromas';
import {
  ABV_LABELS,
  activeCount,
  activeCriteria,
  AGE_LABELS,
  applyFilters,
  availableOptions,
  EMPTY_FILTERS,
  pruneFilters,
  sortBottles,
  type Filters,
  type SortKey,
} from './filters';
import { longestWord } from './names';
import { photoLoaded } from './photo';
import { loadRecent, loadView, saveView, type ViewMode } from './prefs';
import { buildSynonyms, indexBottle, search } from './search';
import type { Catalog, PublicBottle } from './types';

interface Props {
  catalog: Catalog;
  onOpen: (id: string, ids: string[]) => void;
  /** Comparateur : mode sélection et références choisies (absent = pas de comparateur). */
  compare?: { selecting: boolean; selected: string[]; onToggle: (id: string) => void };
  /** Change quand une fiche est consultée (relecture des dernières fiches) ; absent : pas de dernières fiches. */
  recentVersion?: number;
  /** « Ma carte » des hôtes : titre, filtre de statut et mention sous chaque bouteille. Jamais côté invité. */
  hosts?: { heading: ReactNode; filter: ReactNode; note: (b: PublicBottle) => ReactNode };
  /** Recherche, filtres et tri retrouvés quand la vue est recréée ; en mémoire seulement. */
  memory?: CardMemory;
  /** Favoris et dégustations de l'invité. */
  mine?: MyCard;
}

export type Scope = 'all' | 'favorites' | 'tasted';

/** Ce qui appartient à l'invité (son carnet, ou son appareil sans compte) : jamais dans le catalogue, jamais d'un autre carnet. */
export interface MyCard {
  scope: Scope;
  onScope: (s: Scope) => void;
  /** Favori par bouteille : repère à retirer. */
  favorites: Map<string, string>;
  /** Bouteilles dégustées ; moyenne de ses notes, null sans note. */
  tasted: Map<string, number | null>;
  /** Favoris dont la bouteille n'est plus à la carte. */
  retired: { id: string; name: string; state: string | null }[];
  onRemove: (favorite: string) => void;
  busy: boolean;
  error: string | null;
}

export interface CardMemory {
  query: string;
  filters: Filters;
  sort: SortKey;
}

const SCOPES: Record<Scope, string> = { all: 'Toutes', favorites: 'Mes favoris', tasted: 'Mes bouteilles dégustées' };

const SORT_LABELS: Record<SortKey, string> = { name: 'Nom (A à Z)', category: 'Catégorie', recent: 'Ajouts récents' };

function toggle(list: string[], value: string): string[] {
  return list.includes(value) ? list.filter((v) => v !== value) : [...list, value];
}

function Chip({ pressed, onClick, children }: { pressed: boolean; onClick: () => void; children: React.ReactNode }) {
  return (
    <button type="button" className="chip" aria-pressed={pressed} onClick={onClick}>
      {children}
    </button>
  );
}

export function Photo({ bottle, size }: { bottle: PublicBottle; size: 'thumb' | 'list' }) {
  return (
    <span
      // Nouvelle vignette quand la présentation change : sinon l'image déjà chargée resterait cachée sous l'indicateur d'attente.
      key={`${size}-${bottle.photo.thumb}-${bottle.photo.transparent}`}
      className={`${size === 'thumb' ? 'bottle-photo' : 'row-photo'}${bottle.photo.thumb ? ' loading-photo' : ''}${bottle.photo.transparent ? ' cutout' : ''}`}
    >
      {bottle.photo.thumb ? (
        <img src={bottle.photo.thumb} alt="" loading="lazy" decoding="async" onLoad={photoLoaded} onError={photoLoaded} />
      ) : (
        <span aria-hidden="true">◈</span>
      )}
    </span>
  );
}

export function CardView({ catalog, onOpen, recentVersion, compare, hosts, memory, mine }: Props) {
  const [query, setQuery] = useState(memory?.query ?? '');
  const [filters, setFilters] = useState<Filters>(memory?.filters ?? EMPTY_FILTERS);
  const [sort, setSort] = useState<SortKey>(memory?.sort ?? 'name');
  useEffect(() => {
    if (memory) Object.assign(memory, { query, filters, sort });
  }, [memory, query, filters, sort]);
  const [refine, setRefine] = useState(false);
  const [view, setView] = useState<ViewMode>(loadView);
  const deferredQuery = useDeferredValue(query);

  const familyLabels = useMemo(() => Object.fromEntries(catalog.families.map((f) => [f.key, f.label])), [catalog.families]);
  const index = useMemo(() => catalog.bottles.map((b) => indexBottle(b, familyLabels)), [catalog.bottles, familyLabels]);
  const synonyms = useMemo(() => buildSynonyms(catalog.synonyms), [catalog.synonyms]);
  const categoryOrder = useMemo(() => catalog.categories.map((c) => c.key), [catalog.categories]);

  // Une catégorie disparue de la carte (dernière bouteille archivée) n'est plus sélectionnée.
  const category = filters.category && categoryOrder.includes(filters.category) ? filters.category : null;
  const inCategory = useMemo(
    () => (category ? catalog.bottles.filter((b) => b.categoryKey === category) : catalog.bottles),
    [catalog.bottles, category],
  );
  const options = useMemo(() => availableOptions(inCategory), [inCategory]);
  // Jamais de critère actif invisible : seuls les choix affichés pour la catégorie courante s'appliquent.
  const effective = useMemo(() => pruneFilters({ ...filters, category }, options), [filters, category, options]);

  const scope = mine && !compare?.selecting ? mine.scope : 'all';
  const favorites = mine?.favorites;
  const tasted = mine?.tasted;
  const results = useMemo(() => {
    const found = new Set(search(index, deferredQuery, synonyms).map((b) => b.id));
    const filtered = applyFilters(catalog.bottles, effective).filter((b) => found.has(b.id));
    const own = scope === 'all' ? filtered : filtered.filter((b) => (scope === 'favorites' ? favorites : tasted)!.has(b.id));
    return sortBottles(own, sort, categoryOrder);
  }, [index, deferredQuery, synonyms, catalog.bottles, effective, sort, categoryOrder, scope, favorites, tasted]);

  const recent = useMemo(() => {
    if (recentVersion === undefined) return [];
    const byId = new Map(catalog.bottles.map((b) => [b.id, b]));
    return loadRecent()
      .map((id) => byId.get(id))
      .filter((b): b is PublicBottle => b !== undefined);
  }, [catalog.bottles, recentVersion]);

  const extra = activeCount(effective);
  const criteria = activeCriteria(effective, catalog.families, options.styles);
  const pristine = query.trim() === '' && extra === 0 && category === null && scope === 'all';
  const ids = results.map((b) => b.id);

  const reset = () => {
    setQuery('');
    setFilters(EMPTY_FILTERS);
    mine?.onScope('all');
  };
  const changeView = (mode: ViewMode) => {
    setView(mode);
    saveView(mode);
  };
  const set = (patch: Partial<Filters>) => setFilters((f) => ({ ...f, ...patch }));
  const changeCategory = (key: string | null) => {
    const scope = key ? catalog.bottles.filter((b) => b.categoryKey === key) : catalog.bottles;
    setFilters((f) => pruneFilters({ ...f, category: key }, availableOptions(scope)));
  };
  const clearCriteria = () => setFilters({ ...EMPTY_FILTERS, category: filters.category });

  return (
    <>
      <div className="hero">
        {hosts?.heading}
        {!hosts && <h1 className="card-title">
          {compare?.selecting ? (
            <>
              Comparer des <span>bouteilles</span>
            </>
          ) : (
            <>
              La carte des <span>spiritueux</span>
            </>
          )}
        </h1>}
        {compare?.selecting && <p className="muted">Choisis-en 2 à 4, puis sélectionne «&nbsp;Comparer&nbsp;».</p>}
      </div>

      <div className="toolbar" role="search">
        <label className="search">
          <span className="sr-only">Rechercher</span>
          <Icon name="search" className="search-glyph" />
          <input
            type="search"
            value={query}
            onChange={(e) => setQuery(e.target.value)}
            placeholder="Nom, origine, saveur…"
            autoComplete="off"
            enterKeyHint="search"
          />
        </label>
        {hosts?.filter}
        {mine && !compare?.selecting && (
          <div className="scope-row" role="group" aria-label="Ma sélection">
            {(Object.keys(SCOPES) as Scope[]).map((k) => (
              <button key={k} type="button" className="scope" aria-pressed={scope === k} onClick={() => mine.onScope(k)}>
                {SCOPES[k]}
              </button>
            ))}
          </div>
        )}
        <div className="toolbar-row">
          <label className="select">
            <span className="sr-only">Type d’alcool</span>
            <select value={category ?? ''} onChange={(e) => changeCategory(e.target.value || null)}>
              <option value="">Tous les types d’alcool</option>
              {catalog.categories.map((c) => (
                <option key={c.key} value={c.key}>
                  {c.label}
                </option>
              ))}
            </select>
          </label>
          <button type="button" className="btn filters-open" aria-haspopup="dialog" onClick={() => setRefine(true)}>
            <Icon name="settings" />
            Filtres{extra > 0 && <span className="badge">{extra}</span>}
          </button>
        </div>

        {criteria.length > 0 && (
          <div className="criteria" aria-label="Critères actifs">
            {criteria.map((c) => (
              <button key={c.key} type="button" className="criterion" onClick={() => setFilters(c.remove(effective))} aria-label={`Retirer le critère ${c.label}`}>
                {c.label}
                <span aria-hidden="true">×</span>
              </button>
            ))}
            <button type="button" className="link-button" onClick={clearCriteria}>
              Tout effacer
            </button>
          </div>
        )}
      </div>

      {refine && (
        <FilterSheet count={results.length} onClose={() => setRefine(false)} onClear={() => setFilters(EMPTY_FILTERS)}>
            <fieldset>
              <legend>Type d’alcool</legend>
              <div className="chips">
                <Chip pressed={category === null} onClick={() => changeCategory(null)}>
                  Tous
                </Chip>
                {catalog.categories.map((c) => (
                  <Chip key={c.key} pressed={category === c.key} onClick={() => changeCategory(category === c.key ? null : c.key)}>
                    {c.label}
                  </Chip>
                ))}
              </div>
            </fieldset>
            {options.countries.length > 1 && (
              <fieldset>
                <legend>Origine</legend>
                <div className="chips">
                  {options.countries.map((c) => (
                    <Chip key={c} pressed={effective.countries.includes(c)} onClick={() => set({ countries: toggle(effective.countries, c) })}>
                      {c}
                    </Chip>
                  ))}
                </div>
              </fieldset>
            )}
            {options.families.length > 1 && (
              <fieldset>
                <legend>Familles aromatiques</legend>
                <div className="chips">
                  {catalog.families
                    .filter((f) => options.families.includes(f.key))
                    .map((f) => (
                      <Chip key={f.key} pressed={effective.families.includes(f.key)} onClick={() => set({ families: toggle(effective.families, f.key) })}>
                        {AROMA_ICONS[f.key] && <img src={AROMA_ICONS[f.key]} alt="" width={20} height={20} />}
                        {f.label}
                      </Chip>
                    ))}
                </div>
              </fieldset>
            )}
            {options.styles.length > 1 && (
              <fieldset>
                <legend>Style et caractère</legend>
                <div className="chips">
                  {options.styles.map((s) => (
                    <Chip key={s.value} pressed={effective.styles.includes(s.value)} onClick={() => set({ styles: toggle(effective.styles, s.value) })}>
                      {s.label}
                    </Chip>
                  ))}
                </div>
              </fieldset>
            )}
            {options.abv.length > 1 && (
              <fieldset>
                <legend>Degré</legend>
                <div className="chips">
                  {options.abv.map((r) => (
                    <Chip key={r} pressed={effective.abv === r} onClick={() => set({ abv: effective.abv === r ? 'all' : r })}>
                      {ABV_LABELS[r]}
                    </Chip>
                  ))}
                </div>
              </fieldset>
            )}
            {options.ages.length > 1 && (
              <fieldset>
                <legend>Âge</legend>
                <div className="chips">
                  {options.ages.map((k) => (
                    <Chip key={k} pressed={effective.age === k} onClick={() => set({ age: effective.age === k ? 'all' : k })}>
                      {AGE_LABELS[k]}
                    </Chip>
                  ))}
                </div>
              </fieldset>
            )}
        </FilterSheet>
      )}

      {pristine && !compare?.selecting && recent.length > 0 && (
        <section className="recent" aria-labelledby="recentes">
          <h2 id="recentes">Consultées récemment</h2>
          <ul>
            {recent.map((b) => (
              <li key={b.id}>
                <button type="button" onClick={() => onOpen(b.id, recent.map((r) => r.id))}>
                  <Photo bottle={b} size="list" />
                  <span>
                    <strong>{b.name}</strong>
                    <span className="muted small">{[b.category, b.country].filter(Boolean).join(' · ')}</span>
                  </span>
                </button>
              </li>
            ))}
          </ul>
        </section>
      )}

      <div className="results-bar">
        <p role="status" aria-live="polite">
          {scope === 'favorites' ? `${results.length} ${results.length > 1 ? 'favoris' : 'favori'} sur la carte` : `${results.length} ${results.length > 1 ? 'références' : 'référence'}`}
          {scope === 'all' && !pristine && ` sur ${catalog.bottles.length}`}
        </p>
        <label className="sort-select">
          <span className="sr-only">Trier par</span>
          <select value={sort} onChange={(e) => setSort(e.target.value as SortKey)}>
            {(Object.keys(SORT_LABELS) as SortKey[]).map((k) => (
              <option key={k} value={k}>
                {SORT_LABELS[k]}
              </option>
            ))}
          </select>
        </label>
        <div className="view-toggle" role="group" aria-label="Affichage">
          <button type="button" aria-pressed={view === 'gallery'} onClick={() => changeView('gallery')}>
            <Icon name="tiles" />
            Galerie
          </button>
          <button type="button" aria-pressed={view === 'list'} onClick={() => changeView('list')}>
            <Icon name="list" />
            Liste
          </button>
        </div>
      </div>

      {mine?.error && (
        <p className="carnet-error" role="alert">
          {mine.error}
        </p>
      )}
      {results.length === 0 ? (
        <div className="empty">
          <p>
            {scope === 'favorites' && !mine?.favorites.size
              ? 'Aucun favori pour l’instant. Le cœur se trouve sur chaque fiche.'
              : scope === 'tasted' && !mine?.tasted.size
                ? 'Aucune bouteille dégustée pour l’instant. Sur une fiche, sélectionne « J’ai dégusté ».'
                : 'Aucune référence ne correspond à cette recherche.'}
          </p>
          <button type="button" className="btn btn-primary" onClick={reset}>
            Tout afficher
          </button>
        </div>
      ) : (
        <div className={view === 'gallery' ? 'card-grid' : 'card-list'}>
          {results.map((b) => {
            const meta = [b.category, b.country].filter(Boolean).join(' · ');
            const average = tasted?.get(b.id);
            const favorite = favorites?.get(b.id);
            return (
              <article className={compare?.selecting && compare.selected.includes(b.id) ? 'bottle selected' : 'bottle'} key={b.id}>
                <button
                  type="button"
                  className="bottle-open"
                  aria-pressed={compare?.selecting ? compare.selected.includes(b.id) : undefined}
                  aria-label={compare?.selecting ? `Sélectionner ${b.name} pour comparer` : undefined}
                  onClick={() => (compare?.selecting ? compare.onToggle(b.id) : onOpen(b.id, ids))}
                >
                  {compare?.selecting && (
                    <span className="compare-check" aria-hidden="true">
                      {compare.selected.includes(b.id) ? compare.selected.indexOf(b.id) + 1 : '+'}
                    </span>
                  )}
                  <Photo bottle={b} size={view === 'gallery' ? 'thumb' : 'list'} />
                  <span className="bottle-body">
                    {(meta || b.abv !== null) && (
                      <span className="bottle-meta">
                        <span>{meta}</span>
                        {view === 'gallery' && b.abv !== null && <span className="bottle-abv">{String(b.abv).replace('.', ',')} %</span>}
                      </span>
                    )}
                    <span className="bottle-name fit-name" style={longestWord(b.name)}>
                      {b.name}
                    </span>
                    {view === 'gallery' && average !== undefined && average !== null && <span className="my-average">Ma moyenne : {formatAverage(average)}/5</span>}
                    {view === 'gallery' && b.tags.length > 0 && (
                      <span className="tags">
                        {b.tags.slice(0, 3).map((t) => (
                          <span className="tag" key={t}>
                            {t}
                          </span>
                        ))}
                      </span>
                    )}
                    {view === 'list' && (b.abv !== null || typeof average === 'number') && (
                      <span className="row-abv">{[b.abv !== null && `${String(b.abv).replace('.', ',')} %`, typeof average === 'number' && `Ma moyenne : ${formatAverage(average)}/5`].filter(Boolean).join(' · ')}</span>
                    )}
                    {hosts?.note(b)}
                  </span>
                  {view === 'list' && !compare?.selecting && (
                    <span className="chevron" aria-hidden="true">
                      ›
                    </span>
                  )}
                </button>
                {/* Le cœur ne se retire que depuis ses favoris, là où c'est le sujet ; ailleurs il informe. */}
                {favorite !== undefined &&
                  !compare?.selecting &&
                  (scope === 'favorites' ? (
                    <button type="button" className="bottle-heart" disabled={mine?.busy} aria-label={`Retirer ${b.name} de mes favoris`} onClick={() => mine?.onRemove(favorite)}>
                      ♥
                    </button>
                  ) : (
                    <span className="bottle-heart" role="img" aria-label="Dans mes favoris">
                      ♥
                    </span>
                  ))}
              </article>
            );
          })}
        </div>
      )}
      {scope === 'favorites' && mine && mine.retired.length > 0 && (
        <section className="retired" aria-labelledby="favoris-retires">
          <h2 id="favoris-retires">Favoris retirés de la carte</h2>
          <ul>
            {mine.retired.map((f) => (
              <li key={f.id}>
                <span>
                  {f.name}
                  {f.state && <span className="muted small"> · {f.state}</span>}
                </span>
                <button type="button" className="link-button" disabled={mine.busy} aria-label={`Retirer ${f.name} de mes favoris`} onClick={() => mine.onRemove(f.id)}>
                  Retirer des favoris
                </button>
              </li>
            ))}
          </ul>
        </section>
      )}
    </>
  );
}

const formatAverage = (n: number) => n.toLocaleString('fr-CH', { maximumFractionDigits: 1 });

/** Tous les critères sur une page à part ; ils s'appliquent aussitôt, le bouton en annonce le résultat. */
function FilterSheet({ count, onClose, onClear, children }: { count: number; onClose: () => void; onClear: () => void; children: ReactNode }) {
  const sheet = useRef<HTMLDivElement>(null);
  useEffect(() => {
    const opener = document.activeElement;
    const previous = document.body.style.overflow;
    document.body.style.overflow = 'hidden';
    sheet.current?.focus({ preventScroll: true });
    return () => {
      document.body.style.overflow = previous;
      if (opener instanceof HTMLElement) opener.focus({ preventScroll: true });
    };
  }, []);
  useEffect(() => {
    const onKey = (e: KeyboardEvent) => e.key === 'Escape' && onClose();
    window.addEventListener('keydown', onKey);
    return () => window.removeEventListener('keydown', onKey);
  }, [onClose]);
  return (
    <div className="filters-backdrop" onClick={(e) => e.target === e.currentTarget && onClose()}>
      <div className="filters-sheet" role="dialog" aria-modal="true" aria-labelledby="filtres-titre" tabIndex={-1} ref={sheet}>
        <div className="filters-head">
          <h2 id="filtres-titre">Filtres</h2>
          <button type="button" className="round" aria-label="Fermer les filtres" onClick={onClose}>
            ×
          </button>
        </div>
        <div className="filters-body">{children}</div>
        <div className="filters-foot">
          <button type="button" className="btn btn-primary" onClick={onClose}>
            {count === 0 ? 'Aucune référence' : count === 1 ? 'Afficher la référence' : `Afficher les ${count} références`}
          </button>
          <button type="button" className="link-button" onClick={onClear}>
            Tout effacer
          </button>
        </div>
      </div>
    </div>
  );
}
