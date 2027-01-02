import { useEffect, useMemo, useRef, useState, type ReactNode } from 'react';
import { AromaScales, perceptionText } from '../shared/AromaScales';
import { TastingRecap } from '../shared/TastingRecap';
import { plural } from '../shared/tasting';
import { TastingSheet } from '../shared/TastingSheet';
import { glassLabel, isDone, isRated, type EventDetail, type Glass, type GlassOpinion } from './events';
import { RATING_LABELS } from './notebook';
import type { RefItem } from './types';
import { unfinished } from './unfinished';

const draftKey = (event: EventDetail, glass: Glass) => `verre:${event.account ? 'compte' : 'appareil'}:${event.id}:${glass.key}`;

/**
 * Les verres d'une dégustation (décision 0069), un seul ouvert à la fois : celui que l'hôte présente, sinon le premier à
 * évaluer. Quand l'hôte avance, l'écran le suit, sauf si un avis est commencé : l'invité finit et rejoint quand il veut.
 * L'écran suit le repère du verre, jamais son numéro : l'hôte peut changer l'ordre pendant une saisie.
 */
export function Glasses({ event, open, busy, onRate, onAdd, onOpen, onComplete }: {
  event: EventDetail;
  onComplete?: () => void;
  /** Avis ouverts : dégustation en cours et modifiable ici. */
  open: boolean;
  busy: boolean;
  onRate: (glass: Glass, opinion: GlassOpinion) => void;
  /** Absent sans compte (l'enregistrement est proposé une fois, à la fin) et quand les verres entrent d'eux-mêmes au carnet. */
  onAdd: ((glass: Glass) => void) | null;
  onOpen: (id: string) => void;
}) {
  const { glasses, current } = event;
  const finished = event.status === 'terminee';
  /** Verre présenté par l'hôte ; null : aucun. */
  const now = glasses.find((g) => g.position === current)?.key ?? null;
  /** Repère du verre choisi par l'invité ; null : suivre l'hôte ; vide : tout replié. */
  const [chosen, setChosen] = useState<string | null>(null);
  const following = finished ? '' : (now ?? glasses.find((g) => !isDone(g))?.key ?? '');
  const [followed, setFollowed] = useState({ now, following });
  const shown = chosen === '' || glasses.some((g) => g.key === chosen) ? chosen : following;
  if (followed.now !== now || followed.following !== following) {
    setFollowed({ now, following });
    const was = chosen ?? followed.following;
    const writing = glasses.find((g) => g.key === was);
    if (open && writing && unfinished.has(draftKey(event, writing))) setChosen(was);
    else if (now !== null || finished) setChosen(null);
  }
  const list = useRef<HTMLOListElement>(null);
  const first = useRef(true);
  useEffect(() => {
    if (first.current) first.current = false;
    else if (now !== null) list.current?.scrollIntoView({ block: 'start' });
    // Seul un changement d'étape de l'hôte déplace l'écran.
  }, [now]);

  const rated = glasses.filter(isRated).length;
  const skipped = glasses.filter((g) => g.skipped).length;
  const later = (g: Glass) => {
    if (now !== null) return setChosen(g.key === now ? '' : null);
    setChosen(glasses.find((x) => x.position > g.position && !isDone(x))?.key ?? '');
  };
  const loved = glasses.filter((g) => g.rating === 5);
  // Familles aromatiques des verres appréciés, à partir de deux verres : un seul ne dit rien d'un goût.
  const aromas = new Map<string, number>();
  for (const g of glasses) if (g.rating !== null && g.rating >= 4) for (const s of g.sheet?.signature ?? []) aromas.set(s.label, (aromas.get(s.label) ?? 0) + 1);
  const liked = [...aromas].filter(([, n]) => n >= 2).sort((a, b) => b[1] - a[1]).slice(0, 3).map(([label]) => label);
  /** Verres dont un avis a un sens : servis, ou déjà appréciés, et pas écartés. */
  const concerned = glasses.filter((g) => isRated(g) || (g.served && !g.skipped));
  const waiting = event.account ? concerned.filter((g) => !isRated(g) && g.in_notebook).length : 0;
  const results = glasses.flatMap((g) =>
    g.results ? [{ position: g.position, name: glassLabel(g), thumb: g.sheet?.photo.thumb ?? null, results: g.results, mine: { rating: g.rating, perceptions: g.perceptions } }] : [],
  );
  return (
    <>
      {glasses.length > 0 && !finished && (
        <>
          <p className="glass-progress">
            <strong>
              {rated > 1 ? `${rated} verres évalués` : `${rated} verre évalué`} sur {glasses.length}
              {skipped > 0 && ` · ${skipped} pas goûté`}
            </strong>
            <progress max={glasses.length} value={rated} aria-label="Verres évalués" />
          </p>
          <nav className="glass-nav" aria-label="Verres">
            {glasses.map((g) => (
              <button key={g.key} type="button" className={g.key === now ? 'now' : undefined} aria-current={g.key === shown ? 'true' : undefined} aria-label={`${glassLabel(g)}${g.key === now ? ', en cours' : ''}${g.skipped ? ', pas goûté' : isDone(g) ? ', évalué' : ', à évaluer'}`} onClick={() => setChosen(g.key)}>
                <span aria-hidden="true">{g.skipped ? '–' : isDone(g) ? '✓' : g.position}</span>
                <small>Verre {g.position}</small>
              </button>
            ))}
          </nav>
        </>
      )}
      {open && now !== null && shown !== now && (
        <p className="glass-now" role="status">
          <button type="button" className="btn btn-primary" onClick={() => setChosen(null)}>
            Rejoindre le verre {current} en cours ›
          </button>
        </p>
      )}
      {finished && (
        <section className="event-recap" data-testid="bilan" aria-labelledby="bilan-titre">
          <div className="recap-mine">
            <h3 id="bilan-titre" className="sr-only">Ton bilan</h3>
            <p>
              <strong className="recap-count">
                {rated === 0 ? 'Aucun avis donné' : `${rated} avis sur ${plural(concerned.length, 'verre')}`}
              </strong>
              {skipped > 0 && <span className="muted"> · {skipped} pas goûté</span>}
            </p>
            {concerned.length > 0 && <progress max={concerned.length} value={rated} aria-label="Verres avec un avis" />}
            {loved.length > 0 && (
              <p className="recap-loved">
                <strong>{loved.length > 1 ? 'Tes coups de cœur' : 'Ton coup de cœur'}</strong>
                <span className="sr-only"> : </span>
                {loved.map((g) => g.name).join(', ')}
              </p>
            )}
            {liked.length > 0 && <p>Arômes appréciés : {liked.join(', ')}</p>}
          </div>
          {results.length > 0 && (
            <div className="recap-group">
              <div className="recap-head">
                <h3>Résultats du groupe</h3>
                <span className="muted small">Moyennes / 5</span>
              </div>
              <TastingRecap rows={results} axes={event.axes} apart />
            </div>
          )}
        </section>
      )}
      {finished && waiting > 0 && onComplete && (
        <button type="button" className="btn btn-primary fiche-wide glass-complete" onClick={onComplete}>
          Compléter mes évaluations
        </button>
      )}
      <Sheets folded={finished && glasses.length > 0} count={glasses.length}>
      <ol className="event-glasses" ref={list}>
        {glasses.filter((g) => finished || g.key === shown).map((g) => (
          <GlassRow
            key={`${g.key}-${g.revealed}`}
            draftKey={draftKey(event, g)}
            glass={g}
            axes={event.axes}
            open={open}
            finished={finished}
            expanded={g.key === shown}
            now={g.key === now}
            busy={busy}
            mine={event.account}
            onToggle={() => setChosen(g.key === shown ? '' : g.key)}
            onLater={() => later(g)}
            onOpen={onOpen}
            onRate={(opinion) => {
              // L'écran reste sur ce verre une fois l'avis enregistré.
              if (now === null) setChosen(g.key);
              onRate(g, opinion);
            }}
            onAdd={onAdd && (() => onAdd(g))}
          />
        ))}
      </ol>
      </Sheets>
    </>
  );
}

/** Après la soirée, les bouteilles et les avis se déplient sous le bilan ; pendant, seul le verre choisi est montré. */
function Sheets({ folded, count, children }: { folded: boolean; count: number; children: ReactNode }) {
  if (!folded) return children;
  return (
    <details className="glass-sheets" data-testid="fiches-et-avis">
      <summary>{count > 1 ? `Voir les ${count} bouteilles et mes avis` : 'Voir la bouteille et mon avis'}</summary>
      {children}
    </details>
  );
}

function GlassRow({ draftKey, glass, axes, open, finished, expanded, now, busy, mine, onToggle, onLater, onRate, onAdd, onOpen }: {
  /** Repère de la saisie en cours, retrouvée en revenant sur la dégustation. */
  draftKey: string;
  glass: Glass;
  axes: RefItem[];
  open: boolean;
  finished: boolean;
  expanded: boolean;
  /** Verre présenté par l'hôte. */
  now: boolean;
  busy: boolean;
  /** Participation d'un compte. */
  mine: boolean;
  onToggle: () => void;
  onLater: () => void;
  onRate: (opinion: GlassOpinion) => void;
  onAdd: (() => void) | null;
  onOpen: (id: string) => void;
}) {
  const saved = useMemo<GlassOpinion>(() => ({ rating: glass.rating, comment: glass.comment ?? '', perceptions: glass.perceptions }), [glass]);
  const [opinion, setOpinion] = useState<GlassOpinion>(() => unfinished.get<GlassOpinion>(draftKey) ?? saved);
  const { rating, comment, perceptions } = opinion;
  const [editing, setEditing] = useState(false);
  const patch = (p: Partial<GlassOpinion>) => setOpinion((o) => ({ ...o, ...p }));
  // Même avis dans un autre ordre de saisie, ou avec un espace de trop : rien de commencé.
  const plain = (o: GlassOpinion): GlassOpinion => ({ rating: o.rating, comment: o.comment.trim(), perceptions: Object.fromEntries(Object.entries(o.perceptions).sort(([a], [b]) => a.localeCompare(b))) });
  const changed = JSON.stringify(plain(opinion)) !== JSON.stringify(plain(saved));
  useEffect(() => unfinished.track(draftKey, changed ? opinion : saved, saved), [draftKey, changed, opinion, saved]);
  const done = isDone(glass);
  const state = finished
    ? glass.rating !== null
      ? RATING_LABELS[glass.rating]
      : done && !glass.skipped
        ? 'Avis enregistré, sans note'
        : glass.skipped
          ? 'Pas goûté'
          : !glass.served
            ? 'Prévu, non servi'
            : glass.in_notebook
              ? 'À évaluer'
              : 'Sans avis'
    : glass.skipped
      ? 'Pas goûté'
      : done
        ? 'Évalué'
        : changed && open
          ? 'Avis commencé'
          : 'À évaluer';
  const { sheet } = glass;
  return (
    <li className={`event-glass${now ? ' now' : ''}`} data-testid="verre">
      {finished && <button type="button" className="glass-head" aria-expanded={expanded} onClick={onToggle}>
        {finished && glass.revealed && <span className="glass-thumb">{sheet?.photo.thumb && <img src={sheet.photo.thumb} alt="" loading="lazy" />}</span>}
        <strong>{glassLabel(glass)}</strong>
        <span className="muted small">
          {now && 'En cours · '}
          {!glass.revealed && 'à découvrir · '}
          {state}
        </span>
      </button>}
      {expanded &&
        (glass.revealed ? (
          sheet && (
            <TastingSheet sheet={sheet} label={finished ? undefined : `Verre ${glass.position} · dévoilé`}>
              {glass.bottle && (
                <button type="button" className="link" onClick={() => onOpen(glass.bottle!)}>
                  Ouvrir dans la carte ›
                </button>
              )}
            </TastingSheet>
          )
        ) : (
          <div className="glass-blind" data-testid="verre-masque">
            <strong>Verre {glass.position}</strong>
            <span aria-hidden="true">?</span>
            <p>À découvrir</p>
            <p className="muted small">L’identité sera révélée par ton hôte.</p>
          </div>
        ))}
      {expanded && open && glass.skipped && (
        <button type="button" className="link" disabled={busy} onClick={() => onRate(opinion)}>
          Finalement goûté
        </button>
      )}
      {expanded && open && done && !glass.skipped && !changed && !editing && (
        <section className="tasting-block glass-mine" data-testid="mon-avis">
          <h4>Ton avis</h4>
          <p>
            <strong>{glass.rating !== null ? `${RATING_LABELS[glass.rating]} · ${glass.rating}/5` : 'Sans note'}</strong>
          </p>
          {glass.comment && <p>« {glass.comment} »</p>}
          {perceptionText(glass.perceptions, axes) && <p className="muted small">Perçu : {perceptionText(glass.perceptions, axes)}</p>}
          <button type="button" className="link" onClick={() => setEditing(true)}>
            Modifier mon avis ›
          </button>
        </section>
      )}
      {expanded && open && !glass.skipped && (!done || changed || editing) && (
        <div className="event-rate">
          <label className="field">
            <span>Ton appréciation</span>
            <select value={rating ?? ''} onChange={(e) => patch({ rating: e.target.value === '' ? null : Number(e.target.value) })}>
              <option value="">Sans note</option>
              {Object.entries(RATING_LABELS).map(([v, label]) => (
                <option key={v} value={v}>
                  {label}
                </option>
              ))}
            </select>
          </label>
          <AromaScales axes={axes} value={perceptions} onChange={(p) => patch({ perceptions: p })} />
          <label className="field">
            <span>Commentaire (facultatif)</span>
            <textarea rows={3} maxLength={1000} value={comment} onChange={(e) => patch({ comment: e.target.value })} />
          </label>
          <p className="muted small">Tes hôtes voient cet avis sans ton nom ; les autres invités, seulement les moyennes du groupe.</p>
          <div className="event-actions glass-actions">
            <button type="button" className="btn btn-primary" disabled={busy} onClick={() => (setEditing(false), onRate(opinion))}>
              Enregistrer mon avis
            </button>
            {!done && (
              <button type="button" className="btn" onClick={onLater}>
                Plus tard
              </button>
            )}
            {!done && !glass.in_notebook && (
              <button
                type="button"
                className="btn"
                disabled={busy}
                onClick={() => {
                  const empty = { rating: null, comment: '', perceptions: {} };
                  setOpinion(empty);
                  onRate({ ...empty, tasted: false });
                }}
              >
                Pas goûté
              </button>
            )}
          </div>
        </div>
      )}
      {!open && !finished && glass.rating !== null && <p className="muted small">Ton appréciation : {RATING_LABELS[glass.rating]}</p>}
      {!open && glass.comment && <p className="muted small">« {glass.comment} »</p>}
      {!open && perceptionText(glass.perceptions, axes) && <p className="muted small">Perçu : {perceptionText(glass.perceptions, axes)}</p>}
      {finished && changed && (
        <p className="small" data-testid="avis-non-enregistre">
          Pas enregistré avant la fin : {[rating !== null && RATING_LABELS[rating], comment && `« ${comment} »`, perceptionText(perceptions, axes)].filter(Boolean).join(' · ')}
        </p>
      )}
      {glass.results && glass.results.count + glass.results.unrated > 0 && (
        <p className="muted small" data-testid="resultats">
          Groupe : {plural(glass.results.count, 'note')}
          {glass.results.average !== null ? `, moyenne ${glass.results.average.toLocaleString('fr-CH', { minimumFractionDigits: 1 })} / 5` : ''}
          {glass.results.favourites ? `, ${glass.results.favourites} ${glass.results.favourites > 1 ? 'coups' : 'coup'} de cœur` : ''}
          {glass.results.unrated ? `, ${glass.results.unrated} avis sans note` : ''}
        </p>
      )}
      {finished && glass.in_notebook && mine && <p className="muted small">✓ Dans ton carnet</p>}
      {onAdd && glass.revealed && glass.can_add && !glass.in_notebook && (expanded || finished) && (
        <button type="button" className="link" disabled={busy} onClick={onAdd}>
          Ajouter à mon carnet
        </button>
      )}
    </li>
  );
}
