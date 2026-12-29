import { useRef, useState } from 'react';
import { HttpError, requestJson } from '../../shared/http';
import { chf } from '../../shared/money';
import { LiveAiNote, useLiveAi } from '../ia/live';
import { navigate } from '../router';
import { type Analysis, AnalysisDetails, AnalysisSummary } from './AnalysisView';
import { offerUrl } from './offer';

interface Ref {
  key: string;
  label: string;
}
interface Criteria {
  name: string;
  category: string | null;
  axes: Record<string, number>;
  families: string[];
  abv: number | null;
  price_chf: number | null;
  price_volume_cl: number | null;
  estimated: boolean;
}
/** D'où vient une valeur ; une saisie de l'hôte l'emporte toujours et n'est jamais remplacée. */
type Origin = 'saisi' | 'nom' | 'maison' | 'fiche' | 'offre' | 'capture' | 'estime';
type Field = 'category' | 'abv' | 'price' | 'volume' | 'profile';
interface Form {
  offer: string;
  /** Nom de la bouteille quand le champ principal contient une adresse. */
  name: string;
  category: string;
  axes: Record<string, number>;
  families: string[];
  abv: string;
  price: string;
  volume: string;
  origin: Partial<Record<Field, Origin>>;
}
interface Reference {
  id: string;
  name: string;
  same: boolean;
  score: number | null;
  category: { slug: string; name: string } | null;
  abv: number | null;
  axes: Record<string, number>;
  families: string[];
}
interface Identity {
  name: string;
  category: { slug: string; name: string; origin: Origin } | null;
  abv: number | null;
  volume_cl: number | null;
  typos: { from: string; to: string; name: string }[];
  references: Reference[];
}
interface Item {
  name: string;
  price_chf: number | null;
  volume_cl: number | null;
  abv: number | null;
  bundle: boolean;
}
interface Offer {
  seller: string;
  url: string;
  title: string | null;
  status: string | null;
  read_at: string;
  items: Item[];
  more: number;
}
interface Candidate {
  name: string;
  category: { slug: string; name: string } | null;
  country: string | null;
  abv: number | null;
  families: string[];
  axes: Record<string, number>;
  confidence: 'forte' | 'moyenne' | 'faible';
}

const base = '/gestion/api/conseils';
const EMPTY: Form = { offer: '', name: '', category: '', axes: {}, families: [], abv: '', price: '', volume: '', origin: {} };
const ORIGINS: Partial<Record<Origin, string>> = {
  nom: 'écrit dans le nom',
  maison: 'd’après vos fiches de cette maison, à confirmer',
  fiche: 'repris de votre fiche du même nom',
  offre: 'lu sur l’offre',
  capture: 'lu sur la capture, à vérifier',
  estime: 'estimé, à confirmer',
};
const number = (v: string) => (v.trim() === '' ? null : Number(v.replace(/['’\s]/g, '').replace(',', '.')));
const fail = (e: unknown, text: string) => (e instanceof HttpError ? e.message : text);

/** Retire tout ce qui n'a pas été saisi par l'hôte : les valeurs d'une bouteille ne passent jamais à une autre. */
function onlyTyped(f: Form): Form {
  const own = (k: Field) => f.origin[k] === 'saisi';
  return {
    ...f,
    category: own('category') ? f.category : '',
    abv: own('abv') ? f.abv : '',
    price: own('price') ? f.price : '',
    volume: own('volume') ? f.volume : '',
    axes: own('profile') ? f.axes : {},
    families: own('profile') ? f.families : [],
    origin: Object.fromEntries(Object.entries(f.origin).filter(([, o]) => o === 'saisi')),
  };
}

/** Complète sans jamais remplacer une saisie ; une valeur absente reste inconnue. */
function fill(f: Form, v: { category?: string | null; abv?: number | null; price?: number | null; volume?: number | null; axes?: Record<string, number>; families?: string[] }, origin: Origin, categoryOrigin: Origin = origin): Form {
  const next: Form = { ...f, origin: { ...f.origin } };
  // Une estimation ne remplace jamais ce qui est écrit dans le nom, sur l'offre ou dans une fiche.
  const free = (k: Field) => {
    const current = f.origin[k];
    return current !== 'saisi' && (origin !== 'estime' || current === undefined || current === 'estime' || current === 'maison');
  };
  if (v.category && free('category')) [next.category, next.origin.category] = [v.category, categoryOrigin];
  if (v.abv != null && free('abv')) [next.abv, next.origin.abv] = [String(v.abv), origin];
  if (v.price != null && free('price')) [next.price, next.origin.price] = [String(v.price), origin];
  if (v.volume != null && free('volume')) [next.volume, next.origin.volume] = [String(v.volume), origin];
  if ((Object.keys(v.axes ?? {}).length > 0 || (v.families ?? []).length > 0) && free('profile')) {
    next.axes = v.axes ?? {};
    next.families = v.families ?? [];
    next.origin.profile = origin;
  }
  return next;
}

/**
 * « Analyser une offre » (décision 0071) : un nom, l'adresse d'une offre d'un marchand lu automatiquement, ou une
 * capture. Ce qui est lu, estimé ou inconnu est distingué ; tout reste modifiable, et rien d'estimé n'est présenté
 * comme vérifié. Une orthographe douteuse est proposée, jamais corrigée d'office.
 */
export function OfferAnalysis({ axes, families, categories }: { axes: Ref[]; families: Ref[]; categories: { slug: string; name: string }[] }) {
  const [form, setForm] = useState<Form>(EMPTY);
  const [identity, setIdentity] = useState<Identity | null>(null);
  const [offer, setOffer] = useState<Offer | null>(null);
  const [linkProblem, setLinkProblem] = useState<string | null>(null);
  const [candidates, setCandidates] = useState<{ source: string; list: Candidate[]; message: string | null } | null>(null);
  const [captured, setCaptured] = useState<{ source: string; seller: string | null; bundle: boolean } | null>(null);
  // Résultat et critères réellement analysés, figés ensemble : toute modification du formulaire les invalide.
  const [analysis, setAnalysis] = useState<{ criteria: Criteria; result: Analysis } | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const [note, setNote] = useState('');
  const [link, setLink] = useState('');
  const [saved, setSaved] = useState<string | null>(null);
  const seq = useRef(0);
  const live = useLiveAi();

  const url = offerUrl(form.offer);
  const name = (url ? form.name : form.offer).trim();
  const bundle = captured?.bundle || offer?.items.find((i) => i.name === name)?.bundle;

  const invalidate = () => {
    seq.current++;
    setAnalysis(null);
    setSaved(null);
    setError(null);
  };
  const edit = (next: Form) => {
    invalidate();
    setForm(next);
  };
  const typed = (k: Field, patch: Partial<Form>, empty: boolean) => {
    const origin = { ...form.origin };
    if (empty) delete origin[k];
    // Corriger un seul axe d'un profil estimé ne vérifie pas les autres.
    else if (!(k === 'profile' && origin[k] === 'estime')) origin[k] = 'saisi';
    edit({ ...form, ...patch, origin });
  };
  /** Autre bouteille : tout ce qui décrivait la précédente s'efface. */
  const rename = (patch: Partial<Form>) => {
    setIdentity(null);
    setCandidates(null);
    setCaptured(null);
    if (patch.offer !== undefined) {
      setOffer(null);
      setLinkProblem(null);
    }
    edit({ ...onlyTyped(form), ...patch });
  };

  const run = async (task: (mine: () => boolean) => Promise<void>, failure: string) => {
    const turn = ++seq.current;
    setBusy(true);
    setError(null);
    setAnalysis(null);
    setSaved(null);
    try {
      await task(() => turn === seq.current);
    } catch (e) {
      if (turn === seq.current) setError(fail(e, failure));
    } finally {
      setBusy(false);
    }
  };

  const analyse = async (f: Form, mine: () => boolean) => {
    const address = offerUrl(f.offer);
    const price = number(f.price);
    const criteria: Criteria = {
      name: (address ? f.name : f.offer).trim(),
      category: f.category || null,
      axes: f.axes,
      families: f.families,
      abv: number(f.abv),
      price_chf: price,
      price_volume_cl: price === null ? null : number(f.volume),
      estimated: f.origin.profile === 'estime',
    };
    const r = await requestJson<{ analysis: Analysis }>('POST', `${base}/analyse`, criteria);
    if (!mine()) return;
    setAnalysis({ criteria, result: r.analysis });
    setLink(address ?? '');
  };

  /** Ce que dit le nom, sans IA ni site : type, degré, format, coquilles, fiches de la même maison. */
  const describe = async (f: Form, mine: () => boolean): Promise<Form> => {
    const label = (offerUrl(f.offer) ? f.name : f.offer).trim();
    if (identity?.name === label) return f;
    const id = await requestJson<Identity>('POST', `${base}/offre/nom`, { name: label });
    if (!mine()) return f;
    setIdentity(id);
    const same = id.references.find((r) => r.same);
    let next = fill(f, { category: f.category ? null : id.category?.slug, abv: f.abv ? null : id.abv, volume: f.volume ? null : id.volume_cl }, 'nom', id.category?.origin ?? 'nom');
    if (same && !f.origin.profile) next = fill(next, { axes: same.axes, families: same.families }, 'fiche');
    setForm(next);
    return next;
  };
  const conclude = async (f: Form, mine: () => boolean) => {
    const full = await describe(f, mine);
    if (mine()) await analyse(full, mine);
  };

  const choose = (item: Item, origin: 'offre' | 'capture', from: Form, mine: () => boolean) => {
    const next = fill({ ...onlyTyped(from), name: item.name }, { price: item.price_chf, volume: item.volume_cl, abv: item.abv }, origin);
    setForm(next);
    return conclude(next, mine);
  };

  const submit = () =>
    run(async (mine) => {
      if (url && name === '') {
        const r = await requestJson<{ offer: Offer | null; message?: string }>('POST', `${base}/offre/lien`, { url });
        if (!mine()) return;
        setOffer(r.offer);
        setLinkProblem(r.offer ? null : (r.message ?? 'Lecture impossible.'));
        if (r.offer?.items.length === 1) await choose(r.offer.items[0]!, 'offre', form, mine);
        return;
      }
      await conclude(form, mine);
    }, 'Analyse impossible.');

  const recognise = () =>
    run(async (mine) => {
      const r = await requestJson<{ source: string; candidates: Candidate[]; message: string | null }>('POST', '/gestion/api/ia-directe/identification', { name });
      live.refresh();
      if (mine()) setCandidates({ source: r.source, list: r.candidates, message: r.message });
    }, 'Identification impossible.');

  const confirm = (c: Candidate) =>
    run(async (mine) => {
      const next = fill({ ...form, ...(url ? { name: c.name } : { offer: c.name }) }, { category: c.category?.slug, abv: c.abv, axes: c.axes, families: c.families }, 'estime');
      setCandidates(null);
      setForm(next);
      await conclude(next, mine);
    }, 'Analyse impossible.');

  const readCapture = (file: File) =>
    run(async (mine) => {
      const body = new FormData();
      body.append('image', file);
      const response = await fetch('/gestion/api/ia-directe/capture', {
        method: 'POST',
        credentials: 'same-origin',
        headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '' },
        body,
      });
      const data = (await response.json().catch(() => ({}))) as { source: string; item: Item | null; seller: string | null; message: string | null } & Record<string, unknown>;
      live.refresh();
      if (!response.ok) throw new HttpError(response.status, null, data);
      if (!mine()) return;
      if (!data.item) {
        setError(data.message ?? 'Capture illisible.');
        return;
      }
      setCaptured({ source: data.source, seller: data.seller, bundle: data.item.bundle });
      setIdentity(null);
      setCandidates(null);
      await choose(data.item, 'capture', url ? form : { ...form, offer: data.item.name }, mine);
    }, 'Lecture de la capture impossible.');

  // Conserve l'analyse affichée : mêmes critères que ceux analysés ; le serveur la refait et renvoie ce qu'il a enregistré.
  const keep = async () => {
    if (!analysis) return;
    const mine = seq.current;
    setBusy(true);
    setError(null);
    try {
      const r = await requestJson<{ idea: { name: string; analysis: Analysis } }>('POST', `${base}/envies`, { ...analysis.criteria, note: note.trim() || null, reference_url: link.trim() || null });
      if (mine === seq.current) {
        setAnalysis({ criteria: analysis.criteria, result: r.idea.analysis });
        setSaved(r.idea.name);
        setNote('');
        setLink('');
      }
    } catch (e) {
      setError(fail(e, 'Conservation impossible.'));
    } finally {
      setBusy(false);
    }
  };

  const origin = (k: Field) => {
    const text = form.origin[k] && ORIGINS[form.origin[k]];
    return text ? <small className={form.origin[k] === 'estime' || form.origin[k] === 'maison' ? 'origin guessed' : 'origin'}>{text}</small> : null;
  };
  const capture = live.active && (
    <label className="btn offer-capture">
      Lire une capture ou une photo
      <input
        type="file"
        className="sr-only"
        accept="image/jpeg,image/png,image/webp"
        disabled={busy}
        onChange={(e) => {
          const file = e.target.files?.[0];
          e.target.value = '';
          if (file) void readCapture(file);
        }}
      />
    </label>
  );
  const others = identity?.references.filter((r) => !r.same) ?? [];

  return (
    <div className="plus-block">
      <h2>Analyser une offre</h2>
      <form
        onSubmit={(e) => {
          e.preventDefault();
          void submit();
        }}
      >
        <label className="field">
          <span>Nom de la bouteille ou adresse du site marchand</span>
          <input value={form.offer} onChange={(e) => rename({ offer: e.target.value, name: '' })} required maxLength={500} autoCapitalize="none" autoComplete="off" />
          <small>Un lien QoQa est lu directement. Pour un autre site, indiquez le nom{live.active ? ' ou choisissez une capture' : ''}.</small>
        </label>
        {linkProblem && (
          <div className="advice-url" data-testid="offre-adresse">
            <p className="warning small" role="alert">
              {linkProblem} Saisissez le nom de la bouteille{live.active ? ', ou choisissez une capture de la page' : ''} ; l’adresse sera gardée comme lien de référence.
            </p>
          </div>
        )}
        {offer && (
          <div className="offer-read" data-testid="offre-lue">
            <p className="small">
              <strong>Lu sur {offer.seller}</strong> le {new Date(offer.read_at).toLocaleString('fr-CH', { dateStyle: 'short', timeStyle: 'short' })}
              {offer.status && ` · offre ${offer.status}`}
            </p>
            {offer.items.length > 1 && (
              <>
                <p className="muted small">Cette offre contient plusieurs bouteilles : choisissez celle à analyser.</p>
                <ul className="plain-list">
                  {offer.items.map((i, n) => (
                    <li key={`${i.name}-${n}`}>
                      <button type="button" className="btn" aria-pressed={form.name === i.name} disabled={busy} onClick={() => void run((mine) => choose(i, 'offre', form, mine), 'Analyse impossible.')}>
                        {i.name}
                        {i.price_chf !== null && <> · <span className="amount">{chf(i.price_chf)}</span></>}
                      </button>
                    </li>
                  ))}
                </ul>
                {offer.more > 0 && <p className="muted small">{offer.more} autre(s) non affichée(s).</p>}
              </>
            )}
          </div>
        )}
        {url && (linkProblem || offer) && (
          <label className="field">
            <span>Nom de la bouteille</span>
            <input value={form.name} onChange={(e) => rename({ name: e.target.value })} required maxLength={200} />
          </label>
        )}
        {captured && (
          <p className="muted small" role="note">
            {captured.source}
            {captured.seller && ` · vendeur : ${captured.seller}`}
          </p>
        )}
        <label className="field">
          <span>Prix proposé (CHF, facultatif)</span>
          <input inputMode="decimal" value={form.price} onChange={(e) => typed('price', { price: e.target.value }, e.target.value === '')} />
          {origin('price')}
        </label>
        {bundle && (
          <p className="warning small" role="note">
            Ce prix semble être celui d’un lot : indiquez le prix d’une seule bouteille pour le comparer.
          </p>
        )}
        <div className="offer-actions">
          <button className="btn btn-primary" type="submit" disabled={busy || (name === '' && !(url && !linkProblem && !offer))}>
            Analyser
          </button>
          {capture}
        </div>

        {identity && (
          <div className="offer-identity" data-testid="offre-identite">
            {identity.typos.map((t) => (
              <p key={t.from} className="small">
                « {t.from} » : vouliez-vous dire « {t.to} » ?{' '}
                <button type="button" className="btn-link" disabled={busy} onClick={() => void run(async (mine) => {
                  const next = { ...onlyTyped(form), ...(url ? { name: t.name } : { offer: t.name }) };
                  setForm(next);
                  setCandidates(null);
                  await conclude(next, mine);
                }, 'Analyse impossible.')}>
                  Utiliser « {t.to} »
                </button>
              </p>
            ))}
            {live.active && !form.origin.profile && !candidates && (
              <button type="button" className="btn" disabled={busy} onClick={() => void recognise()}>
                Reconnaître la bouteille avec l’IA
              </button>
            )}
            <LiveAiNote state={live.state} />
            {candidates && (
              <div data-testid="offre-candidats">
                {candidates.message ? (
                  <p className="muted small">{candidates.message}</p>
                ) : (
                  <>
                    <p className="muted small">{candidates.source}. Est-ce l’une de ces bouteilles ?</p>
                    <ul className="plain-list">
                      {candidates.list.map((c) => (
                        <li key={c.name}>
                          <strong>{c.name}</strong>
                          <span className="muted small">
                            {' '}
                            {[c.category?.name, c.country, c.abv !== null && `${c.abv} %`, `certitude ${c.confidence}`].filter(Boolean).join(' · ')}
                          </span>{' '}
                          <button type="button" className="btn" disabled={busy} aria-label={`C’est ${c.name}`} onClick={() => void confirm(c)}>
                            C’est celle-ci
                          </button>
                        </li>
                      ))}
                    </ul>
                    <button type="button" className="btn-link" onClick={() => setCandidates(null)}>
                      Aucune de celles-ci
                    </button>
                  </>
                )}
              </div>
            )}
            {others.length > 0 && (
              <details>
                <summary>De la même maison dans vos fiches ({others.length})</summary>
                <ul className="plain-list">
                  {others.map((r) => (
                    <li key={r.id}>
                      <a href={`/gestion/collection?fiche=${r.id}`}>{r.name}</a>
                      {r.score !== null && <span className="muted"> · {r.score}/100</span>}{' '}
                      {Object.keys(r.axes).length > 0 && (
                        <button type="button" className="btn-link" disabled={busy} onClick={() => void run(async (mine) => {
                          const next = fill({ ...form, origin: { ...form.origin, profile: undefined } }, { category: form.category ? null : r.category?.slug, axes: r.axes, families: r.families }, 'estime');
                          setForm(next);
                          await analyse(next, mine);
                        }, 'Analyse impossible.')}>
                          Partir de son profil (estimation)
                        </button>
                      )}
                    </li>
                  ))}
                </ul>
              </details>
            )}
          </div>
        )}

        <details className="advice-more" data-testid="offre-avancee">
          <summary>Voir ou préciser la bouteille (facultatif, rend l’analyse plus juste)</summary>
          <label className="field">
            <span>Catégorie</span>
            <select value={form.category} onChange={(e) => typed('category', { category: e.target.value }, e.target.value === '')}>
              <option value="">Non précisée</option>
              {categories.map((c) => (
                <option key={c.slug} value={c.slug}>
                  {c.name}
                </option>
              ))}
            </select>
            {origin('category')}
          </label>
          <label className="field">
            <span>Degré (% vol., facultatif)</span>
            <input inputMode="decimal" value={form.abv} onChange={(e) => typed('abv', { abv: e.target.value }, e.target.value === '')} />
            {origin('abv')}
          </label>
          <label className="field">
            <span>Format de ce prix (cl, facultatif)</span>
            <input inputMode="numeric" value={form.volume} onChange={(e) => typed('volume', { volume: e.target.value }, e.target.value === '')} />
            {origin('volume')}
          </label>
          <fieldset className="advice-profile">
            <legend>Profil gustatif connu (facultatif, 0 = absent)</legend>
            {origin('profile')}
            {axes.map((a) => (
              <label key={a.key} className="field">
                <span>{a.label}</span>
                <select
                  value={form.axes[a.key] ?? ''}
                  onChange={(e) => {
                    const next = { ...form.axes };
                    if (e.target.value === '') delete next[a.key];
                    else next[a.key] = Number(e.target.value);
                    typed('profile', { axes: next }, Object.keys(next).length === 0 && form.families.length === 0);
                  }}
                >
                  <option value="">Inconnu</option>
                  {[0, 1, 2, 3, 4, 5].map((n) => (
                    <option key={n} value={n}>
                      {n}
                    </option>
                  ))}
                </select>
              </label>
            ))}
          </fieldset>
          <fieldset>
            <legend>Familles aromatiques (facultatif)</legend>
            <div className="advice-families">
              {families.map((f) => (
                <label key={f.key}>
                  <input
                    type="checkbox"
                    checked={form.families.includes(f.key)}
                    onChange={() => {
                      const next = form.families.includes(f.key) ? form.families.filter((x) => x !== f.key) : [...form.families, f.key];
                      typed('profile', { families: next }, next.length === 0 && Object.keys(form.axes).length === 0);
                    }}
                  />{' '}
                  {f.label}
                </label>
              ))}
            </div>
          </fieldset>
        </details>
      </form>
      {busy && <p className="muted small">Un instant…</p>}
      {error && <p role="alert">{error}</p>}
      {analysis && (
        <div className="advice-result" role="status">
          <h3>{analysis.result.name}</h3>
          <AnalysisSummary analysis={analysis.result} />
          <details className="advice-more">
            <summary>Voir le détail de l’analyse</summary>
            <AnalysisDetails analysis={analysis.result} />
          </details>
          <p className="muted">La décision vous appartient.</p>
          <div className="advice-keep">
            <label className="field">
              <span>Note pour la liste d’envies (facultatif)</span>
              <input value={note} maxLength={2000} onChange={(e) => setNote(e.target.value)} />
            </label>
            <label className="field">
              <span>Lien de référence (facultatif)</span>
              <input type="url" inputMode="url" value={link} maxLength={500} placeholder="https://" onChange={(e) => setLink(e.target.value)} />
            </label>
            <button type="button" className="btn" disabled={busy || saved !== null} onClick={() => void keep()}>
              {saved !== null ? 'Gardée dans ma liste d’envies' : 'Garder dans ma liste d’envies'}
            </button>
          </div>
        </div>
      )}
      {saved !== null && (
        <p className="muted small">
          <a href="/gestion/sommelier/envies" onClick={(e) => (e.preventDefault(), navigate('/gestion/sommelier/envies'))}>
            Voir ma liste d’envies
          </a>
        </p>
      )}
    </div>
  );
}
