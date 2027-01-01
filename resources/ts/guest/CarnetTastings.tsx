import { useMemo, useState, type ReactNode } from 'react';
import { plural } from '../shared/tasting';
import { visitKey, type EventSummary } from './events';
import { EvaluationSummary } from './Evaluations';
import { historyOf, sameBottle, timeline, type Entry, type Kind } from './history';
import { filterTastings, isPending, type NotebookData, type Tasting } from './notebook';
import { formatDate, useNotebookRun, type NotebookOps } from './notebookOps';
import { draftKey, TastingCard, Thumb } from './TastingCard';
import type { PublicBottle, RefItem } from './types';
import { unfinished } from './unfinished';

const KINDS: Record<Kind, string> = { all: 'Toutes', own: 'Individuelles', organised: 'Organisées' };

/** Dégustations de l'invité (lot 3c, décision 0089) : individuelles, et une carte dépliable par soirée organisée. */
export function Tastings({
  ops,
  data,
  bottles,
  families,
  axes,
  pendingFirst = false,
  visits,
  onOpen,
  onStale,
  onNotice,
  onEvent,
  onHistory,
  footer,
}: {
  ops: NotebookOps;
  /** Ouvert depuis un bilan pour compléter ses avis. */
  pendingFirst?: boolean;
  /** Ses participations terminées : leur bilan reste accessible, même sans bouteille au carnet. */
  visits: EventSummary[];
  onStale: () => void;
  onNotice: (text: string) => void;
  /** Bilan d'une soirée encore ouverte à l'invité, par le repère de sa participation. */
  onEvent: (visit: string) => void;
  /** La fiche, sur ses évaluations. */
  onHistory: (bottle: string) => void;
  /** Complément par dégustation (transmission anonyme, sans compte). */
  footer?: (t: Tasting) => ReactNode;
  data: NotebookData;
  bottles: PublicBottle[];
  families: RefItem[];
  axes: RefItem[];
  onOpen: (id: string) => void;
}) {
  const [query, setQuery] = useState('');
  const [kind, setKind] = useState<Kind>('all');
  const [pendingOnly, setPendingOnly] = useState(pendingFirst);
  const [hearts, setHearts] = useState(false);
  // Une évaluation laissée en cours est rouverte au retour.
  const [editing, setEditing] = useState<string | null>(() => data.tastings.find((t) => unfinished.has(draftKey(t.id)))?.id ?? null);
  /** Soirées dépliées ; une recherche ou un état les montre toutes ouvertes, sans changer ce choix. */
  const [opened, setOpened] = useState(() => new Set(data.tastings.filter((t) => t.id === editing).map((t) => t.eventId)));
  const unfold = (id: string | null | undefined, on: boolean) => {
    if (!id || opened.has(id) === on) return;
    const next = new Set(opened);
    if (on) next.add(id);
    else next.delete(id);
    setOpened(next);
  };
  const { busy, error, run } = useNotebookRun(ops, onStale, onNotice);
  const byId = useMemo(() => new Map(bottles.map((b) => [b.id, b])), [bottles]);
  const favoriteNames = useMemo(() => new Set(data.favorites.map((f) => f.bottle.name)), [data.favorites]);
  const waiting = data.tastings.filter(isPending).length;
  const onlyPending = pendingOnly && waiting > 0;
  const found = new Set(filterTastings(data.tastings, query, hearts, favoriteNames));
  const entries = timeline(data.tastings, kind, (t) => (found.has(t) || (query.trim() !== '' && !hearts && matches(t.event, query))) && (!onlyPending || isPending(t) || editing === t.id), visits, (title) => !onlyPending && !hearts && matches(title, query));
  const familyLabel = useMemo(() => new Map(families.map((f) => [f.key, f.label])), [families]);
  const days = entries.reduce((m, e) => m.set(e.date, [...(m.get(e.date) ?? []), e]), new Map<string, Entry[]>());
  const narrowed = query.trim() !== '' || onlyPending || hearts;

  const card = (t: Tasting, within: 'event' | null = null) => {
    const same = data.tastings.filter((o) => !o.planned && sameBottle(historyOf(t.bottle), o.bottle));
    const live = t.bottle.id ? byId.get(t.bottle.id) : undefined;
    return (
    <TastingCard
      key={t.id}
      tasting={t}
      within={within}
      live={live}
      back="Mes dégustations"
      families={familyLabel}
      axes={axes}
      ops={ops}
      run={run}
      busy={busy}
      editing={editing === t.id}
      onEdit={(id) => {
        setEditing(id);
        unfold(t.eventId, true);
      }}
      onOpen={onOpen}
      onHistory={live && (() => onHistory(live.id))}
      historyCount={same.length}
      older={
        !live &&
        same.length > 1 && (
          <details className="fiche-more notebook-older">
            <summary>Mes évaluations ({same.length})</summary>
            <EvaluationSummary tastings={same} />
          </details>
        )
      }
      footer={footer?.(t)}
    />
    );
  };

  const visit = (e: Extract<Entry, { type: 'event' }>) => {
    const list = e.visits.length > 0 ? e.visits : e.open ? [{ id: e.id, account: true }] : [];
    return list.map((v) => (
      <button key={visitKey(v)} type="button" className="btn" onClick={() => onEvent(visitKey(v))}>
        {list.length > 1 && !v.account ? 'Voir ma participation sans compte' : 'Voir la dégustation'}
      </button>
    ));
  };

  const evening = (e: Extract<Entry, { type: 'event' }>) => {
    if (e.all.length === 0)
      return (
        <li key={e.id} className="carnet-item" data-testid="carnet-soiree">
          <strong>{e.title}</strong>
          <p className="muted small">Dégustation organisée · aucune bouteille dans ton carnet</p>
          <div className="carnet-item-actions">{visit(e)}</div>
        </li>
      );
    const planned = e.all.filter((t) => t.planned).length;
    const reviewed = e.all.filter((t) => !isPending(t)).length;
    return (
      <li key={e.id}>
        <details className="carnet-event" data-testid="carnet-soiree" open={narrowed || opened.has(e.id)} onToggle={(ev) => !narrowed && unfold(e.id, ev.currentTarget.open)}>
          <summary>
            <span className="carnet-event-thumbs" aria-hidden="true">
              {e.all.slice(0, 3).map((t) => (
                <Thumb key={t.id} bottle={t.bottle.id ? byId.get(t.bottle.id) : undefined} />
              ))}
            </span>
            <span>
              <strong>{e.title}</strong>
              <span className="muted small">Dégustation organisée</span>
              <span className="muted small">
                {plural(e.all.length, 'bouteille')} · {reviewed} avis sur {e.all.length}
                {planned > 0 && ` · ${plural(planned, 'prévue')}`}
              </span>
              {e.items.length < e.all.length && <span className="small">{plural(e.items.length, 'bouteille')} pour ce filtre</span>}
            </span>
          </summary>
          {visit(e)}
          <ul className="carnet-list">{e.items.map((t) => card(t, 'event'))}</ul>
        </details>
      </li>
    );
  };

  return (
    <div className="carnet-tastings">
      {data.tastings.length === 0 && visits.length === 0 ? (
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
            <div className="carnet-filter-buttons" role="group" aria-label="Type de dégustation">
              {(Object.keys(KINDS) as Kind[]).map((k) => (
                <button key={k} type="button" className="btn" aria-pressed={kind === k} onClick={() => setKind(k)}>
                  {KINDS[k]}
                </button>
              ))}
            </div>
            <div className="carnet-filter-buttons" role="group" aria-label="État">
              {waiting > 0 && (
                <button type="button" className="btn" aria-pressed={onlyPending} onClick={() => setPendingOnly(!onlyPending)}>
                  À évaluer ({waiting})
                </button>
              )}
              <button type="button" className="btn" aria-pressed={hearts} onClick={() => setHearts(!hearts)}>
                Coups de cœur
              </button>
            </div>
          </div>
          {entries.length === 0 ? (
            <p className="muted">Aucune dégustation ne correspond.</p>
          ) : (
            [...days].map(([date, list]) => (
              <section key={date} className="carnet-day" aria-label={dayOf(date)}>
                <h3>{dayOf(date)}</h3>
                <ul className="carnet-list">{list.map((e) => (e.type === 'event' ? evening(e) : card(e.tasting)))}</ul>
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

const dayOf = (date: string) => (date === '' ? 'Date non précisée' : formatDate(date));
const fold = (s: string) => s.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();
/** Le titre d'une soirée se cherche aussi. */
const matches = (title: string | null | undefined, query: string) => Boolean(title) && fold(title!).includes(fold(query.trim()));
