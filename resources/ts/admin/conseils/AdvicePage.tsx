import { useEffect, useRef, useState } from 'react';
import { HttpError, requestJson } from '../../shared/http';
import { type Analysis, AnalysisDetails, AnalysisSummary } from './AnalysisView';
import { offerUrl } from './offer';
import { navigate } from '../router';
import { type CategoryProfile, type Profile } from './ProfileView';
import { SuggestionPanel } from './SuggestionPanel';

interface Ref {
  key: string;
  label: string;
}
interface State {
  profile: Profile;
  by_category: CategoryProfile[];
  subcategory_min: number;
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
  price_volume_cl?: number | null;
}

const base = '/gestion/api/conseils';

/**
 * Mon sommelier › Conseils d'achat (lot 4, socle local ; mandat du 27.12) : deux parcours, analyser une offre
 * ou demander une suggestion, sans recherche externe ni IA. La liste d'envies a sa propre entrée.
 */
export function AdvicePage() {
  const [path, setPath] = useState<'analyse' | 'suggestion'>('analyse');
  const [state, setState] = useState<State | null>(null);
  const [error, setError] = useState<string | null>(null);
  // Champ unique (mandat du 28.12) : un nom, ou l'adresse d'une page marchande, qui n'est jamais consultée ici.
  const [offer, setOffer] = useState('');
  const [nameForUrl, setNameForUrl] = useState('');
  const [category, setCategory] = useState('');
  const [axes, setAxes] = useState<Record<string, number>>({});
  const [families, setFamilies] = useState<string[]>([]);
  const [price, setPrice] = useState('');
  const [priceVolume, setPriceVolume] = useState('');
  // Résultat et critères réellement analysés, figés ensemble : toute modification du formulaire les invalide.
  const [analysis, setAnalysis] = useState<{ criteria: Criteria; result: Analysis } | null>(null);
  const seq = useRef(0);
  const [busy, setBusy] = useState(false);
  const [note, setNote] = useState('');
  const [link, setLink] = useState('');
  const [saved, setSaved] = useState<string | null>(null);

  useEffect(() => {
    requestJson<State>('GET', `${base}/profil`)
      .then(setState)
      .catch(() => setError('Profil indisponible.'));
  }, []);

  if (!state) return <section className="plus">{error ? <p role="alert">{error}</p> : <p>Chargement…</p>}</section>;

  const edit = (apply: () => void) => {
    apply();
    seq.current++;
    setAnalysis(null);
    setSaved(null);
  };

  const url = offerUrl(offer);
  const name = (url ? nameForUrl : offer).trim();

  const submit = async () => {
    const criteria: Criteria = {
      name,
      category: category || null,
      axes,
      families,
      price_chf: price === '' ? null : Number(price.replace(',', '.')),
      price_volume_cl: price === '' || priceVolume === '' ? null : Number(priceVolume),
    };
    const mine = ++seq.current;
    setBusy(true);
    setError(null);
    setAnalysis(null);
    setSaved(null);
    try {
      const r = await requestJson<{ analysis: Analysis }>('POST', `${base}/analyse`, criteria);
      if (mine === seq.current) {
        setAnalysis({ criteria, result: r.analysis });
        setLink(url ?? '');
      }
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
      <div className="advice-paths" role="group" aria-label="Parcours">
        <button className="btn btn-pill" type="button" aria-pressed={path === 'analyse'} onClick={() => setPath('analyse')}>
          Analyser une offre
        </button>
        <button className="btn btn-pill" type="button" aria-pressed={path === 'suggestion'} onClick={() => setPath('suggestion')}>
          Demander une suggestion
        </button>
      </div>

      {path === 'suggestion' ? (
        <SuggestionPanel categories={state.categories} />
      ) : (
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
            <input value={offer} onChange={(e) => edit(() => setOffer(e.target.value))} required maxLength={500} autoCapitalize="none" autoComplete="off" />
          </label>
          {url && (
            <div className="advice-url" data-testid="offre-adresse">
              <p className="warning small" role="note">
                La lecture des pages marchandes n’est pas activée : cette adresse n’a pas été consultée. Recopiez le nom de la bouteille ; l’adresse sera
                gardée comme lien de référence.
              </p>
              <label className="field">
                <span>Nom de la bouteille, tel qu’affiché sur la page</span>
                <input value={nameForUrl} onChange={(e) => edit(() => setNameForUrl(e.target.value))} required maxLength={200} />
              </label>
            </div>
          )}
          <label className="field">
            <span>Prix proposé (CHF, facultatif)</span>
            <input inputMode="decimal" value={price} onChange={(e) => edit(() => setPrice(e.target.value))} />
          </label>
          <details className="advice-more" data-testid="offre-avancee">
            <summary>Préciser le profil (facultatif, rend l’analyse plus juste)</summary>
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
            <span>Format de ce prix (cl, facultatif)</span>
            <input inputMode="numeric" value={priceVolume} onChange={(e) => edit(() => setPriceVolume(e.target.value))} />
          </label>
          </details>
          <button className="btn btn-primary" type="submit" disabled={busy || name === ''}>
            Analyser
          </button>
        </form>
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
                <span>Lien de référence (facultatif, jamais consulté par l’application)</span>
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
      )}
    </section>
  );
}
