import { useCallback, useEffect, useState } from 'react';
import { HttpError, requestJson } from '../../shared/http';

export interface SavedAnalysis {
  verdict: string;
  goal: string | null;
  reasons: string[];
  counter: string[];
  dimensions: { affinite: { level: string; confidence: string }; complementarite: string; qualite: string; prix: string };
  missing: string[];
}
interface Idea {
  id: string;
  name: string;
  criteria: { category: string | null; price_chf: number | null };
  analysis: SavedAnalysis;
  analysedAt: string;
  note: string | null;
  status: 'envie' | 'achetee' | 'abandonnee';
}

const base = '/gestion/api/conseils/envies';
const STATUS: Record<Idea['status'], string> = { envie: 'Envie', achetee: 'Achetée', abandonnee: 'Abandonnée' };
const when = (iso: string) => new Date(iso).toLocaleDateString('fr-CH');
const fail = (e: unknown) => (e instanceof HttpError && e.status === 422 ? 'Valeur invalide.' : 'L’action a échoué. Réessayez.');

/**
 * Liste d'envies (lot 4b) : bouteilles envisagées avec l'analyse conservée et datée, refaisable avec le
 * profil du moment. Privée, sans recherche externe ni IA ; rien n'est visible des invités.
 */
export function Wishlist({ version }: { version: number }) {
  const [ideas, setIdeas] = useState<Idea[] | null>(null);
  const [message, setMessage] = useState<string | null>(null);
  const [filter, setFilter] = useState<'envie' | 'toutes'>('envie');

  const load = useCallback(() => {
    requestJson<{ ideas: Idea[] }>('GET', base)
      .then((r) => setIdeas(r.ideas))
      .catch(() => setMessage('Liste indisponible.'));
  }, []);
  useEffect(load, [load, version]);

  const act = async (fn: () => Promise<unknown>, done: string) => {
    setMessage(null);
    try {
      await fn();
      setMessage(done);
      load();
    } catch (e) {
      setMessage(fail(e));
    }
  };

  const shown = (ideas ?? []).filter((i) => filter === 'toutes' || i.status === 'envie');

  return (
    <section className="wishlist" aria-labelledby="envies-titre">
      <h2 id="envies-titre">Ma liste d’envies</h2>
      <div className="wishlist-filter" role="group" aria-label="Afficher">
        <button type="button" className="btn" aria-pressed={filter === 'envie'} onClick={() => setFilter('envie')}>
          Envies en cours
        </button>
        <button type="button" className="btn" aria-pressed={filter === 'toutes'} onClick={() => setFilter('toutes')}>
          Toutes
        </button>
      </div>
      {message && <p role="status">{message}</p>}
      {ideas === null ? (
        <p className="muted">Chargement…</p>
      ) : shown.length === 0 ? (
        <p className="muted">Aucune envie pour l’instant : analysez une bouteille, puis gardez-la dans la liste.</p>
      ) : (
        <ul className="wishlist-list">
          {shown.map((i) => (
            <li key={i.id} data-testid="wish">
              <strong>{i.name}</strong>
              <span className="muted">
                {STATUS[i.status]} · analysée le {when(i.analysedAt)}
                {i.criteria.price_chf !== null ? ` · prix vu ${i.criteria.price_chf} CHF (non vérifié)` : ''}
              </span>
              <p>{i.analysis.verdict}</p>
              {i.note && <p className="muted">Note : {i.note}</p>}
              <div className="wishlist-actions">
                <button type="button" className="btn" onClick={() => void act(() => requestJson('POST', `${base}/${i.id}/analyse`), `« ${i.name} » réanalysée avec votre profil actuel.`)}>
                  Refaire l’analyse
                </button>
                <label>
                  <span className="sr-only">Statut de {i.name}</span>
                  <select
                    value={i.status}
                    onChange={(e) => void act(() => requestJson('PUT', `${base}/${i.id}`, { status: e.target.value }), 'Statut mis à jour.')}
                  >
                    {(Object.keys(STATUS) as Idea['status'][]).map((s) => (
                      <option key={s} value={s}>
                        {STATUS[s]}
                      </option>
                    ))}
                  </select>
                </label>
                <button
                  type="button"
                  className="btn"
                  onClick={() => {
                    if (window.confirm(`Retirer « ${i.name} » de la liste ? L’analyse conservée sera supprimée.`))
                      void act(() => requestJson('DELETE', `${base}/${i.id}`), `« ${i.name} » retirée.`);
                  }}
                >
                  Retirer
                </button>
              </div>
            </li>
          ))}
        </ul>
      )}
    </section>
  );
}
