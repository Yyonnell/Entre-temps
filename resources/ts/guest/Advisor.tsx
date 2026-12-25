import { useDeferredValue, useMemo, useState } from 'react';
import { EMPTY_PREFS, LEVEL_LABELS, MAIN_AXES, MAX_RESULTS, recommend, type AdvisorPrefs, type Level } from './advisor';
import { photoLoaded } from './photo';
import { buildSynonyms } from './search';
import type { Catalog } from './types';

interface Props {
  catalog: Catalog;
  prefs: AdvisorPrefs;
  onChange: (prefs: AdvisorPrefs) => void;
  onOpen: (id: string, ids: string[]) => void;
}

function AxisSlider({ id, label, value, onChange }: { id: string; label: string; value: Level | undefined; onChange: (v: Level | undefined) => void }) {
  const text = value ? LEVEL_LABELS[value] : 'Sans préférence';
  return (
    <div className="advisor-axis">
      <label htmlFor={id}>
        {label} <span className="muted">{text}</span>
      </label>
      <input
        id={id}
        type="range"
        min={0}
        max={5}
        step={1}
        value={value ?? 0}
        aria-valuetext={text}
        onChange={(e) => {
          const n = Number(e.target.value);
          onChange(n === 0 ? undefined : (n as Level));
        }}
      />
    </div>
  );
}

/** « Me conseiller » : classement local instantané, actualisé à chaque changement (CDC §3.3). */
export function Advisor({ catalog, prefs, onChange, onOpen }: Props) {
  const [refine, setRefine] = useState(false);
  const deferred = useDeferredValue(prefs);
  const synonyms = useMemo(() => buildSynonyms(catalog.synonyms), [catalog.synonyms]);
  const familyLabels = useMemo(() => Object.fromEntries(catalog.families.map((f) => [f.key, f.label])), [catalog.families]);
  const result = useMemo(() => recommend(catalog.bottles, deferred, catalog.axes, synonyms, familyLabels), [catalog, deferred, synonyms, familyLabels]);
  const setAxis = (key: string, v: Level | undefined) => {
    const axes = { ...prefs.axes };
    if (v === undefined) delete axes[key];
    else axes[key] = v;
    onChange({ ...prefs, axes });
  };
  const main = catalog.axes.filter((a) => MAIN_AXES.includes(a.key));
  const others = catalog.axes.filter((a) => !MAIN_AXES.includes(a.key));
  const othersSet = others.filter((a) => prefs.axes[a.key] !== undefined).length;
  const ids = result.results.map((r) => r.bottle.id);
  const touched = prefs.text !== '' || prefs.category !== null || Object.keys(prefs.axes).length > 0;

  return (
    <div className="advisor">
      <div className="hero">
        <h1 className="card-title">
          Me <span>conseiller</span>
        </h1>
        <p className="muted">Quelques idées parmi les bouteilles de la carte, selon vos envies. Rien n’est enregistré.</p>
      </div>

      <div className="advisor-layout">
        <form className="advisor-prefs" role="search" aria-label="Mes préférences" onSubmit={(e) => e.preventDefault()}>
          <label className="field">
            <span>Votre envie</span>
            <input
              type="search"
              value={prefs.text}
              onChange={(e) => onChange({ ...prefs, text: e.target.value })}
              placeholder="Ex. fruité, sans tourbe"
              autoComplete="off"
            />
          </label>
          <label className="field">
            <span>Type de spiritueux</span>
            <select value={prefs.category ?? ''} onChange={(e) => onChange({ ...prefs, category: e.target.value || null })}>
              <option value="">Tous</option>
              {catalog.categories.map((c) => (
                <option key={c.key} value={c.key}>
                  {c.label}
                </option>
              ))}
            </select>
          </label>
          {main.map((a) => (
            <AxisSlider key={a.key} id={`axe-${a.key}`} label={a.label} value={prefs.axes[a.key]} onChange={(v) => setAxis(a.key, v)} />
          ))}
          <button type="button" className="btn advisor-refine" aria-expanded={refine} onClick={() => setRefine((v) => !v)}>
            Affiner mes préférences{othersSet ? ` (${othersSet})` : ''}
          </button>
          {refine && others.map((a) => <AxisSlider key={a.key} id={`axe-${a.key}`} label={a.label} value={prefs.axes[a.key]} onChange={(v) => setAxis(a.key, v)} />)}
          {touched && (
            <button type="button" className="btn" onClick={() => onChange(EMPTY_PREFS)}>
              Réinitialiser
            </button>
          )}
          <p className="muted advisor-hint">
            Les curseurs indiquent une intensité souhaitée, pas une note de qualité. Le texte comprend les saveurs, origines et noms de la carte, et les
            exclusions comme « sans tourbe ».
          </p>
        </form>

        <section className="advisor-results" aria-live="polite" aria-label="Suggestions">
          {result.ignoredWords.length > 0 && (
            <p className="muted" role="note">
              Non pris en compte : {result.ignoredWords.map((w) => `« ${w} »`).join(', ')} (aucune bouteille de la carte n’y correspond).
            </p>
          )}
          {result.unusableExclusions.length > 0 && (
            <p className="muted" role="note">
              Exclusion non vérifiable : {result.unusableExclusions.map((w) => `« ${w} »`).join(', ')} n’apparaît dans aucune fiche ; les suggestions ne
              garantissent pas son absence.
            </p>
          )}
          {result.neutral ? (
            <p className="muted">Indiquez une envie, un type ou un curseur : voici en attendant quelques bouteilles de la carte.</p>
          ) : (
            result.results.length > 0 && (
              <p className="muted">
                {result.results.length} suggestion{result.results.length > 1 ? 's' : ''} sur {result.considered} bouteille{result.considered > 1 ? 's' : ''}
                {result.excluded ? `, dont ${result.excluded} écartée${result.excluded > 1 ? 's' : ''} par vos exclusions` : ''}
                {result.results.length === MAX_RESULTS ? ' (les plus proches)' : ''}.
              </p>
            )
          )}
          {result.results.length === 0 ? (
            <div className="notice advisor-empty" role="status">
              <p>Aucune bouteille de la carte ne correspond vraiment à ces préférences.</p>
              <p className="muted">Essayez d’assouplir un curseur, de retirer une exclusion ou de choisir « Tous » les types.</p>
            </div>
          ) : (
            <ol className="advisor-list">
              {result.results.map((r) => (
                <li key={r.bottle.id} className="advisor-item">
                  <button type="button" className="advisor-open" onClick={() => onOpen(r.bottle.id, ids)}>
                    <span className={`bottle-photo${r.bottle.photo.thumb ? ' loading-photo' : ''}${r.bottle.photo.transparent ? ' cutout' : ''}`}>
                      {r.bottle.photo.thumb ? <img src={r.bottle.photo.thumb} alt="" loading="lazy" decoding="async" onLoad={photoLoaded} onError={photoLoaded} /> : <span aria-hidden="true">◈</span>}
                    </span>
                    <span className="advisor-name">
                      <strong>{r.bottle.name}</strong>
                      <span className="muted">{[r.bottle.category, r.bottle.country].filter(Boolean).join(' · ')}</span>
                    </span>
                  </button>
                  {r.bottle.character && <p className="advisor-character">{r.bottle.character}</p>}
                  {r.matches.length > 0 && <p className="advisor-why">Pourquoi : {r.matches.join(', ')}.</p>}
                  {r.compromises.length > 0 && <p className="advisor-tradeoff">Compromis : {r.compromises.join(' ; ')}.</p>}
                  {r.unknown.length > 0 && <p className="advisor-unknown muted">À savoir : {r.unknown.join(' ; ')}.</p>}
                  {r.versus && <p className="advisor-versus muted">{r.versus}</p>}
                </li>
              ))}
            </ol>
          )}
          <p className="muted advisor-hint">Des idées, sans obligation : dégustez à votre rythme.</p>
        </section>
      </div>
    </div>
  );
}
