import { useEffect, useMemo, useRef, useState } from 'react';
import { plural } from '../shared/tasting';
import { sameBottle, summarize, type HistoryOf } from './history';
import { isPending, RATING_LABELS, type NotebookData, type TastingInput } from './notebook';
import { useNotebookRun, type NotebookOps } from './notebookOps';
import { visibility } from './reviews';
import { TastingCard, Thumb } from './TastingCard';
import { TastingForm } from './TastingForm';
import type { PublicBottle, RefItem } from './types';
import { unfinished } from './unfinished';

const short = (iso: string) => new Date(`${iso}T12:00:00`).toLocaleDateString('fr-CH', { day: 'numeric', month: 'short', year: 'numeric' });
const W = 320;
const H = 120;
const PAD = 18;

/** Notes dans l'ordre du temps : les seuls points donnés, sans tendance ni valeur inventée. Le détail est dans la liste. */
function RatingChart({ points }: { points: { id: string; on: string; rating: number }[] }) {
  const time = points.map((p) => Date.parse(p.on));
  const span = time.at(-1)! - time[0]!;
  const x = (i: number) => PAD + (W - 2 * PAD) * (span > 0 ? (time[i]! - time[0]!) / span : i / (points.length - 1));
  const y = (r: number) => H - PAD - ((r - 1) / 4) * (H - 2 * PAD);
  const [shown, setShown] = useState<number | null>(null);
  const at = shown !== null && points[shown] ? shown : points.length - 1;
  return (
    <figure className="history-chart">
      <figcaption className="small">
        <strong>{points[at]!.rating} / 5</strong> · {short(points[at]!.on)}
      </figcaption>
      <svg viewBox={`0 0 ${W} ${H}`} role="img" aria-label={`Tes notes dans le temps : ${points.map((p) => `${short(p.on)}, ${p.rating} sur 5`).join(' ; ')}`} onPointerLeave={() => setShown(null)}>
        {[1, 3, 5].map((r) => (
          <g key={r}>
            <line className="grid" x1={PAD} x2={W - PAD} y1={y(r)} y2={y(r)} />
            <text x={2} y={y(r) + 4}>
              {r}
            </text>
          </g>
        ))}
        <polyline points={points.map((p, i) => `${x(i)},${y(p.rating)}`).join(' ')} />
        {points.map((p, i) => (
          <g key={p.id} onPointerEnter={() => setShown(i)} onPointerDown={() => setShown(i)}>
            <circle className="hit" cx={x(i)} cy={y(p.rating)} r={16} />
            <circle className={i === at ? 'dot on' : 'dot'} cx={x(i)} cy={y(p.rating)} r={5} />
          </g>
        ))}
      </svg>
      <p className="history-dates muted small" aria-hidden="true">
        <span>{short(points[0]!.on)}</span>
        <span>{short(points.at(-1)!.on)}</span>
      </p>
    </figure>
  );
}

/**
 * « Mes évaluations » d'une bouteille (décision 0089) : ses propres entrées seulement, par-dessus la fiche ou le carnet, qui
 * restent tels quels derrière.
 */
export function BottleHistory({
  of,
  live,
  data,
  ops,
  device,
  families,
  axes,
  onClose,
  onStale,
  onNotice,
}: {
  of: HistoryOf;
  live: PublicBottle | undefined;
  data: NotebookData;
  ops: NotebookOps;
  /** Sans compte. */
  device: boolean;
  families: RefItem[];
  axes: RefItem[];
  onClose: () => void;
  onStale: () => void;
  onNotice: (text: string) => void;
}) {
  const dialog = useRef<HTMLDivElement>(null);
  const { busy, error, run } = useNotebookRun(ops, onStale, onNotice);
  const [editing, setEditing] = useState<string | null>(null);
  const formKey = `fiche:${live?.id}`;
  const [adding, setAdding] = useState(() => live !== undefined && unfinished.has(formKey));
  const familyLabel = useMemo(() => new Map(families.map((f) => [f.key, f.label])), [families]);
  const mine = data.tastings.filter((t) => sameBottle(of, t.bottle)).sort((a, b) => b.tastedOn.localeCompare(a.tastedOn));
  const s = summarize(mine);

  useEffect(() => dialog.current?.focus({ preventScroll: true }), []);
  useEffect(() => {
    const onKey = (e: KeyboardEvent) => e.key === 'Escape' && onClose();
    window.addEventListener('keydown', onKey);
    return () => window.removeEventListener('keydown', onKey);
  }, [onClose]);

  const add = (input: TastingInput) =>
    void run(async () => {
      await ops.add(live!, input, unfinished.attempt(formKey), mine.some(isPending));
      unfinished.forget(formKey);
      setAdding(false);
      return 'Dégustation ajoutée.';
    });

  return (
    <div className="fiche-backdrop history-backdrop">
      <div className="fiche" role="dialog" aria-modal="true" aria-labelledby="historique-titre" tabIndex={-1} ref={dialog} data-testid="mes-evaluations">
        <div className="fiche-bar">
          <span className="fiche-kicker" id="historique-titre">
            Mes évaluations
          </span>
          <button type="button" className="btn btn-pill" onClick={onClose}>
            ‹ Retour
          </button>
        </div>
        <div className="fiche-scroll carnet history">
          <div className="carnet-item-head">
            <Thumb bottle={live} />
            <div>
              <h2>{live?.name ?? of.name}</h2>
              {live && <p className="muted small">{[live.category, live.country].filter(Boolean).join(' · ')}</p>}
            </div>
          </div>
          <div className="history-sum" data-testid="evaluations-synthese">
            <p className="history-average">
              {s.average === null ? 'Pas encore de note' : `${s.average.toLocaleString('fr-CH', { minimumFractionDigits: 1, maximumFractionDigits: 1 })} / 5`}
              {s.average !== null && <span className="muted small">{s.ratings > 1 ? `moyenne de ${s.ratings} notes` : `une seule note : ${RATING_LABELS[s.points[0]!.rating]}`}</span>}
            </p>
            <p className="small">
              {plural(s.tastings, 'dégustation')} · {s.opinions} avis · {plural(s.ratings, 'note')}
            </p>
            {s.points.length > 1 && <RatingChart points={s.points} />}
          </div>
          {live &&
            (adding ? (
              <TastingForm families={families} axes={axes} notice={visibility(null, device)} submitLabel="Enregistrer" busy={busy} draftKey={formKey} onCancel={() => setAdding(false)} onSubmit={add} />
            ) : (
              <button type="button" className="btn btn-primary" disabled={busy} onClick={() => setAdding(true)}>
                Ajouter une dégustation
              </button>
            ))}
          {error && (
            <p className="carnet-error" role="alert">
              {error}
            </p>
          )}
          {mine.length === 0 ? (
            <p className="muted">Aucune dégustation de cette bouteille dans ton carnet.</p>
          ) : (
            <ul className="carnet-list">
              {mine.map((t) => (
                <TastingCard key={t.id} tasting={t} live={live} within="bottle" families={familyLabel} axes={axes} ops={ops} run={run} busy={busy} editing={editing === t.id} onEdit={setEditing} />
              ))}
            </ul>
          )}
        </div>
      </div>
    </div>
  );
}
