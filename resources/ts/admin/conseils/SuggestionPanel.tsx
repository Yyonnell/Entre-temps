import { useRef, useState } from 'react';
import { httpMessage, requestJson } from '../../shared/http';
import { chf } from '../../shared/money';
import { LiveAiNote, useLiveAi } from '../ia/live';
import { navigate } from '../router';

interface Suggestion {
  request: string;
  approach: 'gouts' | 'decouvrir';
  budget_chf: number | null;
  scope: string;
  basis_note: string;
  confidence: string;
  seek: string[];
  avoid: string[];
  references: { id: string; name: string; score: number | null }[];
  wishes: { id: string; name: string; price_chf: number | null }[];
  limits: string;
}

interface Ideas {
  source: string;
  /** Profil qui a servi, et sa limite. */
  basis_note: string | null;
  ideas: { name: string; why: string | null; check: string | null; owned: boolean }[];
  message: string | null;
}

const fiche = (id: string) => `/gestion/collection?fiche=${id}`;

/**
 * « Demander une suggestion » (mandat du 27.12) : critères libres et budget ; pistes locales tirées du profil,
 * repères parmi les bouteilles appréciées et envies déjà notées. Aucune référence extérieure n'est inventée.
 */
export function SuggestionPanel({ categories }: { categories: { slug: string; name: string }[] }) {
  const [request, setRequest] = useState('');
  const [category, setCategory] = useState('');
  const [budget, setBudget] = useState('');
  const [approach, setApproach] = useState<'gouts' | 'decouvrir'>('gouts');
  const [result, setResult] = useState<Suggestion | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);

  const [ideas, setIdeas] = useState<Ideas | null>(null);
  const live = useLiveAi();
  const turn = useRef(0);
  const criteria = () => ({ request: request.trim() || null, category: category || null, budget_chf: budget === '' ? null : Number(budget.replace(',', '.')), approche: approach });
  /** Un critère changé rend la réponse affichée caduque ; aucun appel ne part tout seul. */
  const change = (apply: () => void) => {
    apply();
    turn.current++;
    setIdeas(null);
    setResult(null);
    setError(null);
  };
  /** Bouteilles précises : sur ce geste seulement. */
  const askAi = async () => {
    setBusy(true);
    setError(null);
    setIdeas(null);
    const mine = ++turn.current;
    try {
      const r = await requestJson<Ideas>('POST', '/gestion/api/ia-directe/suggestion', criteria());
      if (mine === turn.current) setIdeas(r);
    } catch (e) {
      if (mine === turn.current) setError(httpMessage(e, 'Suggestion impossible.'));
    } finally {
      setBusy(false);
      live.refresh();
    }
  };
  const submit = async () => {
    setBusy(true);
    setError(null);
    setResult(null);
    const mine = ++turn.current;
    try {
      const r = await requestJson<{ suggestion: Suggestion }>('POST', '/gestion/api/conseils/suggestion', criteria());
      if (mine === turn.current) setResult(r.suggestion);
    } catch (e) {
      if (mine === turn.current) setError(httpMessage(e, 'Suggestion impossible.'));
    } finally {
      setBusy(false);
    }
  };
  const link = (to: string, label: string) => (
    <a href={to} onClick={(e) => (e.preventDefault(), navigate(to))}>
      {label}
    </a>
  );

  return (
    <div className="plus-block" data-testid="suggestion">
      <h2>Demander une suggestion</h2>
      <form
        onSubmit={(e) => {
          e.preventDefault();
          void submit();
        }}
      >
        <div className="advice-paths" role="group" aria-label="Approche">
          {(
            [
              ['gouts', 'Selon mes goûts'],
              ['decouvrir', 'Découvrir autre chose'],
            ] as const
          ).map(([key, label]) => (
            <button key={key} className="btn btn-pill" type="button" aria-pressed={approach === key} onClick={() => change(() => setApproach(key))}>
              {label}
            </button>
          ))}
        </div>
        <p className="muted small">
          {approach === 'gouts' ? 'Au plus près de ce que vous appréciez dans vos évaluations.' : 'Des styles peu présents chez vous, sans aller vers ce que vous appréciez moins.'}
        </p>
        <label className="field">
          <span>Ce que vous cherchez (facultatif)</span>
          <textarea rows={2} maxLength={500} value={request} onChange={(e) => change(() => setRequest(e.target.value))} placeholder="Un cadeau, un rhum pour l’apéritif…" />
        </label>
        <label className="field">
          <span>Catégorie</span>
          <select value={category} onChange={(e) => change(() => setCategory(e.target.value))}>
            <option value="">Toutes</option>
            {categories.map((c) => (
              <option key={c.slug} value={c.slug}>
                {c.name}
              </option>
            ))}
          </select>
        </label>
        <label className="field">
          <span>Budget (CHF, facultatif)</span>
          <input inputMode="decimal" value={budget} onChange={(e) => change(() => setBudget(e.target.value))} />
        </label>
        <button className="btn btn-primary" type="submit" disabled={busy}>
          Proposer des pistes
        </button>{' '}
        {live.active && (
          <button className="btn" type="button" disabled={busy} onClick={() => void askAi()}>
            Proposer des bouteilles avec l’IA
          </button>
        )}
        <LiveAiNote state={live.state} />
      </form>
      {error && <p role="alert">{error}</p>}
      {ideas && (
        <div className="advice-result" role="status" data-testid="idees-ia">
          <h3>Bouteilles à rechercher</h3>
          {ideas.message ? (
            <p className="muted">{ideas.message}</p>
          ) : (
            <>
              <p className="muted small">{ideas.source}</p>
              {ideas.basis_note && <p className="muted small">{ideas.basis_note}</p>}
              <ul>
                {ideas.ideas.map((i) => (
                  <li key={i.name}>
                    <strong>{i.name}</strong>
                    {i.owned && ' (déjà dans vos fiches)'}
                    {i.why && ` : ${i.why}`}
                    {i.check && <span className="muted small"> À vérifier : {i.check}</span>}
                  </li>
                ))}
              </ul>
            </>
          )}
        </div>
      )}
      {result && (
        <div className="advice-result" role="status">
          <p className="muted small">
            {result.basis_note} Fiabilité : {result.confidence}.
          </p>
          <h3>{result.approach === 'decouvrir' ? 'À explorer' : 'Goûts à rechercher'}</h3>
          {result.seek.length ? (
            <ul>
              {result.seek.map((x) => (
                <li key={x}>{x}</li>
              ))}
            </ul>
          ) : (
            <p className="muted">{result.approach === 'decouvrir' ? 'Votre collection couvre déjà tous les styles connus ici.' : 'Pas encore de tendance nette dans ce que vous appréciez : précisez votre demande ou essayez « Découvrir autre chose ».'}</p>
          )}
          {result.avoid.length > 0 && (
            <>
              <h3>Plutôt à éviter</h3>
              <ul>
                {result.avoid.map((x) => (
                  <li key={x}>{x}</li>
                ))}
              </ul>
            </>
          )}
          {result.references.length > 0 && (
            <p>
              <strong>Vos repères :</strong>{' '}
              {result.references.map((r, i) => (
                <span key={r.id}>
                  {i > 0 && ', '}
                  {link(fiche(r.id), `${r.name}${r.score !== null ? ` (${r.score}/100)` : ''}`)}
                </span>
              ))}
            </p>
          )}
          <h3>Déjà dans votre liste d’envies</h3>
          {result.wishes.length ? (
            <ul>
              {result.wishes.map((w) => (
                <li key={w.id}>
                  {w.name}
                  {w.price_chf !== null && <> · <span className="amount">{chf(w.price_chf)}</span> vus</>}
                </li>
              ))}
            </ul>
          ) : (
            <p className="muted">Aucune envie notée ne correspond.</p>
          )}
          <p className="muted small">{result.limits}</p>
          <p className="muted small">{link('/gestion/sommelier/envies', 'Voir ma liste d’envies')}</p>
        </div>
      )}
    </div>
  );
}
