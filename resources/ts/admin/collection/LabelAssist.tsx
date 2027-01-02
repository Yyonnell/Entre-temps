import { useEffect, useMemo, useRef, useState, type ReactNode } from 'react';
import { CHARLES } from '../../shared/charles';
import { Icon } from '../../shared/Icon';
import { httpMessage } from '../../shared/http';
import type { LiveState } from '../ia/live';
import type { BottleForm } from './api';
import { FIELDS } from '../ia/IaReview';
import { confirmed, gaps, ORIGIN, TEXTS, proofsOf, readLabels, untouchedByHost, type Filled, type Origin, type Reading, type Research, type SearchOptions } from './labels';

const LABELS: Record<string, string> = { ...FIELDS, category: 'Type', story_text: 'Histoire', subcategory: 'Sous-catégorie', families: 'Familles aromatiques', axes: 'Intensités', tags: 'Mots-clés', type_details: 'Détails propres au type' };
const empty = (v: unknown) => v === undefined || v === null || v === '';
const names = (keys: string[]) => keys.map((k) => LABELS[k] ?? k).join(', ');
export type Stage = 'photo' | 'recherche' | 'fiche';
/** Avancement réel : chaque étape change quand le travail commence ou finit, jamais sur une minuterie. */
type Step = 'todo' | 'now' | 'done' | 'none' | 'off';
interface Steps {
  photos: Step;
  web: Step;
  more: Step;
}
const IDLE: Steps = { photos: 'off', web: 'off', more: 'off' };
const MARK: Record<Step, string> = { todo: '○', now: '…', done: '✓', none: '–', off: '' };
const SAY: Record<Step, string> = { todo: 'à venir', now: 'en cours', done: 'fait', none: 'sans résultat', off: '' };
const SITE = { autre: 'autre bouteille ou page générale', refuse: 'lecture refusée par le site', illisible: 'page illisible' };

/** Une relance s'ajoute à la recherche précédente ; un champ trouvé entre-temps n'est plus en désaccord. */
const joined = (before: Research | null, r: Research): Research =>
  before === null
    ? r
    : {
        ...r,
        // Une relance sans résultat n'efface pas ce que la première recherche a donné.
        message: r.outcome === 'arrete' || before.message !== null ? r.message : null,
        refused: [...new Set([...(before.refused ?? []), ...(r.refused ?? [])])],
        story: r.story ?? before.story,
        sources: [...before.sources, ...r.sources.filter((s) => !before.sources.some((b) => b.url === s.url))],
        sites: [...(before.sites ?? []), ...(r.sites ?? [])],
        conflicts: [...(before.conflicts ?? []).filter((c) => !(r.conflicts ?? []).some((n) => n.field === c.field && n.detail === c.detail)), ...(r.conflicts ?? [])],
      };

/** Une photo de la saisie : prise ou importée, montrée entière, remplacée ou retirée. */
export function ShotCard({ title, url, alt, label, hint, testId, onPick, onRemove, removeLabel }: { title: string; url: string | null; alt: string; label: string; hint?: string; testId?: string; onPick: (file: File) => void; onRemove?: () => void; removeLabel: string }) {
  const input = (camera: boolean) => (
    <input
      className="sr-only"
      type="file"
      accept="image/jpeg,image/png,image/webp"
      capture={camera ? 'environment' : undefined}
      onChange={(e) => {
        const file = e.target.files?.[0];
        // Même photo choisie de nouveau, ou choix abandonné : rien à perdre.
        e.target.value = '';
        if (file) onPick(file);
      }}
    />
  );
  return (
    <div className="shot-card">
      <b>{title}</b>
      <span className="shot-frame">{url ? <img src={url} alt={alt} data-testid={testId} /> : <span className="muted small"><i aria-hidden="true">+</i>{hint ?? 'Étiquette de face'}</span>}</span>
      {!url && (
        <label className="btn">
          Prendre la photo
          {input(true)}
        </label>
      )}
      <label className={url ? 'link-button' : 'btn'}>
        {label}
        {input(false)}
      </label>
      {onRemove && (
        <button className="link-button" type="button" onClick={onRemove}>
          {removeLabel}
        </button>
      )}
    </div>
  );
}

/**
 * Ajout guidé en trois étapes (décisions 0078, 0079, 0084 et 0088) : photos, recherche, fiche prête. Un seul geste lit les photos,
 * cherche la bouteille, puis cherche une seconde fois ce qui manque encore. Le même bilan sert à compléter une fiche existante.
 * Rien n'est enregistré ici ; sans IA, la saisie manuelle reste complète.
 */
export function LabelAssist({
  shot,
  cutout,
  live,
  refresh,
  stage,
  onStage,
  existing = false,
  face,
  photoStep,
  form,
  filled,
  has,
  onReading,
  onSearch,
  searched,
  typed,
  onStale,
  onBack,
  productPhoto,
  onName,
  onManual,
}: {
  /** Photo de face et réglage du détourage, tenus par le formulaire. */
  shot?: ReactNode;
  cutout?: ReactNode;
  live: LiveState | null;
  refresh: () => void;
  stage: Stage;
  onStage: (s: Stage) => void;
  /** Fiche déjà enregistrée : recherche seulement, ses valeurs restent. */
  existing?: boolean;
  face: File | null;
  /** Détourage sur l'appareil, en parallèle. */
  photoStep: Step;
  form: BottleForm;
  filled: Filled;
  /** Ce que le type de spiritueux propose : style et caractéristiques propres. */
  has: (category: string) => { subcategories: boolean; details: Record<string, string> };
  /** Rend les champs déjà saisis par l'hôte, donc gardés. */
  onReading: (r: Reading) => (keyof BottleForm)[];
  /** Cherche la bouteille nommée sur plusieurs sites et complète le formulaire (décision 0079) ; `after` : la fiche complétée. */
  onSearch: (still: () => boolean, options?: SearchOptions) => Promise<Research & { after?: BottleForm; more?: (keyof BottleForm)[] }>;
  /** La fiche décrit toujours la bouteille de la dernière recherche. */
  searched: boolean;
  /** Type choisi, lu sur les photos ou écrit sur une page ; sinon, celui du formulaire est à confirmer. */
  typed: boolean;
  /** Contre-étiquette changée : les suggestions des anciennes photos sont retirées. */
  onStale: () => void;
  /** Contre-étiquette choisie, gardée en privé avec la fiche à l'enregistrement. */
  onBack?: (file: File | null) => void;
  /** Photo de cette édition publiée par une page lue, à choisir ou non. */
  productPhoto?: ReactNode;
  onName: (name: string) => void;
  onManual: () => void;
}) {
  const active = live?.active ?? false;
  const [back, setBack] = useState<File | null>(null);
  const [link, setLink] = useState('');
  const [steps, setSteps] = useState<Steps>(IDLE);
  const [busy, setBusy] = useState(false);
  const [stopped, setStopped] = useState(false);
  const [web, setWeb] = useState(true);
  const [lastFound, setFound] = useState<Research | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [typedName, setTypedName] = useState<string | null>(null);
  const [last, setResult] = useState<{ reading: Reading; kept: (keyof BottleForm)[]; face: File; back: File | null } | null>(null);
  const backUrl = useMemo(() => (back ? URL.createObjectURL(back) : null), [back]);
  useEffect(() => () => void (backUrl && URL.revokeObjectURL(backUrl)), [backUrl]);

  // Une demande arrêtée, une photo changée ou un écran fermé rendent la réponse attendue sans objet.
  const turn = useRef(0);
  useEffect(() => () => void turn.current++, []);
  const [shownFace, setShownFace] = useState(face);
  if (shownFace !== face) {
    setShownFace(face);
    setError(null);
  }

  // Une lecture ne vaut que pour les photos affichées.
  const result = last && last.face === face && last.back === back ? last : null;

  // Bouteille changée depuis la recherche : ses sites et son anecdote ne valent plus.
  const found = searched ? lastFound : null;
  const story = found?.story ?? result?.reading.story ?? null;

  const searching = web && Boolean(live?.web);
  const pasted = /^https:\/\//i.test(link.trim()) ? link.trim() : undefined;

  /** Désaccords encore ouverts, et champs qui restent à chercher. */
  const review = (f: BottleForm, r: Research | null) => {
    const type = has(f.category);
    const conflicts = (r?.conflicts ?? []).filter((c) => c.kept || empty(c.detail ? f.type_details[c.detail] : f[c.field]));
    // Une caractéristique en désaccord se tranche sur la bouteille ; les autres peuvent encore se chercher.
    const disputed = conflicts.flatMap((c) => c.detail ?? []);
    const sought = Object.keys(type.details).filter((d) => !disputed.includes(d));
    const { missing: all, notApplicable } = gaps(f, { ...type, details: sought });
    return { conflicts, disputed, sought, notApplicable, missing: all.filter((k) => k === 'type_details' || !conflicts.some((c) => c.field === k && !c.kept)) };
  };

  const search = async (mine: number, only?: (keyof BottleForm)[]) => {
    const still = () => turn.current === mine;
    const ask = async (before: Research | null, only?: (keyof BottleForm)[], disputed: string[] = []) => {
      const r = await onSearch(still, only ? { only, seen: (before?.sites ?? []).map((s) => s.site), disputed } : { link: pasted });
      if (!still()) return null;
      const all = only ? joined(before, r) : r;
      setFound(all);
      return { all, own: r, after: r.after ?? null, more: r.more ?? [] };
    };
    setError(null);
    try {
      if (only) {
        setSteps({ photos: 'off', web: 'off', more: 'now' });
        const r = await ask(found, only, review(form, found).disputed);
        if (r) setSteps((s) => ({ ...s, more: r.own.sources.length > 0 ? 'done' : 'none' }));
        return;
      }
      setSteps((s) => ({ ...s, web: 'now', more: 'todo' }));
      const first = await ask(null);
      if (!first) return;
      setSteps((s) => ({ ...s, web: first.all.sources.length > 0 ? 'done' : 'none' }));
      // Seconde recherche, une seule fois, sur d'autres sites et pour ce qui manque. Inutile si le moteur n'a pas répondu ou si les
      // pages décrivent plusieurs éditions : le résultat serait le même.
      const lack = first.after ? review(first.after, first.all) : null;
      const sites = first.all.sites ?? [];
      const elsewhere = sites.length > 0 && !sites.some((s) => s.state === 'lu');
      const outcome = first.all.outcome ?? (first.all.message === null ? 'trouve' : 'aucune-page');
      const useful = outcome !== 'arrete' && (outcome === 'aucune-page' ? elsewhere : (lack?.missing.length ?? 0) > 0);
      if (!lack || !useful) return setSteps((s) => ({ ...s, more: 'off' }));
      setSteps((s) => ({ ...s, more: 'now' }));
      const second = await ask(first.all, [...new Set([...lack.missing, ...first.more.filter((k) => !lack.conflicts.some((c) => c.field === k && !c.detail))])], lack.disputed);
      if (second) setSteps((s) => ({ ...s, more: second.own.sources.length > 0 ? 'done' : 'none' }));
    } catch (e) {
      if (still()) setError(httpMessage(e, 'La recherche sur Internet n’a pas abouti.') + ' Ce qui est déjà rempli est gardé.');
    }
  };
  /** Une demande à la fois ; ce qui est arrêté ne revient plus à l'écran. */
  const start = async (task: (mine: number) => Promise<void>) => {
    const mine = ++turn.current;
    setBusy(true);
    setStopped(false);
    try {
      await task(mine);
    } finally {
      if (turn.current === mine) {
        setBusy(false);
        refresh();
      }
    }
  };
  const analyse = () =>
    start(async (mine) => {
      if (!face) return;
      setError(null);
      setFound(null);
      setSteps({ photos: 'now', web: searching ? 'todo' : 'off', more: searching ? 'todo' : 'off' });
      onStage('recherche');
      try {
        // La page collée est lue une seule fois : par la recherche si elle suit, sinon avec les photos.
        const reading = await readLabels(face, back, searching ? '' : link);
        if (turn.current !== mine) return;
        if (reading.message && reading.fields.length === 0) {
          setError(reading.message);
          return onStage('photo');
        }
        setResult({ reading, kept: onReading(reading), face, back });
        setSteps((s) => ({ ...s, photos: 'done' }));
        // Bouteille incertaine : l'hôte choisit avant toute recherche.
        if (reading.candidates.length > 0 || reading.unsure) return;
        if (searching) await search(mine);
        if (turn.current === mine) onStage('fiche');
      } catch (e) {
        if (turn.current !== mine) return;
        setError(httpMessage(e, 'L’analyse n’a pas abouti.'));
        onStage('photo');
      }
    });
  const choose = (name: string) =>
    start(async (mine) => {
      onName(name);
      if (searching) await search(mine);
      if (turn.current === mine) onStage('fiche');
    });
  const complete = (only?: (keyof BottleForm)[]) => start((mine) => search(mine, only));
  const stop = () => {
    turn.current++;
    setBusy(false);
    setStopped(true);
    if (!existing) onStage(result ? 'fiche' : 'photo');
  };

  const shown = Object.entries(filled).filter(([k]) => k !== 'story_title' && untouchedByHost(form, filled, k as keyof BottleForm)) as [keyof BottleForm, { origin: Origin; url?: string; passage?: string }][];
  const { conflicts, sought, notApplicable, missing } = review(form, found);
  const details = has(form.category).details;
  const lacking = missing.map((k) => (k === 'type_details' ? `${names([k])} (${sought.filter((d) => empty(form.type_details[d])).map((d) => details[d]).join(', ')})` : names([k]))).join(', ');
  const aside = (found?.sites ?? []).filter((s) => s.state !== 'lu');
  const quoted = shown.flatMap(([k, f]) => {
    const each = proofsOf(form, filled, k);
    if (each.length > 0) return each.map((p) => ({ id: `${k}-${p.key}-${p.url}`, name: p.label === p.value ? `${names([k])}, ${p.value}` : `${p.label}, ${p.value}`, url: p.url as string | null, passage: p.passage }));
    return f.passage ? [{ id: k as string, name: names([k]), url: f.url ?? null, passage: f.passage }] : [];
  });

  const refused = (found?.refused ?? []).filter((k) => missing.includes(k as keyof BottleForm));
  const facts = confirmed(form, filled);
  const unsure = shown.filter(([k, f]) => f.origin === 'etiquette' && !facts.includes(k) && !TEXTS.includes(k)).map(([k]) => k);
  // Une reformulation ne se prouve pas : elle se relit.
  const written = shown.filter(([k, f]) => f.origin === 'etiquette' && TEXTS.includes(k) && k !== 'story_text').map(([k]) => k);
  const deduced = shown.filter(([, f]) => f.origin === 'deduit').map(([k]) => k);
  const lines: [string, Step][] = [
    ['Reconnaissance d’après les photos', steps.photos],
    ['Lecture de plusieurs sites', steps.web],
    ['Seconde recherche de ce qui manque', steps.more],
    ['Détourage de la photo', photoStep],
  ];
  const progress = (
    <div className="assist-charles assist-progress">
      <Icon name="bow" className="charles-bow" />
      <div>
        <h3>{busy ? `${CHARLES} recherche…` : 'À confirmer'}</h3>
        {busy && <p className="muted small">Ce qui est trouvé au fur et à mesure est gardé.</p>}
      </div>
    <ul className="assist-steps" data-testid="recherche-etapes" aria-live="polite">
      {lines
        .filter(([, s]) => s !== 'off')
        .map(([label, s]) => (
          <li key={label} data-step={s}>
            <span aria-hidden="true">{MARK[s]}</span> {label} <span className="muted small">{SAY[s]}</span>
          </li>
        ))}
    </ul>
    </div>
  );
  const alert = error && (
    <p className="error" role="alert">
      {error}
    </p>
  );
  const stopButton = (
    <button className="btn" type="button" onClick={stop}>
      Arrêter la recherche
    </button>
  );

  if (stage === 'photo')
    return (
      <div className="assist" data-testid="lecture-photos">
        {alert}
        {stopped && <p className="muted small">Recherche arrêtée. La reprendre avec les mêmes photos réutilise ce qui a déjà été obtenu.</p>}
        {last && !result && face && !error && (
          <p className="muted small" role="status">
            Photo changée : les suggestions de l’analyse précédente sont retirées, votre saisie est gardée.
          </p>
        )}
        <h3 className="assist-title">Photographier la bouteille</h3>
        <div className="assist-shots">
          {shot}
          {active && (
              <ShotCard
                title="Contre-étiquette"
                url={backUrl}
                alt="Aperçu de la contre-étiquette"
                label={back ? 'Remplacer la contre-étiquette' : 'Ajouter la contre-étiquette'}
                hint="Facultative"
                onPick={(file) => (setBack(file), onBack?.(file), onStale())}
                onRemove={back ? () => (setBack(null), onBack?.(null), onStale()) : undefined}
                removeLabel="Retirer la contre-étiquette"
              />
          )}
        </div>
        {cutout}
        <p className="muted small">L’original reste privé. Photo entière, sans rognage.</p>
        {active && (
          <>
            <div className="assist-charles">
              <Icon name="bow" className="charles-bow" />
              <div>
                <h3>Compléter avec {CHARLES}</h3>
                <p>Identifier la bouteille, rechercher les informations et préparer sa fiche.</p>
                <p className="muted small">{live?.web ? 'Recherche sur Internet comprise' : 'Lecture des photos seulement'}</p>
              </div>
            </div>
            <button className="btn btn-primary" type="button" disabled={busy || !face} onClick={() => void analyse()}>
              Identifier et compléter
            </button>
          </>
        )}
        {active && (
          <>
            <p className="muted small">
              {!face && 'Choisissez d’abord la photo de face. '}
              {live?.web
                ? `${searching ? 'Trois appels d’IA au plus. ' : 'Un seul appel d’IA. '}Vos photos servent à reconnaître la bouteille ; seuls son nom et ses repères d’édition partent au moteur de recherche. La contre-étiquette est gardée en privé avec la fiche, jamais publiée.`
                : `Un seul appel. L’IA lit vos photos et la page collée ; elle ne cherche pas sur Internet. ${live?.web_message ?? ''}`}
            </p>
            <details className="offer-card advice-more" data-testid="lecture-options">
              <summary>Options de recherche</summary>
              <div className="field">
                <label htmlFor="f-lien-page">Page du producteur ou d’un marchand (facultatif)</label>
                <input id="f-lien-page" type="url" inputMode="url" placeholder="https://…" maxLength={500} value={link} onChange={(e) => setLink(e.target.value)} />
              </div>
              {live?.web && (
                <label className="check">
                  <input type="checkbox" checked={web} onChange={(e) => setWeb(e.target.checked)} />
                  Chercher aussi la bouteille sur plusieurs sites
                </label>
              )}
            </details>
          </>
        )}
        <button className="btn" type="button" onClick={onManual}>
          Saisir à la main
        </button>
      </div>
    );

  if (stage === 'recherche')
    return (
      <div className="assist" data-testid="lecture-photos">
        {progress}
        {!busy && result && result.reading.candidates.length > 0 ? (
          <div role="group" aria-label="Quelle bouteille ?">
            <p>
              <strong>Plusieurs bouteilles sont possibles. Laquelle est-ce ?</strong>
            </p>
            <div className="chips">
              {result.reading.candidates.map((c) => (
                <button key={c} type="button" className="btn btn-pill" onClick={() => void choose(c)}>
                  {c}
                </button>
              ))}
              <button type="button" className="btn btn-pill" onClick={() => onStage('fiche')}>
                Aucune : je saisis le nom
              </button>
            </div>
          </div>
        ) : !busy && result?.reading.unsure ? (
          <div>
            <p>
              <strong>Bouteille non reconnue avec certitude.</strong> Son nom évite de chercher la mauvaise.
            </p>
            <div className="field">
              <label htmlFor="f-nom-lu">Nom écrit sur l’étiquette</label>
              <input id="f-nom-lu" maxLength={200} value={typedName ?? form.name} onChange={(e) => setTypedName(e.target.value)} />
            </div>
            <div className="link-actions">
              <button type="button" className="btn btn-primary" disabled={(typedName ?? form.name).trim().length < 3} onClick={() => void choose((typedName ?? form.name).trim())}>
                Continuer
              </button>
              <button type="button" className="btn" onClick={() => onStage('fiche')}>
                Saisir à la main
              </button>
            </div>
          </div>
        ) : (
          <>
            {stopButton}
            <p className="muted small">Les informations déjà obtenues sont conservées. Vous pourrez les vérifier et compléter la fiche à la main.</p>
          </>
        )}
      </div>
    );

  // Fiche prête, ou fiche existante à compléter.
  return (
    <div className="assist" data-testid="lecture-photos">
      {busy && (
        <>
          {progress}
          {stopButton}
        </>
      )}
      {alert}
      {stopped && !busy && <p className="muted small">Recherche arrêtée : ce qui a été trouvé avant reste dans la fiche.</p>}
      {(result || found || lastFound) && !busy && (
        <div className="assist-report" role="status" data-testid="lecture-resultat">
          <div className="assist-report-head">
            <Icon name="bow" className="charles-bow" />
            <h3>La recherche de {CHARLES}</h3>
          </div>
          {result?.reading.message && <p>{result.reading.message}</p>}
          {result?.reading.page_message && <p className="muted small">{result.reading.page_message}</p>}
          {lastFound && !found && !lastFound.message && <p className="small">La bouteille a changé depuis la recherche : ce qu’Internet avait apporté est retiré, votre saisie est gardée.</p>}
          {lastFound?.message && <p className="small">{lastFound.message}</p>}
          <div data-testid="bilan-recherche">
            {facts.length > 0 && (
              <p className="small">
                <strong>Confirmé par l’étiquette :</strong> {names(facts)}.
              </p>
            )}
            {(conflicts.length > 0 || (found && missing.length > 0) || deduced.length > 0 || unsure.length > 0 || written.length > 0 || story || (!typed && !existing)) && <h4>À vérifier avant enregistrement</h4>}
            {conflicts.map((c) => (
              <p key={c.field + (c.detail ?? '')} className="small">
                <strong>{c.label ?? names([c.field])} : {c.kept ? 'un site contredit l’étiquette' : 'les sites se contredisent'}.</strong> {c.values.map((v) => `${v.value} (${v.site})`).join(' ; ')}. {c.kept ? 'La valeur de l’étiquette est gardée.' : 'À trancher sur la bouteille.'}
              </p>
            ))}
            {!typed && !existing && (result || found) && (
              <p className="small">
                <strong>Type à confirmer</strong> dans « Identité » : ni les photos ni les pages lues ne le disent.
              </p>
            )}
            {unsure.length > 0 && (
              <p className="small">
                <strong>Lu sur l’étiquette, à vérifier :</strong> {names(unsure)}.
              </p>
            )}
            {written.length > 0 && (
              <p className="small">
                <strong>Rédigé d’après l’étiquette, à relire :</strong> {names(written)}.
              </p>
            )}
            {deduced.length > 0 && (
              <p className="small">
                <strong>Estimé :</strong> {names(deduced)}.
              </p>
            )}
            {found && missing.length > 0 && (
              <p className="small">
                <strong>Non trouvé :</strong> {lacking}.
              </p>
            )}
            {refused.length > 0 && <p className="muted small">Proposé sans preuve suffisante, donc écarté : {names(refused)}.</p>}
            {found && notApplicable.length > 0 && <p className="muted small">Sans objet en général pour ce type : {names(notApplicable)}.</p>}
            {story && form.story_text === story.text && !form.story_validated && <p className="small">Histoire : à relire et à valider avant d’être montrée aux invités.</p>}
            {result && result.kept.length > 0 && <p className="muted small">Votre saisie est gardée : {names(result.kept)}.</p>}
            {found && missing.length > 0 && live?.web && (
              <button type="button" className="btn" onClick={() => void complete(missing)}>
                Compléter les infos manquantes
              </button>
            )}
          </div>
          {productPhoto}
          {!existing && live?.web && !found && form.name.trim().length >= 3 && (
            <button type="button" className="btn" onClick={() => void complete()}>
              Compléter avec Internet
            </button>
          )}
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
          {(shown.length > 0 || aside.length > 0) && (
            <details className="small" data-testid="passages-lus">
              <summary>Origine de chaque valeur</summary>
              <ul className="plain-list small">
                {facts.length > 0 && (
                  <li>
                    {names(facts)} : <em>confirmé par l’étiquette</em>
                  </li>
                )}
                {shown.some(([k, f]) => f.origin === 'etiquette' && TEXTS.includes(k)) && (
                  <li>
                    {names(shown.filter(([k, f]) => f.origin === 'etiquette' && TEXTS.includes(k)).map(([k]) => k))} : <em>rédigé d’après l’étiquette, à relire</em>
                  </li>
                )}
                {(['etiquette', 'page', 'deduit'] as const).map((o) => {
                  const keys = o === 'etiquette' ? unsure : shown.filter(([, f]) => f.origin === o).map(([k]) => k);
                  return keys.length === 0 ? null : (
                    <li key={o}>
                      {names(keys)} : <em>{o === 'page' && found?.sources.length ? 'd’après les sites cités' : o === 'page' && result?.reading.page ? `lu sur ${result.reading.page.site}` : ORIGIN[o]}</em>
                    </li>
                  );
                })}
                {quoted.map((f) => (
                  <li key={f.id}>
                    <strong>{f.name}</strong> : « {f.passage} »{' '}
                    {f.url ? (
                      <a href={f.url} target="_blank" rel="noreferrer noopener">
                        {new URL(f.url).hostname.replace(/^www\./, '')}
                      </a>
                    ) : (
                      <span className="muted">votre étiquette</span>
                    )}
                  </li>
                ))}
              </ul>
              {aside.length > 0 && <p className="muted small">Sites écartés : {aside.map((s) => `${s.site} (${SITE[s.state as keyof typeof SITE]})`).join(', ')}.</p>}
            </details>
          )}
        </div>
      )}
      {existing && active && live?.web && !busy && !found && form.name.trim().length >= 3 && (
        <>
          <button type="button" className="btn" onClick={() => void complete()}>
            Compléter ce qui manque
          </button>
          <p className="muted small">Recherche sur plusieurs sites, deux appels d’IA au plus. Ce qui est déjà rempli n’est jamais remplacé ; rien n’est enregistré avant « Enregistrer ».</p>
        </>
      )}
    </div>
  );
}
