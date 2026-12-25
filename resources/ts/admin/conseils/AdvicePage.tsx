import { useEffect, useRef, useState } from 'react';
import { HttpError, requestJson } from '../../shared/http';
import { type Analysis, AnalysisDetails } from './AnalysisView';
import { Wishlist } from './Wishlist';

interface Evidence {
  id: string;
  name: string;
  category: string | null;
  score: number | null;
  rated_on: string | null;
  favorite: boolean;
  repurchase: string | null;
  archived: boolean;
}
interface AxisRow {
  key: string;
  label: string;
  liked_mean: number | null;
  disliked_mean: number | null;
  trend: string | null;
  confidence: string;
  liked: { name: string; value: number }[];
  disliked: { name: string; value: number }[];
}
interface Profile {
  liked: Evidence[];
  disliked: Evidence[];
  axes: AxisRow[];
  families: { key: string; label: string; liked: string[]; disliked: string[]; tendency: string }[];
  categories: { category: string | null; liked: number; rated: number; mean_score: number | null }[];
  missing: { rated: number; active_unrated: number; liked_without_profile: number };
  confidence: string;
}
interface Ref {
  key: string;
  label: string;
}
interface State {
  profile: Profile;
  thresholds: { liked_min: number; disliked_max: number };
  axes: Ref[];
  families: Ref[];
  categories: { slug: string; name: string }[];
}
interface Criteria {
  name: string;
  category: string | null;
  axes: Record<string, number>;
  families: string[];
  price_chf: number | null;
}

const base = '/gestion/api/conseils';
const who = (e: Evidence) =>
  `${e.name}${e.score !== null ? ` (${e.score}/100${e.rated_on ? `, ${new Date(e.rated_on).toLocaleDateString('fr-CH')}` : ''})` : ''}${e.favorite ? ' ★' : ''}${e.archived ? ' · terminée' : ''}`;

/** Conseils d'achat (lot 4, socle local) : profil explicable et analyse critique, sans recherche externe. */
export function AdvicePage() {
  const [state, setState] = useState<State | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [name, setName] = useState('');
  const [category, setCategory] = useState('');
  const [axes, setAxes] = useState<Record<string, number>>({});
  const [families, setFamilies] = useState<string[]>([]);
  const [price, setPrice] = useState('');
  // Résultat et critères réellement analysés, figés ensemble : toute modification du formulaire les invalide.
  const [analysis, setAnalysis] = useState<{ criteria: Criteria; result: Analysis } | null>(null);
  const seq = useRef(0);
  const [busy, setBusy] = useState(false);
  const [note, setNote] = useState('');
  const [link, setLink] = useState('');
  const [saved, setSaved] = useState<string | null>(null);
  const [wishVersion, setWishVersion] = useState(0);

  useEffect(() => {
    requestJson<State>('GET', `${base}/profil`)
      .then(setState)
      .catch(() => setError('Profil indisponible.'));
  }, []);

  if (!state) return <section className="plus">{error ? <p role="alert">{error}</p> : <p>Chargement…</p>}</section>;
  const p = state.profile;

  const edit = (apply: () => void) => {
    apply();
    seq.current++;
    setAnalysis(null);
    setSaved(null);
  };

  const submit = async () => {
    const criteria: Criteria = {
      name,
      category: category || null,
      axes,
      families,
      price_chf: price === '' ? null : Number(price.replace(',', '.')),
    };
    const mine = ++seq.current;
    setBusy(true);
    setError(null);
    setAnalysis(null);
    setSaved(null);
    try {
      const r = await requestJson<{ analysis: Analysis }>('POST', `${base}/analyse`, criteria);
      if (mine === seq.current) setAnalysis({ criteria, result: r.analysis });
    } catch (e) {
      if (mine === seq.current) setError(e instanceof HttpError ? e.message : 'Analyse impossible.');
    } finally {
      setBusy(false);
    }
  };

  // Conserve l'analyse affichée : mêmes critères que ceux analysés ; le serveur la refait et renvoie ce qu'il a enregistré.
  const keep = async () => {
    if (!analysis) return;
    const mine = seq.current;
    setBusy(true);
    setError(null);
    try {
      const r = await requestJson<{ idea: { name: string; analysis: Analysis } }>('POST', `${base}/envies`, { ...analysis.criteria, note: note.trim() || null, reference_url: link.trim() || null });
      setWishVersion((v) => v + 1);
      if (mine === seq.current) {
        setAnalysis({ criteria: analysis.criteria, result: r.idea.analysis });
        setSaved(r.idea.name);
        setNote('');
        setLink('');
      }
    } catch (e) {
      setError(e instanceof HttpError ? e.message : 'Conservation impossible.');
    } finally {
      setBusy(false);
    }
  };

  return (
    <section className="plus advice" aria-labelledby="conseils-titre">
      <h1 id="conseils-titre">Conseils d’achat</h1>
      <p className="muted">
        Pour éclairer une décision, pas pour pousser à l’achat. Tout est calculé ici, à partir de vos évaluations : aucune recherche externe, aucune offre ni
        aucun prix inventé.
      </p>

      <div className="plus-block">
        <h2>Votre profil</h2>
        <p>
          Appréciées : note ≥ {state.thresholds.liked_min} ou favori. Moins appréciées : note ≤ {state.thresholds.disliked_max}. Une bouteille non évaluée ne
          compte pas comme un avis négatif. Confiance : <strong>{p.confidence}</strong>.
        </p>
        <p className="muted">
          {p.missing.rated} bouteille(s) évaluée(s) · {p.missing.active_unrated} en collection sans évaluation · {p.missing.liked_without_profile} appréciée(s)
          sans profil gustatif.
        </p>
        <h3>Appréciées</h3>
        {p.liked.length ? <ul>{p.liked.map((e) => <li key={e.id}>{who(e)}</li>)}</ul> : <p className="muted">Aucune pour l’instant.</p>}
        <h3>Moins appréciées</h3>
        {p.disliked.length ? <ul>{p.disliked.map((e) => <li key={e.id}>{who(e)}</li>)}</ul> : <p className="muted">Aucune.</p>}
        <h3>Tendances par axe</h3>
        <ul className="advice-axes">
          {p.axes.map((a) => (
            <li key={a.key}>
              <strong>{a.label}</strong> : {a.trend ?? 'pas de tendance nette'}
              {a.liked_mean !== null && ` · appréciées ${a.liked_mean}/5`}
              {a.disliked_mean !== null && ` · moins appréciées ${a.disliked_mean}/5`}
              <details>
                <summary>Justification</summary>
                <p className="muted">
                  {[...a.liked.map((x) => `${x.name} ${x.value}/5`), ...a.disliked.map((x) => `${x.name} ${x.value}/5 (moins appréciée)`)].join(' · ')}
                </p>
              </details>
            </li>
          ))}
        </ul>
        {p.families.length > 0 && (
          <>
            <h3>Familles aromatiques</h3>
            <ul>
              {p.families.map((f) => (
                <li key={f.key}>
                  {f.label} : {f.tendency} ({[...f.liked, ...f.disliked.map((n) => `${n} −`)].join(', ')})
                </li>
              ))}
            </ul>
          </>
        )}
      </div>

      <div className="plus-block">
        <h2>Analyser une bouteille envisagée</h2>
        <form
          onSubmit={(e) => {
            e.preventDefault();
            void submit();
          }}
        >
          <label className="field">
            <span>Nom (expression exacte si possible)</span>
            <input value={name} onChange={(e) => edit(() => setName(e.target.value))} required maxLength={200} />
          </label>
          <label className="field">
            <span>Catégorie</span>
            <select value={category} onChange={(e) => edit(() => setCategory(e.target.value))}>
              <option value="">Non précisée</option>
              {state.categories.map((c) => (
                <option key={c.slug} value={c.slug}>
                  {c.name}
                </option>
              ))}
            </select>
          </label>
          <fieldset className="advice-profile">
            <legend>Profil gustatif connu (facultatif, 0 = absent)</legend>
            {state.axes.map((a) => (
              <label key={a.key} className="field">
                <span>{a.label}</span>
                <select
                  value={axes[a.key] ?? ''}
                  onChange={(e) => {
                    const next = { ...axes };
                    if (e.target.value === '') delete next[a.key];
                    else next[a.key] = Number(e.target.value);
                    edit(() => setAxes(next));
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
              {state.families.map((f) => (
                <label key={f.key}>
                  <input
                    type="checkbox"
                    checked={families.includes(f.key)}
                    onChange={() => edit(() => setFamilies(families.includes(f.key) ? families.filter((x) => x !== f.key) : [...families, f.key]))}
                  />{' '}
                  {f.label}
                </label>
              ))}
            </div>
          </fieldset>
          <label className="field">
            <span>Prix vu (CHF, facultatif, non vérifié)</span>
            <input inputMode="decimal" value={price} onChange={(e) => edit(() => setPrice(e.target.value))} />
          </label>
          <button className="btn btn-primary" type="submit" disabled={busy || name.trim() === ''}>
            Analyser
          </button>
        </form>
        {error && <p role="alert">{error}</p>}
        {analysis && (
          <div className="advice-result" role="status">
            <h3>
              {analysis.result.name} : {analysis.result.verdict}
            </h3>
            <AnalysisDetails analysis={analysis.result} />
            <p className="muted">La décision vous appartient.</p>
            <div className="advice-keep">
              <label className="field">
                <span>Note pour la liste d’envies (facultatif)</span>
                <input value={note} maxLength={2000} onChange={(e) => setNote(e.target.value)} />
              </label>
              <label className="field">
                <span>Lien de référence (facultatif, jamais consulté par l’application)</span>
                <input type="url" inputMode="url" value={link} maxLength={500} placeholder="https://" onChange={(e) => setLink(e.target.value)} />
              </label>
              <button type="button" className="btn" disabled={busy || saved !== null} onClick={() => void keep()}>
                {saved !== null ? 'Gardée dans ma liste d’envies' : 'Garder dans ma liste d’envies'}
              </button>
            </div>
          </div>
        )}
        <Wishlist version={wishVersion} categories={state.categories} />
      </div>
    </section>
  );
}
