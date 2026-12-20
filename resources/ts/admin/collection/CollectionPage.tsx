import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { Compare } from '../../guest/Compare';
import { MAX_COMPARE } from '../../guest/compare';
import { normalize } from '../../guest/search';
import type { PublicBottle } from '../../guest/types';
import { AdminFiche } from './AdminFiche';
import { api, explain, type Meta, type Row, type Status } from './api';
import { BottleEditor } from './BottleEditor';

interface Toast {
  message: string;
  undo?: () => void;
}

const UNDO_MS = 10_000;

/** Collection de Lionel : onglets Disponible / Terminée, recherche, ajout, actions par référence et groupées. */
export function CollectionPage() {
  const [status, setStatus] = useState<Status>('available');
  const [rows, setRows] = useState<Row[]>([]);
  const [counts, setCounts] = useState<Record<Status, number>>({ available: 0, finished: 0 });
  const [meta, setMeta] = useState<Meta | null>(null);
  const [query, setQuery] = useState('');
  const [selected, setSelected] = useState<string[]>([]);
  const [bulkCategory, setBulkCategory] = useState('');
  const [editing, setEditing] = useState<string | 'new' | null>(null);
  const [viewing, setViewing] = useState<{ id: string; focus?: 'rating' } | null>(null);
  const [toast, setToast] = useState<Toast | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [reloadKey, setReloadKey] = useState(0);
  /** Comparateur (1b-C) : références choisies (fiches complètes de la gestion) et réserve pour l'ajout. */
  const [comparing, setComparing] = useState<{ bottles: PublicBottle[]; pool: PublicBottle[] } | null>(null);
  const toastTimer = useRef<number | undefined>(undefined);

  const reload = useCallback(() => setReloadKey((k) => k + 1), []);

  useEffect(() => {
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
  }, [status, reloadKey]);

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

  const showToast = (t: Toast) => {
    window.clearTimeout(toastTimer.current);
    setToast(t);
    toastTimer.current = window.setTimeout(() => setToast(null), t.undo ? UNDO_MS : 5000);
  };

  const visible = useMemo(() => {
    const words = normalize(query).split(' ').filter(Boolean);
    if (!words.length) return rows;
    return rows.filter((r) => {
      const hay = normalize([r.name, r.brand, r.expression, r.category, r.country, r.region, r.age, r.vintage].filter(Boolean).join(' '));
      return words.every((w) => hay.includes(w));
    });
  }, [rows, query]);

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
      const [chosen, preview] = await Promise.all([Promise.all(selected.map((id) => api.get(id))), api.preview()]);
      const bottles = chosen.map((r) => r.bottle.card);
      const pool = [...bottles, ...preview.bottles.filter((b) => !bottles.some((x) => x.id === b.id))];
      setComparing({ bottles, pool });
    } catch (e) {
      setError(explain(e));
    }
  };

  const toggle = (id: string) => setSelected((s) => (s.includes(id) ? s.filter((x) => x !== id) : [...s, id]));
  const ids = visible.map((r) => r.id);

  return (
    <section aria-labelledby="collection-titre" className="collection">
      <div className="collection-head">
        <h1 id="collection-titre">Collection</h1>
        <button className="btn btn-primary" type="button" onClick={() => setEditing('new')}>
          + Ajouter
        </button>
      </div>

      <div className="tabs" role="tablist" aria-label="Statut">
        {(['available', 'finished'] as const).map((s) => (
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
            {s === 'available' ? 'Disponible' : 'Terminée'} <span className="badge">{counts[s]}</span>
          </button>
        ))}
      </div>

      <label className="search admin-search">
        <span className="search-icon" aria-hidden="true">
          ⌕
        </span>
        <span className="sr-only">Rechercher dans la collection</span>
        <input type="search" placeholder="Nom, marque, pays…" value={query} onChange={(e) => setQuery(e.target.value)} />
      </label>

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

      {visible.length === 0 ? (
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
                <span className="row-photo">{r.thumb ? <img src={r.thumb} alt="" loading="lazy" /> : <span aria-hidden="true">◈</span>}</span>
                <span className="admin-row-body">
                  <span className="bottle-meta">
                    {[r.category, r.country, r.age ?? r.vintage].filter(Boolean).join(' · ')}
                  </span>
                  <span className="bottle-name">
                    {r.favorite && <span aria-label="Favori">★ </span>}
                    {r.name}
                  </span>
                  <span className="muted small">
                    {r.status === 'available' ? (r.published ? 'Sur la carte' : 'Non publiée') : 'Terminée'}
                    {r.score !== null && ` · ${r.score}/100`}
                  </span>
                </span>
              </button>
              <details className="row-menu">
                <summary aria-label={`Actions pour ${r.name}`}>⋯</summary>
                <div className="row-menu-list">
                  <button type="button" onClick={() => setEditing(r.id)}>
                    Modifier
                  </button>
                  <button type="button" onClick={() => setViewing({ id: r.id, focus: 'rating' })}>
                    Évaluer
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
          onClose={(changed) => {
            setEditing(null);
            if (changed) reload();
          }}
          onSaved={(name) => showToast({ message: `« ${name} » est enregistrée.` })}
        />
      )}

      {comparing && meta && (
        <Compare
          bottles={comparing.bottles}
          pool={comparing.pool}
          axes={meta.axes}
          backLabel="Retour à la collection"
          onAdd={(id) => {
            const b = comparing.pool.find((x) => x.id === id);
            if (b && comparing.bottles.length < MAX_COMPARE) setComparing({ ...comparing, bottles: [...comparing.bottles, b] });
          }}
          onReplace={(index, id) => {
            const b = comparing.pool.find((x) => x.id === id);
            if (b) setComparing({ ...comparing, bottles: comparing.bottles.map((x, i) => (i === index ? b : x)) });
          }}
          onRemove={(id) => setComparing({ ...comparing, bottles: comparing.bottles.filter((x) => x.id !== id) })}
          onOpenFiche={(id) => {
            setComparing(null);
            setViewing({ id });
          }}
          onClose={() => setComparing(null)}
        />
      )}

      {viewing && meta && (
        <AdminFiche
          id={viewing.id}
          ids={ids}
          meta={meta}
          focus={viewing.focus}
          onNavigate={(id) => setViewing({ id })}
          onEdit={(id) => {
            setViewing(null);
            setEditing(id);
          }}
          onArchived={(row) => {
            setViewing(null);
            void archive(row);
          }}
          onChanged={reload}
          onClose={() => setViewing(null)}
        />
      )}
    </section>
  );
}
