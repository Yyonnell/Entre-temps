import { useEffect, useMemo, useRef, useState } from 'react';
import { httpMessage } from '../../shared/http';
import { LiveAiNote, useLiveAi } from '../ia/live';
import type { BottleForm } from './api';
import { FIELDS } from '../ia/IaReview';
import { gaps, ORIGIN, proofsOf, readLabels, untouchedByHost, type Filled, type Origin, type Reading, type Research, type SearchOptions } from './labels';

const LABELS: Record<string, string> = { ...FIELDS, story_text: 'Histoire', subcategory: 'Sous-catégorie', families: 'Familles aromatiques', tags: 'Mots-clés', type_details: 'Détails propres au type' };
const names = (keys: string[]) => keys.map((k) => LABELS[k] ?? k).join(', ');
const SITE = { autre: 'autre bouteille ou page générale', refuse: 'lecture refusée par le site', illisible: 'page illisible' };

/** Une relance s'ajoute à la recherche précédente ; un champ trouvé entre-temps n'est plus en désaccord. */
const joined = (before: Research | null, r: Research): Research =>
  before === null
    ? r
    : {
        ...r,
        story: r.story ?? before.story,
        sources: [...before.sources, ...r.sources.filter((s) => !before.sources.some((b) => b.url === s.url))],
        sites: [...(before.sites ?? []), ...(r.sites ?? [])],
        conflicts: [...(before.conflicts ?? []).filter((c) => !(r.conflicts ?? []).some((n) => n.field === c.field && n.detail === c.detail)), ...(r.conflicts ?? [])],
      };

/**
 * Étapes 2 et 3 de l'ajout par photo (décision 0078) : contre-étiquette et page facultatives, puis UNE analyse demandée. Elle
 * préremplit le formulaire, qui reste entièrement modifiable ; sans IA, la saisie manuelle reste complète.
 */
export function LabelAssist({
  face,
  form,
  filled,
  has,
  onReading,
  onSearch,
  searched,
  onStale,
  onName,
}: {
  face: File | null;
  form: BottleForm;
  filled: Filled;
  /** Ce que le type de spiritueux propose : style et caractéristiques propres. */
  has: { subcategories: boolean; details: Record<string, string> };
  /** Rend les champs déjà saisis par l'hôte, donc gardés. */
  onReading: (r: Reading) => (keyof BottleForm)[];
  /** Cherche la bouteille nommée sur plusieurs sites et complète le formulaire (décision 0079). */
  onSearch: (still: () => boolean, options?: SearchOptions) => Promise<Research>;
  /** La fiche décrit toujours la bouteille de la dernière recherche. */
  searched: boolean;
  /** Contre-étiquette changée : les suggestions des anciennes photos sont retirées. */
  onStale: () => void;
  onName: (name: string) => void;
}) {
  const { state, active, refresh } = useLiveAi();
  const [back, setBack] = useState<File | null>(null);
  const [link, setLink] = useState('');
  const [busy, setBusy] = useState<'photos' | 'web' | null>(null);
  const [web, setWeb] = useState(true);
  const [lastFound, setFound] = useState<Research | null>(null);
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

  // Bouteille changée depuis la recherche : ses sites et son anecdote ne valent plus.
  const found = searched ? lastFound : null;
  const story = found?.story ?? (result?.reading.story && result.reading.page ? { ...result.reading.story, url: result.reading.page.url } : null);

  const searching = web && Boolean(state?.web);
  const pasted = /^https:\/\//i.test(link.trim()) ? link.trim() : undefined;

  const analyse = async () => {
    if (!face) return;
    setBusy('photos');
    setError(null);
    setFound(null);
    try {
      // La page collée est lue une seule fois : par la recherche si elle suit, sinon avec les photos.
      const reading = await readLabels(face, back, searching ? '' : link);
      // Réponse arrivée trop tard : elle parle d'une autre bouteille que celle affichée.
      if (!shownNow.current) return;
      if (shownNow.current.face !== face || shownNow.current.back !== back) {
        setError('Une photo a changé pendant l’analyse : relancez-la.');
        return;
      }
      const read = !(reading.message && reading.fields.length === 0);
      setResult({ reading, kept: read ? onReading(reading) : [], face, back });
      // Bouteille reconnue sans hésitation : la recherche suit, si l'hôte l'a laissée cochée.
      if (read && searching && reading.candidates.length === 0) await search();
    } catch (e) {
      setError(httpMessage(e, 'L’analyse n’a pas abouti.'));
    } finally {
      setBusy(null);
      refresh();
    }
  };

  const search = async (only?: (keyof BottleForm)[]) => {
    setBusy('web');
    setError(null);
    try {
      const r = await onSearch(() => shownNow.current?.face === face && shownNow.current?.back === back, only ? { only, seen: (found?.sites ?? []).map((s) => s.site), disputed } : { link: pasted });
      if (shownNow.current) setFound(only ? joined(found, r) : r);
    } catch (e) {
      setError(httpMessage(e, 'La recherche sur Internet n’a pas abouti.') + ' Ce qui vient des photos est gardé.');
    } finally {
      setBusy(null);
      refresh();
    }
  };

  const shown = Object.entries(filled).filter(([k]) => k !== 'story_title' && untouchedByHost(form, filled, k as keyof BottleForm)) as [keyof BottleForm, { origin: Origin; url?: string; passage?: string }][];
  const empty = (v: unknown) => v === undefined || v === null || v === '';
  const conflicts = (found?.conflicts ?? []).filter((c) => empty(c.detail ? form.type_details[c.detail] : form[c.field]));
  // Une caractéristique en désaccord se tranche sur la bouteille ; les autres peuvent encore se chercher.
  const disputed = conflicts.flatMap((c) => c.detail ?? []);
  const sought = Object.keys(has.details).filter((d) => !disputed.includes(d));
  const { missing: all, notApplicable } = gaps(form, { ...has, details: sought });
  const missing = all.filter((k) => k === 'type_details' || !conflicts.some((c) => c.field === k));
  const lacking = missing.map((k) => (k === 'type_details' ? `${names([k])} (${sought.filter((d) => empty(form.type_details[d])).map((d) => has.details[d]).join(', ')})` : names([k]))).join(', ');
  const aside = (found?.sites ?? []).filter((s) => s.state !== 'lu');
  const quoted = shown.flatMap(([k, f]) => {
    const each = proofsOf(form, filled, k);
    if (each.length > 0) return each.map((p) => ({ id: `${k}-${p.key}-${p.url}`, name: p.label === p.value ? `${names([k])}, ${p.value}` : `${p.label}, ${p.value}`, url: p.url, passage: p.passage }));
    return f.passage && f.url ? [{ id: k as string, name: names([k]), url: f.url, passage: f.passage }] : [];
  });

  return (
    <fieldset className="editor-block" data-testid="lecture-photos">
      <legend>Analyse par l’IA (facultative)</legend>
      <LiveAiNote state={state} />
      {active && (
        <>
          {backUrl && <img className="editor-photo-preview" src={backUrl} alt="Aperçu de la contre-étiquette" />}
          <label className="btn">
            {back ? 'Remplacer la contre-étiquette…' : 'Ajouter la contre-étiquette…'}
            <input className="sr-only" type="file" accept="image/jpeg,image/png,image/webp" onChange={(e) => (setBack(e.target.files?.[0] ?? null), onStale())} />
          </label>
          {back && (
            <button className="btn" type="button" onClick={() => (setBack(null), onStale())}>
              Retirer la contre-étiquette
            </button>
          )}
          <p className="muted small">Elle sert seulement à l’analyse : ni enregistrée, ni publiée.</p>
          <div className="field">
            <label htmlFor="f-lien-page">Page du producteur ou d’un marchand (facultatif)</label>
            <input id="f-lien-page" type="url" inputMode="url" placeholder="https://…" maxLength={500} value={link} onChange={(e) => setLink(e.target.value)} />
          </div>
          {state?.web && (
            <label className="check">
              <input type="checkbox" checked={web} onChange={(e) => setWeb(e.target.checked)} />
              Chercher aussi la bouteille sur plusieurs sites (un second appel)
            </label>
          )}
          <button className="btn btn-primary" type="button" disabled={busy !== null || !face} onClick={() => void analyse()}>
            {busy === 'photos' ? 'Lecture des photos…' : busy === 'web' ? 'Recherche sur plusieurs sites…' : result ? 'Relancer l’analyse' : 'Analyser avec l’IA'}
          </button>
          <p className="muted small">
            {face ? (state?.web && web ? 'Deux appels au plus. ' : 'Un seul appel. ') : 'Choisissez d’abord la photo de face. '}
            {state?.web
              ? 'L’IA reconnaît la bouteille d’après vos photos ; seuls son nom, son type, son degré et ses autres repères d’édition partent au moteur de recherche.'
              : `L’IA lit vos photos et la page collée ; elle ne cherche pas sur Internet. ${state?.web_message ?? ''}`}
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
                      {names(keys)} : <em>{o === 'page' && found?.sources.length ? 'd’après les sites cités ci-dessous' : o === 'page' && result.reading.page ? `lu sur ${result.reading.page.site}` : ORIGIN[o]}</em>
                    </li>
                  );
                })}
              </ul>
            </>
          )}
          {state?.web && !found && form.name.trim().length >= 3 && (
            <button type="button" className="btn" disabled={busy !== null} onClick={() => void search()}>
              Compléter avec Internet
            </button>
          )}
          {found && busy === null && (
            <div data-testid="bilan-recherche">
              {conflicts.map((c) => (
                <p key={c.field + (c.detail ?? '')} className="small">
                  <strong>{c.label ?? names([c.field])} : les sites se contredisent.</strong> {c.values.map((v) => `${v.value} (${v.site})`).join(' ; ')}. À trancher sur la bouteille.
                </p>
              ))}
              {missing.length > 0 && (
                <>
                  <p className="small">
                    <strong>Non trouvé :</strong> {lacking}.
                  </p>
                  <button type="button" className="btn" onClick={() => void search(missing)}>
                    Chercher ce qui manque (un appel)
                  </button>
                </>
              )}
              {notApplicable.length > 0 && <p className="muted small">Sans objet en général pour ce type : {names(notApplicable)}.</p>}
              {aside.length > 0 && <p className="muted small">Sites écartés : {aside.map((s) => `${s.site} (${SITE[s.state as keyof typeof SITE]})`).join(', ')}.</p>}
            </div>
          )}
          {lastFound && !found && !lastFound.message && busy === null && <p className="muted small">La bouteille a changé depuis la recherche : ce qu’Internet avait apporté est retiré, votre saisie est gardée.</p>}
          {lastFound?.message && <p className="muted small">{lastFound.message}</p>}
          {found && found.sources.length > 0 && (
            <p className="muted small" data-testid="sources-trouvees">
              Sites lus :{' '}
              {found.sources.map((s, i) => (
                <span key={s.url}>
                  {i > 0 && ', '}
                  <a href={s.url} target="_blank" rel="noreferrer noopener">
                    {s.site}
                  </a>
                </span>
              ))}
              .
            </p>
          )}
          {result.kept.length > 0 && <p className="muted small">Votre saisie est gardée : {names(result.kept)}.</p>}
          {quoted.length > 0 && (
            <details className="small" data-testid="passages-lus">
              <summary>Passages lus pour chaque champ</summary>
              <ul className="plain-list small">
                {quoted.map((f) => (
                  <li key={f.id}>
                    <strong>{f.name}</strong> : « {f.passage} »{' '}
                    <a href={f.url} target="_blank" rel="noreferrer noopener">
                      {new URL(f.url).hostname.replace(/^www\./, '')}
                    </a>
                  </li>
                ))}
              </ul>
            </details>
          )}
          {story && form.story_text === story.text && (
            <p className="muted small">
              Histoire : {found?.story ? 'courte synthèse d’après' : 'extrait mot pour mot de'}{' '}
              <a href={story.url} target="_blank" rel="noreferrer noopener">
                {new URL(story.url).hostname.replace(/^www\./, '')}
              </a>
              , à valider plus bas.
            </p>
          )}
          {!result.reading.story && !found && busy === null && !result.reading.message && <p className="muted small">Pas d’anecdote : aucun fait écrit à citer.</p>}
        </div>
      )}
    </fieldset>
  );
}
