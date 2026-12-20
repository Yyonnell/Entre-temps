import { useDeferredValue, useMemo, useState } from 'react';
import { AROMA_ICONS } from './aromas';
import { ABV_LABELS, activeCount, applyFilters, availableOptions, EMPTY_FILTERS, sortBottles, type Filters, type SortKey } from './filters';
import { loadRecent, loadView, saveView, type ViewMode } from './prefs';
import { buildSynonyms, indexBottle, search } from './search';
import type { Catalog, PublicBottle } from './types';

interface Props {
  catalog: Catalog;
  onOpen: (id: string, ids: string[]) => void;
  /** Comparateur : mode sélection et références choisies (absent = pas de comparateur). */
  compare?: { selecting: boolean; selected: string[]; onMode: () => void; onToggle: (id: string) => void };
  /** Change quand une fiche est consultée (relecture des dernières fiches). */
  recentVersion: number;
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

function Photo({ bottle, size }: { bottle: PublicBottle; size: 'thumb' | 'list' }) {
  return (
    <span className={size === 'thumb' ? 'bottle-photo' : 'row-photo'}>
      {bottle.photo.thumb ? <img src={bottle.photo.thumb} alt="" loading="lazy" decoding="async" /> : <span aria-hidden="true">◈</span>}
    </span>
  );
}

export function CardView({ catalog, onOpen, recentVersion, compare }: Props) {
  const [query, setQuery] = useState('');
  const [filters, setFilters] = useState<Filters>(EMPTY_FILTERS);
  const [sort, setSort] = useState<SortKey>('name');
  const [refine, setRefine] = useState(false);
  const [view, setView] = useState<ViewMode>(loadView);
  const deferredQuery = useDeferredValue(query);

  const familyLabels = useMemo(() => Object.fromEntries(catalog.families.map((f) => [f.key, f.label])), [catalog.families]);
  const index = useMemo(() => catalog.bottles.map((b) => indexBottle(b, familyLabels)), [catalog.bottles, familyLabels]);
  const synonyms = useMemo(() => buildSynonyms(catalog.synonyms), [catalog.synonyms]);
  const categoryOrder = useMemo(() => catalog.categories.map((c) => c.key), [catalog.categories]);

  // Une catégorie disparue de la carte (dernière bouteille archivée) n'est plus sélectionnée.
  const category = filters.category && categoryOrder.includes(filters.category) ? filters.category : null;
  const effective = { ...filters, category };

  const inCategory = useMemo(
    () => (category ? catalog.bottles.filter((b) => b.categoryKey === category) : catalog.bottles),
    [catalog.bottles, category],
  );
  const options = useMemo(() => availableOptions(inCategory), [inCategory]);

  const results = useMemo(() => {
    const found = new Set(search(index, deferredQuery, synonyms).map((b) => b.id));
    const filtered = applyFilters(catalog.bottles, effective).filter((b) => found.has(b.id));
    return sortBottles(filtered, sort, categoryOrder);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [index, deferredQuery, synonyms, catalog.bottles, category, filters, sort, categoryOrder]);

  const recent = useMemo(() => {
    const byId = new Map(catalog.bottles.map((b) => [b.id, b]));
    return loadRecent()
      .map((id) => byId.get(id))
      .filter((b): b is PublicBottle => b !== undefined);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [catalog.bottles, recentVersion]);

  const extra = activeCount(filters);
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

  return (
    <>
      <div className="hero">
        <h1 className="card-title">
          La carte des <span>spiritueux</span>
        </h1>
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
        <div className="toolbar-row">
          <label className="select">
            <span className="sr-only">Catégorie</span>
            <select value={category ?? ''} onChange={(e) => set({ category: e.target.value || null, styles: [] })}>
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
                    <Chip key={c} pressed={filters.countries.includes(c)} onClick={() => set({ countries: toggle(filters.countries, c) })}>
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
                      <Chip key={f.key} pressed={filters.families.includes(f.key)} onClick={() => set({ families: toggle(filters.families, f.key) })}>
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
                    <Chip key={s.value} pressed={filters.styles.includes(s.value)} onClick={() => set({ styles: toggle(filters.styles, s.value) })}>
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
                    <Chip key={r} pressed={filters.abv === r} onClick={() => set({ abv: filters.abv === r ? 'all' : r })}>
                      {ABV_LABELS[r]}
                    </Chip>
                  ))}
                </div>
              </fieldset>
            )}
            {options.age && (
              <fieldset>
                <legend>Âge</legend>
                <div className="chips">
                  <Chip pressed={filters.age === 'with'} onClick={() => set({ age: filters.age === 'with' ? 'all' : 'with' })}>
                    Avec mention d’âge
                  </Chip>
                  <Chip pressed={filters.age === 'without'} onClick={() => set({ age: filters.age === 'without' ? 'all' : 'without' })}>
                    Sans mention d’âge
                  </Chip>
                </div>
              </fieldset>
            )}
            {extra > 0 && (
              <button type="button" className="link-button" onClick={() => setFilters({ ...EMPTY_FILTERS, category: filters.category })}>
                Effacer les filtres
              </button>
            )}
          </div>
        )}
      </div>

      {pristine && recent.length > 0 && (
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
          {compare && (
            <button type="button" className="btn btn-pill" aria-pressed={compare.selecting} onClick={compare.onMode}>
              ⇄ Comparer
            </button>
          )}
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
                      {compare.selected.includes(b.id) ? '✓' : '+'}
                    </span>
                  )}
                  <Photo bottle={b} size={view === 'gallery' ? 'thumb' : 'list'} />
                  <span className="bottle-body">
                    {meta && <span className="bottle-meta">{meta}</span>}
                    <span className="bottle-name">{b.name}</span>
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
