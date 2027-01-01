import { useState } from 'react';
import { plural } from '../shared/tasting';
import { summarize } from './history';
import { RATING_LABELS, type Tasting } from './notebook';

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

/** Synthèse de ses propres avis sur une bouteille (décision 0089) : notes réellement données seulement. */
export function EvaluationSummary({ tastings }: { tastings: Tasting[] }) {
  const s = summarize(tastings);
  return (
    <div className="history-sum" data-testid="evaluations-synthese">
      <p className="history-average">
        {s.average === null ? 'Pas encore de note' : `${s.average.toLocaleString('fr-CH', { minimumFractionDigits: 1, maximumFractionDigits: 1 })} / 5`}
        {s.average !== null && <span className="muted small">{s.ratings > 1 ? `moyenne de ${s.ratings} notes` : `une seule note : ${RATING_LABELS[s.points[0]!.rating]}`}</span>}
      </p>
      <p className="small">
        {plural(s.tastings, 'dégustation')} · {s.opinions} avis · {plural(s.ratings, 'note')}
      </p>
      {s.points.length > 1 && (
        <>
          <p className="history-title">Évolution de mes notes</p>
          <RatingChart points={s.points} />
        </>
      )}
    </div>
  );
}
