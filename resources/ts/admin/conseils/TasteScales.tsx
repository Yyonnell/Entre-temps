export interface Scale {
  key: string;
  label: string;
  /** Moyenne de ce que l'hôte apprécie, sur 5 ; `null` : inconnue, ce qui n'est pas zéro. */
  host: number | null;
  bottle?: number | null;
}

const at = (v: number) => `${(Math.max(0, Math.min(5, v)) / 5) * 100}%`;
const say = (v: number) => String(v).replace('.', ',');

/** Échelles de 0 à 5 en lecture seule : rond doré pour les goûts de l'hôte, losange ivoire pour la bouteille. */
export function TasteScales({ scales, compare = false, hostLabel = 'Vos goûts' }: { scales: Scale[]; compare?: boolean; hostLabel?: string }) {
  if (scales.length === 0) return null;
  return (
    <div className="taste-scales">
      <p className="taste-legend small" aria-hidden="true">
        <span>
          <i className="mark mark-host" /> {hostLabel}
        </span>
        {compare && (
          <span>
            <i className="mark mark-bottle" /> Cette bouteille
          </span>
        )}
      </p>
      <ul>
        {scales.map((s) => {
          const said = [s.host === null ? `${hostLabel.toLowerCase()} : non établi` : `${hostLabel.toLowerCase()} ${say(s.host)} sur 5`, ...(compare ? [s.bottle == null ? 'bouteille : non renseigné' : `bouteille ${say(s.bottle)} sur 5`] : [])];
          return (
            <li key={s.key}>
              <span className="taste-label">{s.label}</span>
              <span className="taste-track" aria-hidden="true">
                {s.host !== null && <i className="mark mark-host" style={{ left: at(s.host) }} />}
                {s.bottle != null && <i className="mark mark-bottle" style={{ left: at(s.bottle) }} />}
              </span>
              <span className="taste-value small" aria-hidden="true">
                {compare ? `${s.host === null ? '–' : say(s.host)} · ${s.bottle == null ? '–' : say(s.bottle)}` : s.host === null ? '–' : say(s.host)}
              </span>
              <span className="sr-only">{said.join(', ')}</span>
            </li>
          );
        })}
      </ul>
    </div>
  );
}
