import { useState } from 'react';

export type Open = (title: string, ids: string[] | undefined, reviews?: boolean) => void;

export interface Bar {
  label: string;
  count: number;
  ids: string[];
  unknown?: boolean;
  /** Mesure (moyenne…) : 0 est une vraie valeur, affichée ; sinon `count` est un effectif et 0 = rien à montrer. */
  measured?: boolean;
}

/** Lignes montrées d'emblée ; le reste s'ouvre sur geste. */
const SHOWN = 6;
/** Parts nommées de l'anneau ; au-delà, les suivantes sont réunies dans « Autres » (toujours détaillées en clair). */
const SLICES = 5;

/** Barres horizontales (une seule série) : libellé, barre proportionnelle, valeur ; « Non renseigné » à part. */
export function Bars({ title, note, rows, open, empty, format }: { title: string; note?: string; rows: Bar[]; open: Open; empty: string; format?: (r: Bar) => string }) {
  const [all, setAll] = useState(false);
  // Une ligne « Non renseigné » reste visible (avec ses références) même si rien d'autre n'est connu ;
  // une mesure égale à 0 est une valeur, distincte d'une absence de mesure (ligne absente).
  const visible = rows.filter((r) => (r.unknown ? r.count > 0 || r.ids.length > 0 : r.measured || r.count > 0));
  const known = visible.filter((r) => !r.unknown);
  const max = Math.max(1, ...visible.map((r) => r.count));
  // « Non renseigné » n'est jamais caché derrière « Voir ».
  const cut = known.length > SHOWN + 1 && !all;
  const shown = cut ? [...known.slice(0, SHOWN), ...visible.filter((r) => r.unknown)] : visible;
  return (
    <figure className="stats-chart" aria-label={title}>
      <figcaption>
        {title}
        {note && <small className="muted">{note}</small>}
      </figcaption>
      {known.length === 0 && <p className="muted small">{empty}</p>}
      {visible.length > 0 && (
        <ul className="stats-bars">
          {shown.map((r) => (
            <li key={r.label} className={r.unknown ? 'unknown' : undefined}>
              <button type="button" onClick={() => open(`${title} · ${r.label}`, r.ids)} title={`${r.label} : ${format ? format(r) : r.count}`}>
                <span className="stats-bar-label">{r.label}</span>
                <span className="stats-bar-track" aria-hidden="true">
                  <span className="stats-bar-fill" style={{ width: `${(r.count / max) * 100}%` }} />
                </span>
                <span className="stats-bar-value">{format ? format(r) : r.count}</span>
              </button>
            </li>
          ))}
        </ul>
      )}
      {known.length > SHOWN + 1 && (
        <button type="button" className="btn-link stats-more" aria-expanded={all} onClick={() => setAll(!all)}>
          {all ? 'Réduire' : `Voir les ${known.length - SHOWN} autres`}
        </button>
      )}
    </figure>
  );
}

const C = 60;
const OUTER = 56;
const INNER = 37;

function arc(from: number, to: number): string {
  // Un anneau complet ne peut pas être un seul arc : on s'arrête juste avant.
  const end = Math.min(to, from + 0.99999);
  const p = (t: number, r: number) => `${(C + r * Math.sin(2 * Math.PI * t)).toFixed(3)} ${(C - r * Math.cos(2 * Math.PI * t)).toFixed(3)}`;
  const large = end - from > 0.5 ? 1 : 0;
  return `M${p(from, OUTER)}A${OUTER} ${OUTER} 0 ${large} 1 ${p(end, OUTER)}L${p(end, INNER)}A${INNER} ${INNER} 0 ${large} 0 ${p(from, INNER)}Z`;
}

/**
 * Anneau de répartition (décision 0072) : la légende porte les noms, les valeurs et les gestes ; l'anneau n'est qu'une
 * image, masquée aux lecteurs d'écran. Chaque référence compte une fois : ne pas l'utiliser pour des groupes qui se recoupent.
 */
export function Ring({ title, note, rows, open, empty }: { title: string; note?: string; rows: Bar[]; open: Open; empty: string }) {
  const known = rows.filter((r) => !r.unknown && r.count > 0);
  const unknown = rows.filter((r) => r.unknown && r.count > 0);
  // Une seule catégorie de trop garde son nom ? Non : la palette contrôlée s'arrête à cinq couleurs.
  const rest = known.slice(SLICES);
  const slices = [
    ...known.slice(0, SLICES).map((r, i) => ({ ...r, tone: `tone-${i + 1}`, detail: '' })),
    ...(rest.length > 0
      ? [{ label: 'Autres', count: rest.reduce((n, r) => n + r.count, 0), ids: rest.flatMap((r) => r.ids), tone: 'tone-other', detail: rest.map((r) => `${r.label} ${r.count}`).join(', ') }]
      : []),
    ...unknown.map((r) => ({ ...r, tone: 'tone-unknown', detail: '' })),
  ];
  const total = slices.reduce((n, r) => n + r.count, 0);
  const starts = slices.map((_, i) => slices.slice(0, i).reduce((n, r) => n + r.count, 0) / Math.max(1, total));
  return (
    <figure className="stats-chart" aria-label={title}>
      <figcaption>
        {title}
        {note && <small className="muted">{note}</small>}
      </figcaption>
      {total === 0 ? (
        <p className="muted small">{empty}</p>
      ) : (
        <div className="stats-ring">
          <svg viewBox="0 0 120 120" aria-hidden="true">
            {slices.map((r, i) => (
              <path key={r.label} className={r.tone} d={arc(starts[i], starts[i] + r.count / total)} onClick={() => open(`${title} · ${r.label}`, r.ids)}>
                <title>{`${r.label} : ${r.count}`}</title>
              </path>
            ))}
            <text x={C} y={C - 2}>
              {total}
            </text>
            <text x={C} y={C + 12} className="unit">
              {total > 1 ? 'références' : 'référence'}
            </text>
          </svg>
          <ul>
            {slices.map((r) => (
              <li key={r.label}>
                <button type="button" onClick={() => open(`${title} · ${r.label}`, r.ids)}>
                  <span className={`stats-swatch ${r.tone}`} aria-hidden="true" />
                  <span>
                    {r.label}
                    {r.detail && <small className="muted">{r.detail}</small>}
                  </span>
                  <span className="stats-bar-value">
                    {r.count} · {percent(r.count, total)}
                  </span>
                </button>
              </li>
            ))}
          </ul>
        </div>
      )}
    </figure>
  );
}

function percent(n: number, total: number): string {
  const p = (100 * n) / total;
  return p < 1 ? 'moins de 1\u00a0%' : `${Math.round(p)}\u00a0%`;
}

export interface Column {
  key: string;
  /** Repère court sous la colonne, et ligne facultative dessous (année). */
  label: string;
  sub?: string;
  /** Nom complet, dit et affiché avec la valeur. */
  name: string;
  /** null : quelque chose existe mais sa valeur est inconnue (hachures) ; 0 : vraiment rien. */
  value: number | null;
  text: string;
  ids: string[];
}

/** Évolution dans le temps, une seule série : la colonne visée ou touchée est lue en clair sous le graphique. */
export function Columns({ title, columns, open, format }: { title: string; columns: Column[]; open: Open; format: (v: number) => string }) {
  const max = Math.max(0, ...columns.map((c) => c.value ?? 0));
  const peak = columns.reduce<Column | null>((a, c) => ((c.value ?? 0) > (a?.value ?? 0) ? c : a), null);
  const [aimed, setAimed] = useState<string | null>(null);
  const read = columns.find((c) => c.key === aimed) ?? peak ?? [...columns].reverse().find((c) => c.ids.length > 0);
  return (
    <div className="stats-columns-wrap">
      {max > 0 && <p className="stats-axis muted" aria-hidden="true">{format(max)}</p>}
      <ul className="stats-columns" aria-label={title}>
        {columns.map((c) => (
          <li key={c.key}>
            <button
              type="button"
              aria-label={`${c.name} : ${c.text}`}
              aria-disabled={c.ids.length === 0}
              className={read?.key === c.key ? 'read' : undefined}
              onPointerEnter={() => setAimed(c.key)}
              onFocus={() => setAimed(c.key)}
              onClick={() => {
                setAimed(c.key);
                open(`${title} · ${c.name}`, c.ids);
              }}
            >
              <span className="stats-column-track" aria-hidden="true">
                {c.value === null ? <span className="stats-column-fill unknown" /> : c.value > 0 && <span className="stats-column-fill" style={{ height: `${(c.value / max) * 100}%` }} />}
              </span>
              <span className="stats-column-label" aria-hidden="true">
                {c.label}
                <small>{c.sub ?? '\u00a0'}</small>
              </span>
            </button>
          </li>
        ))}
      </ul>
      {read && (
        <p className="stats-readout" data-testid="stats-lecture">
          <strong>{read.name}</strong> : {read.text}
        </p>
      )}
    </div>
  );
}
