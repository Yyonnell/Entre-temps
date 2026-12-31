import { useDeferredValue, useEffect, useMemo, useState, type ReactNode } from 'react';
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
}

export interface CardMemory {
  query: string;
  filters: Filters;
  sort: SortKey;
}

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

export function CardView({ catalog, onOpen, recentVersion, compare, hosts, memory }: Props) {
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

  const results = useMemo(() => {
    const found = new Set(search(index, deferredQuery, synonyms).map((b) => b.id));
    const filtered = applyFilters(catalog.bottles, effective).filter((b) => found.has(b.id));
    return sortBottles(filtered, sort, categoryOrder);
  }, [index, deferredQuery, synonyms, catalog.bottles, effective, sort, categoryOrder]);

  const recent = useMemo(() => {
    if (recentVersion === undefined) return [];
    const byId = new Map(catalog.bottles.map((b) => [b.id, b]));
    return loadRecent()
      .map((id) => byId.get(id))
      .filter((b): b is PublicBottle => b !== undefined);
  }, [catalog.bottles, recentVersion]);

  const extra = activeCount(effective);
  const criteria = activeCriteria(effective, catalog.families, options.styles);
  const pristine = query.trim() === '' && extra === 0 && category === null;
  const ids = results.map((b) => b.id);

  const reset = () => {
    setQuery('');
    setFilters(EMPTY_FILTERS);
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
        {compare?.selecting && <p className="muted">Choisis-en 2 à 4, puis sélectionne « Comparer ».</p>}
      </div>

      <div className="toolbar" role="search">
        <label className="search">
          <span className="sr-only">Rechercher</span>
          <span className="search-icon" aria-hidden="true">
            ⌕
          </span>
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
        <div className="toolbar-row">
          <label className="select">
            <span className="sr-only">Catégorie</span>
            <select value={category ?? ''} onChange={(e) => changeCategory(e.target.value || null)}>
              <option value="">Toutes catégories</option>
              {catalog.categories.map((c) => (
                <option key={c.key} value={c.key}>
                  {c.label}
                </option>
              ))}
            </select>
          </label>
          <button type="button" className="btn btn-pill" aria-expanded={refine} aria-controls="affiner" onClick={() => setRefine((r) => !r)}>
            Affiner{extra > 0 && <span className="badge">{extra}</span>}
          </button>
        </div>

        {refine && (
          <div className="refine" id="affiner">
            <fieldset>
              <legend>Trier par</legend>
              <div className="chips">
                {(Object.keys(SORT_LABELS) as SortKey[]).map((k) => (
                  <Chip key={k} pressed={sort === k} onClick={() => setSort(k)}>
                    {SORT_LABELS[k]}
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
          </div>
        )}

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

      {pristine && !compare?.selecting && recent.length > 0 && (
        <section className="recent" aria-labelledby="recentes">
          <h2 id="recentes">Consultées récemment</h2>
          <ul>
            {recent.map((b) => (
              <li key={b.id}>
                <button type="button" onClick={() => onOpen(b.id, recent.map((r) => r.id))}>
                  <Photo bottle={b} size="list" />
                  <span>{b.name}</span>
                </button>
              </li>
            ))}
          </ul>
        </section>
      )}

      <div className="results-bar">
        <p className="muted" role="status" aria-live="polite">
          {results.length} {results.length > 1 ? 'références' : 'référence'}
          {!pristine && ` sur ${catalog.bottles.length}`}
        </p>
        <div className="view-toggle" role="group" aria-label="Affichage">
          <button type="button" className="btn btn-pill" aria-pressed={view === 'gallery'} onClick={() => changeView('gallery')}>
            ▦ Galerie
          </button>
          <button type="button" className="btn btn-pill" aria-pressed={view === 'list'} onClick={() => changeView('list')}>
            ☰ Liste
          </button>
        </div>
      </div>

      {results.length === 0 ? (
        <div className="empty">
          <p>Aucune référence ne correspond à cette recherche.</p>
          <button type="button" className="btn btn-primary" onClick={reset}>
            Tout afficher
          </button>
        </div>
      ) : (
        <div className={view === 'gallery' ? 'card-grid' : 'card-list'}>
          {results.map((b) => {
            const meta = [b.category, b.country].filter(Boolean).join(' · ');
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
                    {meta && <span className="bottle-meta">{meta}</span>}
                    <span className="bottle-name fit-name" style={longestWord(b.name)}>
                      {b.name}
                    </span>
                    {view === 'gallery' && b.tags.length > 0 && (
                      <span className="tags">
                        {b.tags.slice(0, 3).map((t) => (
                          <span className="tag" key={t}>
                            {t}
                          </span>
                        ))}
                      </span>
                    )}
                    {view === 'list' && b.abv !== null && <span className="row-abv">{String(b.abv).replace('.', ',')} %</span>}
                    {hosts?.note(b)}
                  </span>
                </button>
              </article>
            );
          })}
        </div>
      )}
    </>
  );
}
