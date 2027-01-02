import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { Compare } from '../../guest/Compare';
import { CardView, type CardMemory } from '../../guest/CardView';
import { MAX_COMPARE } from '../../guest/compare';
import { EMPTY_FILTERS } from '../../guest/filters';
import { longestWord } from '../../guest/names';
import { normalize } from '../../guest/search';
import { HttpError } from '../../shared/http';
import type { PublicBottle } from '../../guest/types';
import { AdminFiche } from './AdminFiche';
import { RatingPanel } from './RatingPanel';
import { FicheQuality } from '../qualite/FicheQuality';
import { api, explain, uploadCutout, type AdminBottle, type HostCard, type Meta, type Row, type Status } from './api';
import type { HostTastes } from './tastes';
import { backToOrigin, keepsPlace } from '../router';
import { BottleEditor } from './BottleEditor';

interface Toast {
  message: string;
  undo?: () => void;
}

const UNDO_MS = 10_000;

/** Fiches comparées lues par la gestion : mêmes données (notes et commentaires de Lionel) pour chacune. */
async function adminCards(ids: string[]): Promise<PublicBottle[]> {
  return (await Promise.all(ids.map((id) => api.get(id)))).map((r) => r.bottle.card);
}

/**
 * Mandat ergonomie du 27.12 : onglet, recherche et position de la liste sont retrouvés au retour dans la
 * Collection. L'onglet et la position vont dans sessionStorage (même onglet du navigateur). La recherche
 * libre, qui peut contenir une saisie privée, reste en mémoire seulement : elle disparaît au rechargement
 * et à la déconnexion (revue ChatGPT 1/2 de la PR 68, navigateur partagé).
 */
const viewKey = (consult: boolean) => (consult ? 'et.gestion.carte.vue' : 'et.gestion.collection.vue');
let rememberedQuery = '';
/** « Ma carte » : recherche, filtres et tri, en mémoire seulement comme la recherche de la gestion. */
const cardMemory: CardMemory = { query: '', filters: EMPTY_FILTERS, sort: 'name' };
type Scope = Status | 'all';
const SCOPES: Record<Scope, string> = { available: 'Disponibles', finished: 'Terminées', all: 'Toutes' };
interface View {
  status: Scope;
  query: string;
  scrollY: number;
}
function readView(consult: boolean): View | null {
  try {
    const v = JSON.parse(sessionStorage.getItem(viewKey(consult)) ?? 'null') as Partial<View> | null;
    if (!v || (v.status !== 'available' && v.status !== 'finished' && !(consult && v.status === 'all'))) return null;
    // La position ne vaut que pour un retour : depuis un menu ou une tuile, la page s'ouvre en haut.
    return { status: v.status, query: rememberedQuery, scrollY: keepsPlace() ? Number(v.scrollY) || 0 : 0 };
  } catch {
    return null;
  }
}
function saveView(consult: boolean, v: View) {
  try {
    if (!consult) rememberedQuery = v.query.slice(0, 200);
    sessionStorage.setItem(viewKey(consult), JSON.stringify({ status: v.status, scrollY: v.scrollY }));
  } catch {
    // Stockage indisponible : la vue repart simplement de zéro.
  }
}

/**
 * Les bouteilles des hôtes, en deux espaces qui partagent données, fiche, comparaison et saisie (décision 0095) : « Gérer mes
 * bouteilles » (ajout, modification, archivage, actions groupées) et, avec `consult`, « Ma carte » (galerie, filtres et fiches).
 */
export function CollectionPage({ consult = false }: { consult?: boolean }) {
  const [initialView] = useState(() => readView(consult));
  const [status, setStatus] = useState<Scope>(initialView?.status ?? 'available');
  const [rows, setRows] = useState<Row[]>([]);
  const [card, setCard] = useState<HostCard | null>(null);
  const [tastes, setTastes] = useState<HostTastes | null>(null);
  const [counts, setCounts] = useState<Record<Status, number>>({ available: 0, finished: 0 });
  const [meta, setMeta] = useState<Meta | null>(null);
  const [query, setQuery] = useState(initialView?.query ?? '');
  const [selected, setSelected] = useState<string[]>([]);
  const [bulkCategory, setBulkCategory] = useState('');
  // « ?ajouter=1 » (tuile « Ajouter » de l'accueil, lot 7b) ouvre directement la saisie d'une nouvelle bouteille.
  const [editing, setEditing] = useState<string | 'new' | null>(() => (new URLSearchParams(window.location.search).get('ajouter') === '1' ? 'new' : null));
  useEffect(() => {
    if (new URLSearchParams(window.location.search).has('ajouter')) history.replaceState(null, '', '/gestion/collection');
  }, []);
  // Contrôle qualité affiché juste après l'enregistrement d'une bouteille (lot 5d), sans bloquer.
  const [checked, setChecked] = useState<{ id: string; name: string; at: number } | null>(null);
  // « ?fiche=<id> » (lien depuis la liste d'envies, lot 4c) ouvre directement la fiche.
  const [viewing, setViewing] = useState<{ id: string; focus?: 'rating' } | null>(() => {
    const id = new URLSearchParams(window.location.search).get('fiche');
    return id && /^[0-9a-f-]{36}$/i.test(id) ? { id } : null;
  });
  const [toast, setToast] = useState<Toast | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [reloadKey, setReloadKey] = useState(0);
  const [rating, setRating] = useState<{ id: string; name: string } | null>(null);
  /**
   * Comparateur (1b-C) : références comparées, toujours lues par la gestion (notes et commentaires
   * de Lionel compris), et réserve pour l'ajout. La comparaison reste ouverte derrière une fiche.
   */
  const [comparing, setComparing] = useState<{ bottles: PublicBottle[]; pool: PublicBottle[]; /** Fiche à rouvrir en la quittant. */ back?: string } | null>(null);
  const [ficheFromCompare, setFicheFromCompare] = useState(false);
  // « Modifier » depuis une fiche : à la fermeture de la saisie, on retrouve cette fiche (mandat du 27.12).
  const [editReturn, setEditReturn] = useState<string | null>(null);
  const toastTimer = useRef<number | undefined>(undefined);

  const reload = useCallback(() => setReloadKey((k) => k + 1), []);

  // Mémorise la vue à chaque changement et en quittant la page ; la position est rétablie au premier affichage.
  const view = useRef<View>({ status, query, scrollY: initialView?.scrollY ?? 0 });
  useEffect(() => {
    view.current = { ...view.current, status, query };
    saveView(consult, view.current);
  }, [consult, status, query]);
  useEffect(() => {
    const onScroll = () => (view.current.scrollY = window.scrollY);
    window.addEventListener('scroll', onScroll, { passive: true });
    return () => {
      window.removeEventListener('scroll', onScroll);
      saveView(consult, view.current);
    };
  }, [consult]);
  const restored = useRef(false);
  useEffect(() => {
    if (restored.current || (consult ? !card : rows.length === 0)) return;
    restored.current = true;
    if (initialView?.scrollY) window.scrollTo({ top: initialView.scrollY });
  }, [consult, card, rows, initialView]);

  // « Ma carte », et toute fiche ouverte (bouteilles similaires) : la collection entière dans la forme de la carte.
  const opened = viewing !== null;
  const wanted = consult || opened;
  useEffect(() => {
    if (!wanted) return;
    let cancelled = false;
    api
      .card()
      .then((c) => !cancelled && setCard(c))
      .catch(() => !cancelled && consult && setError('Impossible de charger vos bouteilles.'));
    return () => {
      cancelled = true;
    };
  }, [wanted, consult, reloadKey]);
  // Goûts de l'hôte connecté, relus après une évaluation ; sans eux, la fiche s'affiche sans l'accord.
  useEffect(() => {
    if (!opened) return;
    let cancelled = false;
    api
      .tastes()
      .then((t) => !cancelled && setTastes(t))
      .catch(() => undefined);
    return () => {
      cancelled = true;
    };
  }, [opened, reloadKey]);

  useEffect(() => {
    if (consult || status === 'all') return;
    let cancelled = false;
    api
      .list(status)
      .then((data) => {
        if (cancelled) return;
        setRows(data.bottles);
        setCounts(data.counts);
      })
      .catch(() => !cancelled && setError('Impossible de charger la collection.'));
    return () => {
      cancelled = true;
    };
  }, [consult, status, reloadKey]);

  useEffect(() => {
    let cancelled = false;
    api
      .meta()
      .then((m) => !cancelled && setMeta(m))
      .catch(() => undefined);
    return () => {
      cancelled = true;
    };
  }, [reloadKey]);

  useEffect(() => () => window.clearTimeout(toastTimer.current), []);
  useEffect(() => {
    if (new URLSearchParams(window.location.search).has('fiche')) window.history.replaceState(window.history.state, '', window.location.pathname);
  }, []);

  const showToast = (t: Toast) => {
    window.clearTimeout(toastTimer.current);
    setToast(t);
    toastTimer.current = window.setTimeout(() => setToast(null), t.undo ? UNDO_MS : 5000);
  };

  /** Types réellement présents dans l'onglet, avec leur effectif ; un type disparu laisse voir toute la liste. */
  const [type, setType] = useState('');
  const types = useMemo(() => {
    const n = new Map<string, number>();
    rows.forEach((r) => r.category && n.set(r.category, (n.get(r.category) ?? 0) + 1));
    return [...n].sort((a, b) => a[0].localeCompare(b[0], 'fr'));
  }, [rows]);
  const only = types.some(([t]) => t === type) ? type : '';
  const visible = useMemo(() => {
    const words = normalize(query).split(' ').filter(Boolean);
    return rows.filter((r) => {
      if (only && r.category !== only) return false;
      const hay = normalize([r.name, r.brand, r.expression, r.category, r.country, r.region, r.age, r.vintage].filter(Boolean).join(' '));
      return words.every((w) => hay.includes(w));
    });
  }, [rows, query, only]);
  const all = visible.length > 0 && visible.every((r) => selected.includes(r.id));

  const act = async (fn: () => Promise<unknown>) => {
    setError(null);
    try {
      await fn();
    } catch (e) {
      setError(explain(e));
    }
    reload();
  };

  const archive = (row: Pick<Row, 'id' | 'name'>) =>
    act(async () => {
      await api.archive(row.id);
      showToast({
        message: `« ${row.name} » est terminée et retirée de la carte.`,
        undo: () => {
          setToast(null);
          void act(() => api.restore(row.id, true));
        },
      });
    });

  const restore = (row: Row) =>
    act(async () => {
      await api.restore(row.id);
      showToast({ message: `« ${row.name} » est de nouveau disponible.` });
    });

  const bulk = (body: Record<string, unknown>) =>
    act(async () => {
      const { changed } = await api.bulk({ ids: selected, ...body });
      setSelected([]);
      showToast({ message: `${changed} référence(s) modifiée(s).` });
    });

  const openCompare = async () => {
    setError(null);
    try {
      const [bottles, preview] = await Promise.all([adminCards(selected), api.preview()]);
      setComparing({ bottles, pool: preview.bottles });
    } catch (e) {
      setError(explain(e));
    }
  };

  /** Ajout ou remplacement : la fiche de gestion de la référence remplace sa projection de la carte. */
  const compareWith = async (id: string, index: number | null) => {
    if (!comparing) return;
    setError(null);
    try {
      const [card] = await adminCards([id]);
      setComparing((c) => {
        if (!c || c.bottles.some((b) => b.id === id)) return c;
        if (index === null) return c.bottles.length < MAX_COMPARE ? { ...c, bottles: [...c.bottles, card] } : c;
        return { ...c, bottles: c.bottles.map((b, i) => (i === index ? card : b)) };
      });
    } catch (e) {
      setError(explain(e));
    }
  };

  /** Après une modification depuis une fiche ouverte par la comparaison : valeurs comparées relues. */
  const refreshCompared = async () => {
    if (!comparing) return;
    // Une référence supprimée entre-temps sort de la comparaison ; les autres sont relues.
    const results = await Promise.allSettled(comparing.bottles.map((b) => api.get(b.id)));
    const gone = new Set<string>();
    const fresh = new Map<string, PublicBottle>();
    results.forEach((r, i) => {
      const id = comparing.bottles[i].id;
      if (r.status === 'fulfilled') fresh.set(id, r.value.bottle.card);
      else if (r.reason instanceof HttpError && r.reason.status === 404) gone.add(id);
    });
    setComparing((c) => (c ? { ...c, bottles: c.bottles.filter((b) => !gone.has(b.id)).map((b) => fresh.get(b.id) ?? b) } : c));
  };

  const closeCompareFiche = () => {
    setViewing(null);
    setFicheFromCompare(false);
  };

  /**
   * Détourage local terminé après l'enregistrement, sans bloquer la saisie suivante. À l'ajout, il s'applique de lui-même
   * (décision 0084) ; pour une fiche existante, il attend la validation dans la fiche. En cas d'échec, la photo d'origine
   * reste en place.
   */
  const cutout = async (b: AdminBottle, direct: boolean) => {
    const original = b.photos.find((p) => p.kind === 'original');
    if (!original?.width || !original.height) return;
    try {
      const { computeMask, CUTOUT_MODEL } = await import('../detourage/cutout');
      const made = await computeMask(original.url, original.width, original.height);
      const { mask, sha256 } = made;
      if (direct && made.doubt) {
        showToast({ message: `« ${b.card.name} » est enregistrée avec sa photo entière : ${made.doubt}. À reprendre dans « Modifier ».` });
        return;
      }
      const done = await uploadCutout(b.id, mask, original.id, sha256, CUTOUT_MODEL);
      if (direct) {
        await api.approveCutout(b.id, done.photos.find((p) => p.needsReview && p.cutout)?.cutout?.source ?? '');
        showToast({ message: `« ${b.card.name} » est enregistrée et détourée.` });
        return;
      }
      showToast({ message: `Détourage de « ${b.card.name} » prêt : à valider dans « Modifier ».` });
    } catch {
      showToast({ message: `« ${b.card.name} » est enregistrée. Son détourage n’a pas abouti : il reste possible dans « Modifier ».` });
    }
  };

  const toggle = (id: string) => setSelected((s) => (s.includes(id) ? s.filter((x) => x !== id) : [...s, id]));
  const [cardIds, setCardIds] = useState<string[]>([]);
  const ids = consult ? cardIds : visible.map((r) => r.id);
  const shownCard = useMemo(() => {
    if (!card || status === 'all') return card;
    const bottles = card.bottles.filter((b) => card.own[b.id]?.status === status);
    const present = new Set(bottles.map((b) => b.categoryKey));
    return { ...card, bottles, categories: card.categories.filter((c) => present.has(c.key)) };
  }, [card, status]);
  const totals: Record<Scope, number> = consult
    ? { available: 0, finished: 0, all: 0, ...(card && { available: card.bottles.filter((b) => card.own[b.id]?.status === 'available').length, finished: card.bottles.filter((b) => card.own[b.id]?.status === 'finished').length, all: card.bottles.length }) }
    : { ...counts, all: counts.available + counts.finished };
  const scopes = (
    <div className="tabs" role="tablist" aria-label="Statut">
      {(consult ? (['available', 'finished', 'all'] as const) : (['available', 'finished'] as const)).map((s) => (
        <button
          key={s}
          type="button"
          role="tab"
          aria-selected={status === s}
          className="tab"
          onClick={() => {
            setStatus(s);
            setSelected([]);
          }}
        >
          <span>{SCOPES[s]}</span> <span className="badge">{totals[s]}</span>
        </button>
      ))}
    </div>
  );

  return (
    <section aria-labelledby="collection-titre" className="collection">
      {!consult && (
        <div className="collection-head">
          <h1 id="collection-titre" className="card-title">Gérer mes <span>bouteilles</span></h1>
          <button className="btn btn-primary add-bottle" type="button" disabled={!meta} onClick={() => setEditing('new')}>
            + Ajouter une bouteille
          </button>
        </div>
      )}

      {checked && !editing && (
        <FicheQuality id={checked.id} version={checked.at} heading={`Contrôle qualité de « ${checked.name} »`}>
          <button className="btn" type="button" onClick={() => setViewing({ id: checked.id })}>
            Ouvrir la fiche
          </button>
          <button className="btn" type="button" onClick={() => setChecked(null)}>
            Masquer
          </button>
        </FicheQuality>
      )}

      {!consult && scopes}
      {!consult && (
        <label className="search admin-search">
          <span className="search-icon" aria-hidden="true">
            ⌕
          </span>
          <span className="sr-only">Rechercher dans la collection</span>
          <input type="search" placeholder="Nom, marque, pays…" value={query} onChange={(e) => setQuery(e.target.value)} />
        </label>
      )}
      {!consult && (
        <>
          <div className="field admin-type">
            <select
              aria-label="Type d’alcool"
              value={only}
              onChange={(e) => {
                setType(e.target.value);
                setSelected([]);
              }}
            >
              <option value="">Tous les types d’alcool</option>
              {types.map(([t, n]) => (
                <option key={t} value={t}>
                  {t} ({n})
                </option>
              ))}
            </select>
          </div>
          <div className="admin-count">
            <span className="muted" role="status" data-testid="collection-resultats">
              {visible.length} bouteille{visible.length > 1 ? 's' : ''}
            </span>
            {visible.length > 1 && (
              <button type="button" className="link-button" onClick={() => setSelected(all ? [] : visible.map((r) => r.id))}>
                {all ? 'Tout désélectionner' : 'Sélection multiple'}
              </button>
            )}
          </div>
        </>
      )}

      {error && (
        <p className="error" role="alert">
          {error}
        </p>
      )}

      {selected.length > 0 && (
        <div className="bulk-bar" role="region" aria-label="Actions groupées">
          <span>{selected.length} sélectionnée(s)</span>
          <select aria-label="Nouvelle catégorie" value={bulkCategory} onChange={(e) => setBulkCategory(e.target.value)}>
            <option value="">Changer la catégorie…</option>
            {meta?.categories
              .filter((c) => !c.parent)
              .map((c) => (
                <option key={c.key} value={c.key}>
                  {c.label}
                </option>
              ))}
          </select>
          <button className="btn" type="button" disabled={!bulkCategory} onClick={() => void bulk({ action: 'category', category: bulkCategory })}>
            Appliquer
          </button>
          {status === 'available' ? (
            <button className="btn" type="button" onClick={() => void bulk({ action: 'status', status: 'finished' })}>
              Marquer terminées
            </button>
          ) : (
            <button className="btn" type="button" onClick={() => void bulk({ action: 'status', status: 'available' })}>
              Remettre disponibles
            </button>
          )}
          {selected.length >= 2 && selected.length <= MAX_COMPARE && (
            <button className="btn" type="button" onClick={() => void openCompare()}>
              Comparer
            </button>
          )}
          <button className="link-button" type="button" onClick={() => setSelected([])}>
            Tout désélectionner
          </button>
        </div>
      )}

      {consult ? (
        shownCard ? (
          <CardView
            catalog={shownCard}
            memory={cardMemory}
            hosts={{
              heading: (
                <h1 id="collection-titre" className="card-title">
                  Ma <span>carte</span>
                </h1>
              ),
              filter: scopes,
              note: (b) => {
                const own = shownCard.own[b.id];
                const text = [own?.score != null ? `${own.score}/100` : null, own?.status === 'finished' ? 'Terminée' : own?.published ? null : 'Non publiée'].filter(Boolean).join(' · ');
                return (
                  (own?.favorite || text) && (
                    <span className="host-note small">
                      {own?.favorite && <span aria-label="Favori">♥ </span>}
                      {text}
                    </span>
                  )
                );
              },
            }}
            onOpen={(id, list) => {
              setCardIds(list);
              setViewing({ id });
            }}
          />
        ) : (
          !error && <h1 id="collection-titre" className="card-title">Ma <span>carte</span></h1>
        )
      ) : visible.length === 0 ? (
        <div className="empty">
          {rows.length === 0
            ? status === 'available'
              ? 'Aucune référence disponible. Ajoutez votre première bouteille.'
              : 'Aucune référence terminée.'
            : 'Aucun résultat pour cette recherche.'}
        </div>
      ) : (
        <ul className="admin-list">
          {visible.map((r) => (
            <li key={r.id} className="admin-row" data-testid="collection-row">
              <input type="checkbox" aria-label={`Sélectionner ${r.name}`} checked={selected.includes(r.id)} onChange={() => toggle(r.id)} />
              <button type="button" className="admin-row-open" onClick={() => setViewing({ id: r.id })}>
                <span className="admin-thumb">{r.thumb ? <img src={r.thumb} alt="" loading="lazy" /> : <span aria-hidden="true">◈</span>}</span>
                <span className="admin-row-body">
                  <span className="admin-row-title">
                    <span className="bottle-name fit-name" style={longestWord(r.name)}>
                      {r.name}
                    </span>
                    {r.favorite && (
                      <span className="admin-row-heart" role="img" aria-label="Favori">
                        ♥
                      </span>
                    )}
                  </span>
                  <span className="muted small">{[r.category, r.country, r.age ?? r.vintage].filter(Boolean).join(' · ')}</span>
                  <span className="admin-row-state small">
                    <span className={r.status === 'available' && r.published ? 'on' : 'muted'}>{r.status === 'available' ? (r.published ? 'Sur la carte' : 'Non publiée') : 'Terminée'}</span>
                    <span className="muted">{r.score !== null ? `${r.score}/100` : <span title="Pas encore notée">—</span>}</span>
                  </span>
                </span>
              </button>
              <div className="admin-row-actions">
              <button className="btn" type="button" aria-label={`Modifier ${r.name}`} onClick={() => setEditing(r.id)}>
                Modifier
              </button>
              {/* Évaluation rapide directement depuis la liste (lot 7b). */}
              <button className="btn" type="button" aria-label={`Évaluer ${r.name}`} onClick={() => setRating({ id: r.id, name: r.name })}>
                Évaluer
              </button>
              <details className="row-menu">
                <summary aria-label={`Actions pour ${r.name}`}>•••</summary>
                <div className="row-menu-list">
                  <button type="button" onClick={() => setViewing({ id: r.id, focus: 'rating' })}>
                    Évaluations et notes
                  </button>
                  {r.status === 'available' ? (
                    <button type="button" onClick={() => void archive(r)}>
                      Marquer terminée
                    </button>
                  ) : (
                    <button type="button" onClick={() => void restore(r)}>
                      Restaurer
                    </button>
                  )}
                </div>
              </details>
              </div>
            </li>
          ))}
        </ul>
      )}

      {toast && (
        <div className="toast" role="status">
          <span>{toast.message}</span>
          {toast.undo && (
            <button className="btn" type="button" onClick={toast.undo}>
              Annuler
            </button>
          )}
        </div>
      )}

      {editing && meta && (
        <BottleEditor
          id={editing === 'new' ? null : editing}
          meta={meta}
          onMeta={setMeta}
          onClose={(changed) => {
            setEditing(null);
            if (editReturn) setViewing({ id: editReturn });
            setEditReturn(null);
            if (changed) {
              reload();
              void refreshCompared();
            }
          }}
          onCutout={(b, direct) => void cutout(b, direct)}
          onSaved={(name, id, note, detoured) => {
            showToast({ message: `« ${name} » est enregistrée${detoured ? ' et détourée' : ''}.${note ? ` ${note}` : ''}` });
            setChecked({ id, name, at: Date.now() });
          }}
        />
      )}

      {comparing && meta && !viewing && !editing && (
        <Compare
          bottles={comparing.bottles}
          pool={comparing.pool}
          axes={meta.axes}
          backLabel={comparing.back ? 'Retour à la fiche' : 'Retour à mes bouteilles'}
          onAdd={(id) => void compareWith(id, null)}
          onReplace={(index, id) => void compareWith(id, index)}
          onRemove={(id) => setComparing({ ...comparing, bottles: comparing.bottles.filter((x) => x.id !== id) })}
          onOpenFiche={(id) => {
            setFicheFromCompare(true);
            setViewing({ id });
          }}
          onClose={() => {
            if (comparing.back) setViewing({ id: comparing.back });
            setComparing(null);
          }}
        />
      )}

      {rating && meta && (
        <RatingPanel
          bottle={rating}
          signals={meta.signals}
          axes={meta.axes}
          onClose={() => setRating(null)}
          onSaved={() => {
            setRating(null);
            setToast({ message: `Évaluation de « ${rating.name} » enregistrée.` });
            reload();
          }}
        />
      )}
      {viewing && meta && (
        <AdminFiche
          id={viewing.id}
          ids={ficheFromCompare && comparing ? comparing.bottles.map((b) => b.id) : ids}
          compare={ficheFromCompare && comparing ? { label: '‹ Retour à la comparaison', onClick: closeCompareFiche } : undefined}
          meta={meta}
          focus={viewing.focus}
          pool={card?.bottles ?? []}
          tastes={tastes}
          onCompare={(b) => {
            setComparing({ bottles: [b], pool: card?.bottles ?? [], back: b.id });
            setViewing(null);
          }}
          onNavigate={(id) => setViewing({ id })}
          onEdit={(id) => {
            const fromCompare = ficheFromCompare;
            closeCompareFiche();
            if (!fromCompare) setEditReturn(id);
            setEditing(id);
          }}
          onArchived={(row) => {
            closeCompareFiche();
            setComparing((c) => (c ? { ...c, bottles: c.bottles.filter((b) => b.id !== row.id) } : c));
            void archive(row);
          }}
          onChanged={() => {
            reload();
            if (ficheFromCompare) void refreshCompared();
          }}
          onClose={() => {
            // Fiche ouverte depuis une autre page : on y revient, là où l'on était.
            if (!ficheFromCompare && backToOrigin()) return;
            closeCompareFiche();
          }}
        />
      )}
    </section>
  );
}
