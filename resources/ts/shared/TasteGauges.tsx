import { useState } from 'react';
import { Icon } from './Icon';

/** Réglage posé à la main : un niveau de 1 à 5, « ignore », ou rien (la déduction parle). */
export type Setting = number | 'ignore' | null;

export interface Gauge {
  key: string;
  label: string;
  /** Ce que les avis donnent (moyenne, déduction ou niveau précisé par l'analyse) ; null : inconnu, jamais zéro. */
  deduced: number | null;
  /** Précisé par l'analyse gardée. */
  refined?: boolean;
  setting: Setting;
}

const say = (v: number) => String(v).replace('.', ',');
const shown = (g: Gauge, s: Setting) => (s === 'ignore' ? null : (s ?? g.deduced));
const text = (g: Gauge, s: Setting) => {
  const v = shown(g, s);
  return v === null ? (s === 'ignore' ? 'Ignoré' : 'Inconnu') : `${say(v)}/5${s === null && g.refined ? '*' : ''}`;
};

/**
 * Huit jauges communes aux goûts des invités et des hôtes (direction artistique du 01.01) : lues, puis ajustées sur place.
 * Rien ne part avant « Valider » ; « Annuler » rend tout tel quel. Un réglage ne change ni une note ni une moyenne.
 */
export function TasteGauges({
  gauges,
  tu = false,
  caption,
  scope,
  busy,
  onSave,
  locked,
}: {
  gauges: Gauge[];
  tu?: boolean;
  /** D'où viennent ces niveaux. */
  caption: string;
  /** Portée d'un réglage, dite pendant l'ajustement. */
  scope: string;
  busy: boolean;
  /** Tous les réglages de ce profil ; rend vrai une fois enregistrés. */
  onSave: (settings: Record<string, number | 'ignore'>) => Promise<boolean>;
  /** Vue seulement informative : pourquoi, et où ajuster. */
  locked?: { text: string; label: string; onClick: () => void };
}) {
  const [draft, setDraft] = useState<Record<string, Setting> | null>(null);
  const settingOf = (g: Gauge) => (draft ? (draft[g.key] ?? null) : g.setting);
  const changed = draft ? gauges.filter((g) => (draft[g.key] ?? null) !== g.setting) : [];
  const set = (key: string, v: Setting) => setDraft((d) => ({ ...d, [key]: v }));
  const save = async (next: Record<string, Setting>) => {
    const settings = Object.fromEntries(Object.entries(next).flatMap(([k, v]) => (v === null ? [] : [[k, v]])));
    if (await onSave(settings)) setDraft(null);
  };
  const pips = (v: number) =>
    [1, 2, 3, 4, 5].map((i) => <span key={i} className={i <= Math.round(v) ? 'on' : ''} />);
  return (
    <section className={draft ? 'card-block gauges editing' : 'card-block gauges'} aria-labelledby="gouts-jauges" data-testid="jauges">
      <h2 id="gouts-jauges">Mes préférences</h2>
      <p className="muted small">{draft ? `${tu ? 'Touche' : 'Touchez'} une jauge pour ajuster ${tu ? 'ton' : 'votre'} profil. ${scope}` : caption}</p>
      <ul>
        {gauges.map((g) => {
          const s = settingOf(g);
          const v = shown(g, s);
          const moved = draft !== null && s !== g.setting;
          return (
            <li key={g.key} className={moved ? 'moved' : undefined} data-testid="profil-echelle" data-axis={g.key}>
              <span className="gauge-label">{g.label}</span>
              {draft ? (
                <span className="gauge-pick" role="radiogroup" aria-label={g.label}>
                  {[1, 2, 3, 4, 5].map((i) => (
                    <label key={i} className={v !== null && i <= Math.round(v) ? 'on' : undefined}>
                      <input type="radio" name={`jauge-${g.key}`} value={i} checked={s === i} onChange={() => set(g.key, i)} onClick={() => set(g.key, i)} aria-label={`${i} sur 5`} />
                      <span aria-hidden="true" />
                    </label>
                  ))}
                </span>
              ) : v === null ? (
                <span className="scale unknown" aria-hidden="true" />
              ) : (
                <span className="scale" role="meter" aria-valuemin={0} aria-valuemax={5} aria-valuenow={v} aria-label={g.label}>
                  {pips(v)}
                </span>
              )}
              <span className="gauge-value">
                {text(g, s)}
                {typeof s === 'number' && <span className="sr-only"> (réglé par {tu ? 'toi' : 'vous'})</span>}
              </span>
              {draft && (
                <span className="gauge-more">
                  <button type="button" className="link" aria-pressed={s === null} disabled={s === null} onClick={() => set(g.key, null)} aria-label={`${g.label} : revenir à la déduction`}>
                    Déduction{g.deduced !== null ? ` (${say(g.deduced)}/5)` : ''}
                  </button>
                  <button type="button" className="link" aria-pressed={s === 'ignore'} disabled={s === 'ignore'} onClick={() => set(g.key, 'ignore')} aria-label={`${g.label} : ne pas en tenir compte`}>
                    Ignorer
                  </button>
                </span>
              )}
            </li>
          );
        })}
      </ul>
      {!draft && gauges.some((g) => g.setting === null && g.refined) && <p className="footnote">* Précisé par l’analyse de Charles.</p>}
      {!draft && gauges.some((g) => typeof g.setting === 'number') && (
        <p className="footnote">
          Réglé par {tu ? 'toi' : 'vous'} : {gauges.filter((g) => typeof g.setting === 'number').map((g) => g.label).join(', ')}.
        </p>
      )}
      {draft ? (
        <>
          {changed.length > 0 && (
            <p className="gauge-changes small" role="status">
              {changed.map((g) => `${g.label} : ${text(g, g.setting)} devient ${text(g, draft[g.key] ?? null)}`).join(' · ')}
            </p>
          )}
          <div className="gauge-actions">
            <button type="button" className="btn" disabled={busy} onClick={() => setDraft(null)}>
              Annuler
            </button>
            <button type="button" className="btn btn-primary" disabled={busy || changed.length === 0} onClick={() => void save(draft)}>
              Valider
            </button>
          </div>
          {gauges.some((g) => g.setting !== null) && (
            <button type="button" className="link" disabled={busy} onClick={() => void save({})}>
              Réinitialiser mes corrections
            </button>
          )}
        </>
      ) : locked ? (
        <p className="muted small gauge-locked">
          {locked.text}{' '}
          <button type="button" className="link" onClick={locked.onClick}>
            {locked.label}
          </button>
        </p>
      ) : (
        <button type="button" className="gauge-open" disabled={busy} onClick={() => setDraft(Object.fromEntries(gauges.map((g) => [g.key, g.setting])))}>
          <Icon name="pencil" />
          Ajuster mes préférences
          <span className="chevron" aria-hidden="true">
            ›
          </span>
        </button>
      )}
    </section>
  );
}
