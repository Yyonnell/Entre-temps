import { useId, useState } from 'react';

/** Échelle des fiches, de 0 (absent) à 5, commune aux invités et aux hôtes. */
export const INTENSITY = ['Absent', 'Très léger', 'Léger', 'Moyen', 'Marqué', 'Intense'];

/** Intensités perçues par axe ; un axe sans valeur n'est pas renseigné, il ne vaut jamais zéro. */
export type Perceptions = Record<string, number>;

interface AxisRef {
  key: string;
  label: string;
}

/** « Fumé intense · Boisé absent », dans l'ordre des fiches ; vide si rien n'est renseigné. */
export const perceptionText = (values: Perceptions | undefined, axes: AxisRef[]): string =>
  axes
    .filter((a) => values?.[a.key] !== undefined)
    .map((a) => `${a.label} ${INTENSITY[values![a.key]].toLowerCase()}`)
    .join(' · ');

/**
 * Saisie facultative de ce qui est perçu (décision 0067), à part de ce qui est apprécié. Repliée tant que rien n'est
 * renseigné : l'évaluation rapide reste rapide.
 */
export function AromaScales({ axes, value, onChange, always = false }: { axes: AxisRef[]; value: Perceptions; onChange: (v: Perceptions) => void; /** Jauges visibles d'emblée (hôtes). */ always?: boolean }) {
  const id = useId();
  const filled = axes.filter((a) => value[a.key] !== undefined).length;
  const [open, setOpen] = useState(filled > 0);
  if (axes.length === 0) return null;
  const set = (key: string, level: number | null) => {
    const next = { ...value };
    if (level === null) delete next[key];
    else next[key] = level;
    onChange(next);
  };
  const list = (
    <>
      <ul>
        {axes.map((a) => {
          const level = value[a.key];
          return (
            <li key={a.key} role="radiogroup" aria-label={a.label}>
              <span className="scale-label">{a.label}</span>
              {level === undefined ? (
                <span className="muted small">Non renseigné</span>
              ) : (
                <span className="scale-value">
                  {INTENSITY[level]}
                  <button type="button" className="aroma-clear" aria-label={`Effacer ${a.label}`} onClick={() => set(a.key, null)}>
                    ×
                  </button>
                </span>
              )}
              {/* L'échelle des profils et des fiches, à remplir : le rond pour « Absent », puis cinq crans. */}
              <span className="aroma-levels">
                {INTENSITY.map((label, n) => (
                  <label key={n} className={level !== undefined && (n === 0 ? level === 0 : n <= level) ? 'on' : undefined} title={label}>
                    <input type="radio" name={`${id}-${a.key}`} value={n} checked={level === n} aria-label={label} onChange={() => set(a.key, n)} />
                    <span aria-hidden="true">{n === 0 ? '0' : ''}</span>
                  </label>
                ))}
              </span>
            </li>
          );
        })}
      </ul>
      <p className="footnote">0 = absent. Une intensité non renseignée reste vide.</p>
    </>
  );
  const done = filled > 0 ? `${filled} sur ${axes.length}` : 'facultatif';
  if (always)
    return (
      <fieldset className="aroma-scales aroma-always" data-testid="echelles">
        <legend>
          Intensités perçues <span className="muted">{done}</span>
        </legend>
        {list}
      </fieldset>
    );
  return (
    <details className="aroma-scales" open={open} onToggle={(e) => setOpen(e.currentTarget.open)} data-testid="echelles">
      <summary>
        Intensités perçues <span className="muted">{done}</span>
      </summary>
      {list}
      <button type="button" className="btn aroma-close" onClick={() => setOpen(false)}>
        Replier les intensités
      </button>
    </details>
  );
}
