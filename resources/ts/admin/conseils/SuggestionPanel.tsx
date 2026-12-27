import { useState } from 'react';
import { HttpError, requestJson } from '../../shared/http';
import { navigate } from '../router';

interface Suggestion {
  request: string;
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

const fiche = (id: string) => `/gestion/collection?fiche=${id}`;

/**
 * « Demander une suggestion » (mandat du 27.12) : critères libres et budget ; pistes locales tirées du profil,
 * repères parmi les bouteilles appréciées et envies déjà notées. Aucune référence extérieure n'est inventée.
 */
export function SuggestionPanel({ categories }: { categories: { slug: string; name: string }[] }) {
  const [request, setRequest] = useState('');
  const [category, setCategory] = useState('');
  const [budget, setBudget] = useState('');
  const [result, setResult] = useState<Suggestion | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);

  const submit = async () => {
    setBusy(true);
    setError(null);
    setResult(null);
    try {
      const r = await requestJson<{ suggestion: Suggestion }>('POST', '/gestion/api/conseils/suggestion', {
        request: request.trim() || null,
        category: category || null,
        budget_chf: budget === '' ? null : Number(budget.replace(',', '.')),
      });
      setResult(r.suggestion);
    } catch (e) {
      setError(e instanceof HttpError ? e.message : 'Suggestion impossible.');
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
        <label className="field">
          <span>Ce que vous cherchez (facultatif)</span>
          <textarea rows={2} maxLength={500} value={request} onChange={(e) => setRequest(e.target.value)} placeholder="Un cadeau, un rhum pour l’apéritif…" />
        </label>
        <label className="field">
          <span>Catégorie</span>
          <select value={category} onChange={(e) => setCategory(e.target.value)}>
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
          <input inputMode="decimal" value={budget} onChange={(e) => setBudget(e.target.value)} />
        </label>
        <button className="btn btn-primary" type="submit" disabled={busy}>
          Proposer des pistes
        </button>
      </form>
      {error && <p role="alert">{error}</p>}
      {result && (
        <div className="advice-result" role="status">
          <p className="muted small">
            {result.basis_note} Fiabilité : {result.confidence}.
          </p>
          <h3>À rechercher</h3>
          {result.seek.length ? (
            <ul>
              {result.seek.map((x) => (
                <li key={x}>{x}</li>
              ))}
            </ul>
          ) : (
            <p className="muted">Pas encore de tendance nette dans ce que vous appréciez.</p>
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
                  {w.price_chf !== null && ` · ${w.price_chf} CHF vus`}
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
