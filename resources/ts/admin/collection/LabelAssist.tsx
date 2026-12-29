import { useEffect, useMemo, useRef, useState } from 'react';
import { httpMessage } from '../../shared/http';
import { LiveAiNote, useLiveAi } from '../ia/live';
import type { BottleForm } from './api';
import { FIELDS } from '../ia/IaReview';
import { ORIGIN, readLabels, type Filled, type Reading } from './labels';

/**
 * Étapes 2 et 3 de l'ajout par photo (décision 0078) : contre-étiquette et page facultatives, puis UNE analyse demandée. Elle
 * préremplit le formulaire, qui reste entièrement modifiable ; sans IA, la saisie manuelle reste complète.
 */
export function LabelAssist({
  face,
  form,
  filled,
  onReading,
  onStale,
  onName,
}: {
  face: File | null;
  form: BottleForm;
  filled: Filled;
  /** Rend les champs déjà saisis par l'hôte, donc gardés. */
  onReading: (r: Reading) => (keyof BottleForm)[];
  /** Contre-étiquette changée : les suggestions des anciennes photos sont retirées. */
  onStale: () => void;
  onName: (name: string) => void;
}) {
  const { state, active, refresh } = useLiveAi();
  const [back, setBack] = useState<File | null>(null);
  const [link, setLink] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [last, setResult] = useState<{ reading: Reading; kept: (keyof BottleForm)[]; face: File; back: File | null } | null>(null);
  const backUrl = useMemo(() => (back ? URL.createObjectURL(back) : null), [back]);
  useEffect(() => () => void (backUrl && URL.revokeObjectURL(backUrl)), [backUrl]);

  // Photos affichées maintenant ; vide une fois la fiche enregistrée ou fermée.
  const shownNow = useRef<{ face: File | null; back: File | null } | null>(null);
  useEffect(() => {
    shownNow.current = { face, back };
    return () => {
      shownNow.current = null;
    };
  }, [face, back]);

  // Une lecture ne vaut que pour les photos affichées.
  const result = last && last.face === face && last.back === back ? last : null;

  const analyse = async () => {
    if (!face) return;
    setBusy(true);
    setError(null);
    try {
      const reading = await readLabels(face, back, link);
      // Réponse arrivée trop tard : elle parle d'une autre bouteille que celle affichée.
      if (!shownNow.current) return;
      if (shownNow.current.face !== face || shownNow.current.back !== back) {
        setError('Une photo a changé pendant l’analyse : relancez-la.');
        return;
      }
      setResult({ reading, kept: reading.message && reading.fields.length === 0 ? [] : onReading(reading), face, back });
    } catch (e) {
      setError(httpMessage(e, 'L’analyse n’a pas abouti.'));
    } finally {
      setBusy(false);
      refresh();
    }
  };

  const shown = Object.entries(filled).filter(([k, f]) => k !== 'story_title' && form[k as keyof BottleForm] === f?.value) as [keyof BottleForm, { origin: 'etiquette' | 'page' | 'deduit' }][];
  const names = (keys: string[]) => keys.map((k) => FIELDS[k] ?? (k === 'story_text' ? 'Histoire' : k)).join(', ');

  return (
    <fieldset className="editor-block" data-testid="lecture-photos">
      <legend>Analyse par l’IA (facultative)</legend>
      <LiveAiNote state={state} />
      {active && (
        <>
          {backUrl && <img className="editor-photo-preview" src={backUrl} alt="Aperçu de la contre-étiquette" />}
          <label className="btn">
            {back ? `Contre-étiquette : ${back.name}` : 'Ajouter la contre-étiquette…'}
            <input className="sr-only" type="file" accept="image/jpeg,image/png,image/webp" onChange={(e) => (setBack(e.target.files?.[0] ?? null), onStale())} />
          </label>
          <p className="muted small">Elle sert seulement à l’analyse : ni enregistrée, ni publiée.</p>
          <div className="field">
            <label htmlFor="f-lien-page">Page du producteur ou d’un marchand (facultatif)</label>
            <input id="f-lien-page" type="url" inputMode="url" placeholder="https://…" maxLength={500} value={link} onChange={(e) => setLink(e.target.value)} />
          </div>
          <button className="btn btn-primary" type="button" disabled={busy || !face} onClick={() => void analyse()}>
            {busy ? 'Analyse en cours…' : result ? 'Relancer l’analyse' : 'Analyser avec l’IA'}
          </button>
          <p className="muted small">
            {face ? 'Un seul appel. ' : 'Choisissez d’abord la photo de face. '}L’IA lit vos photos et la page collée ; elle ne cherche pas sur Internet.
          </p>
        </>
      )}
      {error && (
        <p className="error" role="alert">
          {error}
        </p>
      )}
      {last && !result && face && !busy && !error && (
        <p className="muted small" role="status">
          Photo changée : les suggestions de l’analyse précédente sont retirées, votre saisie est gardée. Relancez l’analyse.
        </p>
      )}
      {result && (
        <div role="status" data-testid="lecture-resultat">
          {result.reading.message && <p>{result.reading.message}</p>}
          {result.reading.page_message && <p className="muted small">{result.reading.page_message}</p>}
          {result.reading.candidates.length > 0 && (
            <div role="group" aria-label="Quelle bouteille ?">
              <p>
                <strong>Plusieurs bouteilles sont possibles. Laquelle est-ce ?</strong> Sinon, saisissez son nom ci-dessous.
              </p>
              <div className="chips">
                {result.reading.candidates.map((c) => (
                  <button key={c} type="button" className="btn btn-pill" aria-pressed={form.name === c} onClick={() => onName(c)}>
                    {c}
                  </button>
                ))}
              </div>
            </div>
          )}
          {shown.length > 0 && (
            <>
              <p>Fiche préremplie, à relire :</p>
              <ul className="plain-list small">
                {(['etiquette', 'page', 'deduit'] as const).map((o) => {
                  const keys = shown.filter(([, f]) => f.origin === o).map(([k]) => k);
                  return keys.length === 0 ? null : (
                    <li key={o}>
                      {names(keys)} : <em>{o === 'page' && result.reading.page ? `lu sur ${result.reading.page.site}` : ORIGIN[o]}</em>
                    </li>
                  );
                })}
              </ul>
            </>
          )}
          {result.kept.length > 0 && <p className="muted small">Votre saisie est gardée : {names(result.kept)}.</p>}
          {result.reading.story && result.reading.page && form.story_text === result.reading.story.text && (
            <p className="muted small">
              Anecdote : extrait mot pour mot de{' '}
              <a href={result.reading.page.url} target="_blank" rel="noreferrer noopener">
                {result.reading.page.site}
              </a>
              , à valider plus bas.
            </p>
          )}
          {!result.reading.story && !result.reading.message && <p className="muted small">Pas d’anecdote : aucun fait écrit à citer.</p>}
        </div>
      )}
    </fieldset>
  );
}
