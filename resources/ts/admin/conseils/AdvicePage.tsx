import { useEffect, useState } from 'react';
import { HttpError, requestJson } from '../../shared/http';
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
interface Analysis {
  name: string;
  verdict: string;
  goal: string | null;
  reasons: string[];
  counter: string[];
  identity: { status: string; note: string };
  dimensions: { affinite: { level: string; confidence: string }; complementarite: string; qualite: string; prix: string };
  similar: { id: string; name: string; category: string | null; similarity: number; active: boolean; score: number | null }[];
  missing: string[];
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
  const [analysis, setAnalysis] = useState<Analysis | null>(null);
  const [busy, setBusy] = useState(false);
  const [note, setNote] = useState('');
  const [saved, setSaved] = useState<string | null>(null);
  const [wishVersion, setWishVersion] = useState(0);

  useEffect(() => {
    requestJson<State>('GET', `${base}/profil`)
      .then(setState)
      .catch(() => setError('Profil indisponible.'));
  }, []);

  if (!state) return <section className="plus">{error ? <p role="alert">{error}</p> : <p>Chargement…</p>}</section>;
  const p = state.profile;

  const submit = async () => {
    setBusy(true);
    setError(null);
    try {
      const r = await requestJson<{ analysis: Analysis }>('POST', `${base}/analyse`, {
        name,
        category: category || null,
        axes,
        families,
        price_chf: price === '' ? null : Number(price.replace(',', '.')),
      });
      setAnalysis(r.analysis);
      setSaved(null);
    } catch (e) {
      setError(e instanceof HttpError ? e.message : 'Analyse impossible.');
    } finally {
      setBusy(false);
    }
  };

  // Conserve l'analyse : le serveur la refait à partir des mêmes critères (rien n'est repris du navigateur).
  const keep = async () => {
    if (!analysis) return;
    setBusy(true);
    setError(null);
    try {
      await requestJson('POST', `${base}/envies`, {
        name,
        category: category || null,
        axes,
        families,
        price_chf: price === '' ? null : Number(price.replace(',', '.')),
        note: note.trim() || null,
      });
      setSaved(analysis.name);
      setNote('');
      setWishVersion((v) => v + 1);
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
            <input value={name} onChange={(e) => setName(e.target.value)} required maxLength={200} />
          </label>
          <label className="field">
            <span>Catégorie</span>
            <select value={category} onChange={(e) => setCategory(e.target.value)}>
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
                    setAxes(next);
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
                    onChange={() => setFamilies(families.includes(f.key) ? families.filter((x) => x !== f.key) : [...families, f.key])}
                  />{' '}
                  {f.label}
                </label>
              ))}
            </div>
          </fieldset>
          <label className="field">
            <span>Prix vu (CHF, facultatif, non vérifié)</span>
            <input inputMode="decimal" value={price} onChange={(e) => setPrice(e.target.value)} />
          </label>
          <button className="btn btn-primary" type="submit" disabled={busy || name.trim() === ''}>
            Analyser
          </button>
        </form>
        {error && <p role="alert">{error}</p>}
        {analysis && (
          <div className="advice-result" role="status">
            <h3>
              {analysis.name} : {analysis.verdict}
            </h3>
            {analysis.goal && <p className="muted">Objectif : {analysis.goal}.</p>}
            {analysis.reasons.length > 0 && (
              <>
                <h4>Pour</h4>
                <ul>{analysis.reasons.map((r) => <li key={r}>{r}</li>)}</ul>
              </>
            )}
            {analysis.counter.length > 0 && (
              <>
                <h4>Contre</h4>
                <ul>{analysis.counter.map((r) => <li key={r}>{r}</li>)}</ul>
              </>
            )}
            <h4>Par dimension</h4>
            <ul>
              <li>
                Affinité gustative : {analysis.dimensions.affinite.level} (confiance du profil : {analysis.dimensions.affinite.confidence})
              </li>
              <li>Complémentarité : {analysis.dimensions.complementarite}</li>
              <li>Qualité documentée : {analysis.dimensions.qualite}</li>
              <li>Prix : {analysis.dimensions.prix}</li>
            </ul>
            <p className="muted">Identité : {analysis.identity.note}</p>
            {analysis.similar.length > 0 && (
              <p className="muted">
                Proches dans votre collection : {analysis.similar.map((s) => `${s.name}${s.active ? '' : ' (terminée)'}`).join(', ')}.
              </p>
            )}
            {analysis.missing.length > 0 && <p className="muted">Pour trancher, il manque : {analysis.missing.join(', ')}.</p>}
            <p className="muted">La décision vous appartient.</p>
            <div className="advice-keep">
              <label className="field">
                <span>Note pour la liste d’envies (facultatif)</span>
                <input value={note} maxLength={2000} onChange={(e) => setNote(e.target.value)} />
              </label>
              <button type="button" className="btn" disabled={busy || saved === analysis.name} onClick={() => void keep()}>
                {saved === analysis.name ? 'Gardée dans ma liste d’envies' : 'Garder dans ma liste d’envies'}
              </button>
            </div>
          </div>
        )}
        <Wishlist version={wishVersion} />
      </div>
    </section>
  );
}
