/** Une valeur connue, de 1 à 5 (0 à 5 pour une moyenne). */
export interface RadarPoint {
  key: string;
  label: string;
  value: number;
}

const SIZE = 380;
const HEIGHT = 280;
const RADIUS = 92;
const CX = SIZE / 2;
const CY = HEIGHT / 2;

const at = (i: number, n: number, r: number) => {
  const angle = -Math.PI / 2 + (2 * Math.PI * i) / n;
  return { x: CX + r * Math.cos(angle), y: CY + r * Math.sin(angle) };
};
const shown = (v: number) => String(v).replace('.', ',');
const path = (points: { x: number; y: number }[]) => points.map((p) => `${p.x.toFixed(1)},${p.y.toFixed(1)}`).join(' ');

/**
 * Vue d'ensemble du profil gustatif (décision 0057), en complément des échelles qui donnent les mêmes valeurs en
 * clair. Seuls les niveaux connus y figurent : un axe inconnu n'est jamais dessiné à zéro. Il en faut trois au moins.
 */
export function Radar({ points, title = 'Profil gustatif' }: { points: RadarPoint[]; title?: string }) {
  const n = points.length;
  if (n < 3) return null;
  const summary = points.map((p) => `${p.label} ${shown(p.value)} sur 5`).join(', ');
  return (
    <svg className="radar" viewBox={`0 0 ${SIZE} ${HEIGHT}`} role="img" aria-label={`${title} : ${summary}`} data-testid="profil-radar">
      {[1, 2, 3, 4, 5].map((level) => (
        <polygon key={level} className="radar-grid" points={path(points.map((_, i) => at(i, n, (RADIUS * level) / 5)))} />
      ))}
      {points.map((p, i) => {
        const end = at(i, n, RADIUS);
        return <line key={p.key} className="radar-grid" x1={CX} y1={CY} x2={end.x} y2={end.y} />;
      })}
      <polygon className="radar-area" points={path(points.map((p, i) => at(i, n, (RADIUS * p.value) / 5)))} />
      {points.map((p, i) => {
        const dot = at(i, n, (RADIUS * p.value) / 5);
        const label = at(i, n, RADIUS + 14);
        const side = Math.abs(label.x - CX) < 12 ? 'middle' : label.x > CX ? 'start' : 'end';
        return (
          <g key={p.key}>
            <circle className="radar-dot" cx={dot.x} cy={dot.y} r={4}>
              <title>{`${p.label} : ${shown(p.value)} sur 5`}</title>
            </circle>
            <text className="radar-label" x={label.x} y={label.y} textAnchor={side} dominantBaseline="middle">
              {p.label.split(' / ').map((line, k, all) => (
                <tspan key={line} x={label.x} dy={k === 0 ? `${(all.length - 1) * -0.6}em` : '1.2em'}>
                  {line}
                </tspan>
              ))}
            </text>
          </g>
        );
      })}
    </svg>
  );
}
