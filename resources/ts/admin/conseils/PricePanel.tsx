import { useState } from 'react';
import { HttpError, requestJson } from '../../shared/http';
import { chf } from '../../shared/money';
import { todayInZurich } from '../../shared/today';
import type { Market } from './offerResult';
import type { Idea } from './wish';

export interface PriceObservation {
  id: string;
  amount_chf: number;
  volume_cl: number | null;
  merchant: string;
  source_url: string | null;
  observed_on: string;
  origin: 'manual' | 'engine';
  per_70cl: number | null;
  fresh: boolean;
}

export interface Prices {
  observations: PriceObservation[];
  range: { min: number; max: number; sources: number; latest: string } | null;
  position: string | null;
  summary: string | null;
  notes: string[];
  caveat: string;
}

interface Research {
  source: string;
  payload?: Record<string, unknown>;
  proposals: Omit<PriceObservation, 'id' | 'per_70cl' | 'fresh'>[];
  note: string;
}

const day = (iso: string) => new Date(`${iso}T12:00:00`).toLocaleDateString('fr-CH');

/**
 * Prix indicatifs suisses d'une envie (lot 9E) : relevés datés et sourcés, fourchette seulement à partir de deux
 * vendeurs récents, recherche préparée (moteur simulé, aucun prix inventé). Aucune décision d'achat.
 */
export function PricePanel({ idea: { id: ideaId, name, prices, criteria, referenceUrl }, web, onChange }: { idea: Idea; /** Relevé réel chez les marchands possible, sans IA. */ web: boolean; onChange: () => void }) {
  const [busy, setBusy] = useState(false);
  const [form, setForm] = useState<{ amount: string; volume: string; merchant: string; url: string; date: string } | null>(null);
  const [research, setResearch] = useState<Research | null>(null);
  const [message, setMessage] = useState<string | null>(null);
  const base = `/gestion/api/conseils/envies/${ideaId}/prix`;

  const run = async (fn: () => Promise<unknown>, done: string) => {
    setMessage(null);
    try {
      await fn();
      setMessage(done);
      onChange();
    } catch (e) {
      const errors = e instanceof HttpError ? (e.body.errors as Record<string, string[]> | undefined) : undefined;
      setMessage(errors ? (Object.values(errors)[0]?.[0] ?? 'Valeur invalide.') : 'L’action a échoué. Réessayez.');
    }
  };

  /** Prix des marchands, comme dans « Conseils d'achat » : sans IA, seulement à ce geste, acceptés un par un. */
  const search = async () => {
    setMessage(null);
    setBusy(true);
    try {
      if (!web) setResearch(await requestJson<Research>('POST', `${base}/recherche`));
      else {
        const m = await requestJson<Market>('POST', '/gestion/api/conseils/offre/prix', { name, category: criteria.category, abv: criteria.abv ?? null, price_chf: criteria.price_chf || null, price_volume_cl: criteria.price_volume_cl ?? null, url: referenceUrl?.startsWith('https:') ? referenceUrl : null });
        const known = new Set(prices.observations.map((o) => `${o.source_url}|${o.amount_chf}`));
        const found = m.observations.filter((o) => o.comparable && !known.has(`${o.source_url}|${o.amount_chf}`));
        setResearch({
          source: 'Prix relevés chez les marchands',
          proposals: found.map((o) => ({ amount_chf: o.amount_chf, volume_cl: o.volume_cl, merchant: o.merchant, source_url: o.source_url, observed_on: o.observed_on.slice(0, 10), origin: 'engine' })),
          note: m.message ?? (found.length ? 'Acceptez ceux qui désignent bien votre bouteille.' : 'Aucun nouveau prix pour cette bouteille précise.'),
        });
      }
    } catch {
      setMessage('Recherche indisponible.');
    } finally {
      setBusy(false);
    }
  };
  const accept = (p: Research['proposals'][number]) =>
    run(async () => {
      await requestJson('POST', base, { ...p, origin: 'engine' });
      setResearch((r) => r && { ...r, proposals: r.proposals.filter((x) => x !== p) });
    }, 'Proposition acceptée.');

  return (
    <div className="price-panel" data-testid="prix-envie">
      {prices.summary && <p data-testid="prix-fourchette">{prices.summary}</p>}
      {prices.notes.map((n) => (
        <p key={n} className="muted">
          {n}
        </p>
      ))}
      {prices.observations.length > 0 && (
        <details>
        <summary>Voir les relevés et sources ({prices.observations.length})</summary>
        <ul className="price-list">
          {prices.observations.map((o) => (
            <li key={o.id}>
              {chf(o.amount_chf)}{o.volume_cl ? ` (${o.volume_cl} cl)` : ' (format inconnu)'} · {o.merchant} · relevé le {day(o.observed_on)}
              {!o.fresh && <span className="badge-incomplete">ancien</span>}
              {o.origin === 'engine' && <span className="muted"> · proposé par le moteur, accepté</span>}
              {o.source_url && (
                <>
                  {' · '}
                  <a href={o.source_url} target="_blank" rel="noopener noreferrer nofollow">
                    source
                  </a>
                </>
              )}{' '}
              <button type="button" className="btn btn-link" onClick={() => void run(() => requestJson('DELETE', `${base}/${o.id}`), 'Relevé retiré.')}>
                Supprimer<span className="sr-only"> le relevé {o.merchant}</span>
              </button>
            </li>
          ))}
        </ul>
        </details>
      )}
      <p className="muted small">{prices.caveat}</p>
      {message && <p role="status">{message}</p>}
      {form ? (
        <form
          className="wishlist-edit"
          onSubmit={(e) => {
            e.preventDefault();
            void run(async () => {
              await requestJson('POST', base, {
                amount_chf: Number(form.amount.replace(',', '.')),
                volume_cl: form.volume ? Number(form.volume) : null,
                merchant: form.merchant.trim(),
                source_url: form.url.trim() || null,
                observed_on: form.date,
              });
              setForm(null);
            }, `Prix ajouté à « ${name} ».`);
          }}
        >
          <label className="field">
            <span>Prix (CHF)</span>
            <input inputMode="decimal" required value={form.amount} onChange={(e) => setForm({ ...form, amount: e.target.value })} />
          </label>
          <label className="field">
            <span>Format (cl, facultatif)</span>
            <input inputMode="numeric" value={form.volume} onChange={(e) => setForm({ ...form, volume: e.target.value })} />
          </label>
          <label className="field">
            <span>Vendeur</span>
            <input required maxLength={120} value={form.merchant} onChange={(e) => setForm({ ...form, merchant: e.target.value })} />
          </label>
          <label className="field">
            <span>Lien (facultatif)</span>
            <input type="url" inputMode="url" maxLength={500} value={form.url} onChange={(e) => setForm({ ...form, url: e.target.value })} />
          </label>
          <label className="field">
            <span>Date du relevé</span>
            <input type="date" required max={todayInZurich()} value={form.date} onChange={(e) => setForm({ ...form, date: e.target.value })} />
          </label>
          <button type="submit" className="btn btn-primary">
            Ajouter le prix
          </button>
          <button type="button" className="btn" onClick={() => setForm(null)}>
            Annuler
          </button>
        </form>
      ) : (
        <div className="wish-price-actions">
          <button type="button" className="link-button" onClick={() => setForm({ amount: '', volume: '', merchant: '', url: '', date: todayInZurich() })}>
            Ajouter un prix relevé
          </button>
          <button type="button" className="link-button" disabled={busy} onClick={() => void search()}>
            {busy ? 'Recherche…' : 'Chercher des prix'}
          </button>
        </div>
      )}
      {research && (
        <div data-testid="prix-recherche">
          <p className="muted">
            {research.source}. {research.note}
          </p>
          {research.proposals.length > 0 && (
            <ul>
              {research.proposals.map((p) => (
                <li key={`${p.merchant}-${p.observed_on}-${p.amount_chf}`}>
                  {chf(p.amount_chf)} · {p.merchant} · {day(p.observed_on)}{' '}
                  <button
                    type="button"
                    className="btn"
                    onClick={() => void accept(p)}
                  >
                    Accepter
                  </button>
                </li>
              ))}
            </ul>
          )}
          {research.payload && <details>
            <summary>Données qui seraient transmises au moteur</summary>
            <pre>{JSON.stringify(research.payload, null, 2)}</pre>
          </details>}
        </div>
      )}
    </div>
  );
}
