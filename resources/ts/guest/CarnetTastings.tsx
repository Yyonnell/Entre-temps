import { useMemo, useState, type ReactNode } from 'react';
import { perceptionText } from '../shared/AromaScales';
import { filterTastings, groupByDate, isPending, opinionLabel, type NotebookData, type Tasting } from './notebook';
import { formatDate, STATE_LABEL, useNotebookRun, type NotebookOps } from './notebookOps';
import { TastingForm } from './TastingForm';
import type { PublicBottle, RefItem } from './types';
import { unfinished } from './unfinished';

const draftKey = (id: string) => `carnet:${id}`;

/** Dégustations de l'invité (lot 3c) : chronologie par date, recherche, coups de cœur, compléter, modifier, supprimer. */
export function Tastings({
  ops,
  data,
  bottles,
  families,
  axes,
  onOpen,
  onStale,
  onNotice,
  footer,
}: {
  ops: NotebookOps;
  onStale: () => void;
  onNotice: (text: string) => void;
  /** Complément par dégustation (transmission anonyme, sans compte). */
  footer?: (t: Tasting) => ReactNode;
  data: NotebookData;
  bottles: PublicBottle[];
  families: RefItem[];
  axes: RefItem[];
  onOpen: (id: string) => void;
}) {
  const [query, setQuery] = useState('');
  const [filter, setFilter] = useState<'all' | 'hearts' | 'pending'>('all');
  // Une évaluation laissée en cours est rouverte au retour.
  const [editing, setEditing] = useState<string | null>(() => data.tastings.find((t) => unfinished.has(draftKey(t.id)))?.id ?? null);
  const { busy, error, run } = useNotebookRun(ops, onStale, onNotice);
  const byId = useMemo(() => new Map(bottles.map((b) => [b.id, b])), [bottles]);
  const favoriteNames = useMemo(() => new Set(data.favorites.map((f) => f.bottle.name)), [data.favorites]);
  const waiting = data.tastings.filter(isPending).length;
  const shown = filter === 'pending' && waiting > 0 ? data.tastings.filter((t) => isPending(t) || editing === t.id) : data.tastings;
  const groups = groupByDate(filterTastings(shown, query, filter === 'hearts', favoriteNames));
  const familyLabel = useMemo(() => new Map(families.map((f) => [f.key, f.label])), [families]);

  const item = (t: Tasting) => {
    const live = t.bottle.id ? byId.get(t.bottle.id) : undefined;
    return (
      <li key={t.id} className="carnet-item" data-testid="carnet-tasting">
        <div className="carnet-item-head">
          {live?.photo.thumb ? <img src={live.photo.thumb} alt="" loading="lazy" className="carnet-thumb" /> : <span className="carnet-thumb empty" aria-hidden="true" />}
          <div>
            {live ? (
              <button type="button" className="link carnet-name" onClick={() => onOpen(live.id)}>
                {t.bottle.name}
              </button>
            ) : (
              <span className="carnet-name">{t.bottle.name}</span>
            )}
            {t.bottle.state !== 'available' && <span className="badge">{STATE_LABEL[t.bottle.state]}</span>}
            <p className={isPending(t) ? 'carnet-rating carnet-waiting' : 'carnet-rating'}>{opinionLabel(t)}</p>
            {t.event && <p className="muted small">{t.event}</p>}
          </div>
        </div>
        {t.flavors.length > 0 && <p className="muted">{t.flavors.map((k) => familyLabel.get(k) ?? k).join(' · ')}</p>}
        {perceptionText(t.perceptions, axes) && <p className="muted">Perçu : {perceptionText(t.perceptions, axes)}</p>}
        {t.comment && <p className="carnet-comment">{t.comment}</p>}
        {t.reviewedOn && t.reviewedOn > t.tastedOn && <p className="muted small">Avis donné le {formatDate(t.reviewedOn)}</p>}
        {t.sharedAnonymously && <p className="muted">Avis envoyé anonymement : tes hôtes ne savent pas qu’il vient de toi.</p>}
        {t.isPrivate && !t.sharedAnonymously && <p className="muted">Privé : tes hôtes ne le voient pas.</p>}
        {footer?.(t)}
        {editing === t.id ? (
          <TastingForm
            draftKey={draftKey(t.id)}
            initial={{ tasted_on: t.tastedOn, rating: t.rating, comment: t.comment ?? '', flavors: t.flavors, perceptions: t.perceptions, private: t.isPrivate }}
            families={families}
            axes={axes}
            sharing={t.isPrivate !== undefined && !t.sharedAnonymously}
            submitLabel="Enregistrer"
            busy={busy}
            onCancel={() => setEditing(null)}
            onSubmit={(input) =>
              void run(async () => {
                await ops.update(t.id, input);
                unfinished.forget(draftKey(t.id));
                setEditing(null);
                return 'Dégustation mise à jour.';
              })
            }
          />
        ) : (
          <div className="carnet-item-actions">
            <button className="btn" type="button" disabled={busy} onClick={() => setEditing(t.id)}>
              {t.rating ? 'Modifier' : t.planned ? 'Je l’ai goûté' : isPending(t) ? 'Évaluer' : 'Compléter mon avis'}
            </button>
            <button
              className="btn"
              type="button"
              disabled={busy}
              onClick={() => {
                if (!window.confirm(`Supprimer cette dégustation de ${t.bottle.name} ?`)) return;
                void run(async () => {
                  await ops.remove(t.id);
                  unfinished.forget(draftKey(t.id));
                  return 'Dégustation supprimée.';
                });
              }}
            >
              Supprimer
            </button>
          </div>
        )}
      </li>
    );
  };

  return (
    <div className="carnet-tastings">
      {data.tastings.length === 0 ? (
        <p className="muted">
          Ton carnet est vide. Sur une fiche, sélectionne « J’ai dégusté » pour garder le souvenir d’une bouteille, avec ou sans appréciation.
        </p>
      ) : (
        <>
          <div className="carnet-filters">
            <div className="field">
              <label htmlFor="carnet-search">Rechercher dans mon carnet</label>
              <input id="carnet-search" type="search" value={query} onChange={(e) => setQuery(e.target.value)} />
            </div>
            <div className="carnet-filter-buttons" role="group" aria-label="Filtre">
              <button type="button" className="btn" aria-pressed={filter === 'all'} onClick={() => setFilter('all')}>
                Toutes
              </button>
              {waiting > 0 && (
                <button type="button" className="btn" aria-pressed={filter === 'pending'} onClick={() => setFilter('pending')}>
                  À évaluer ({waiting})
                </button>
              )}
              <button type="button" className="btn" aria-pressed={filter === 'hearts'} onClick={() => setFilter('hearts')}>
                Coups de cœur
              </button>
            </div>
          </div>
          {groups.length === 0 ? (
            <p className="muted">Aucune dégustation ne correspond.</p>
          ) : (
            groups.map((g) => (
              <section key={g.date} className="carnet-day" aria-label={formatDate(g.date)}>
                <h3>{formatDate(g.date)}</h3>
                <ul className="carnet-list">{g.items.map(item)}</ul>
              </section>
            ))
          )}
        </>
      )}
      {error && (
        <p className="carnet-error" role="alert">
          {error}
        </p>
      )}
    </div>
  );
}
