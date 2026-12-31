import { useState } from 'react';
import { HttpError, httpMessage, requestJson } from '../../shared/http';
import { number } from './offerForm';

const EMPTY = { name: '', category: '', price: '', link: '', note: '' };

/** Ajout direct d'une envie (décision 0087) : le nom suffit. Sans IA ni fiche de collection ; un doublon est dit avant. */
export function WishForm({ categories, onAdded, onClose }: { categories: { slug: string; name: string }[]; onAdded: (name: string) => void; onClose: () => void }) {
  const [f, setF] = useState(EMPTY);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [duplicate, setDuplicate] = useState<string | null>(null);
  const set = (patch: Partial<typeof EMPTY>) => {
    setF({ ...f, ...patch });
    setDuplicate(null);
  };
  const save = async (check: boolean) => {
    const price = number(f.price);
    if (price !== null && !(price >= 0)) {
      setError('Prix illisible : indiquez un montant en francs, par exemple 80.');
      return;
    }
    setBusy(true);
    setError(null);
    try {
      await requestJson('POST', '/gestion/api/conseils/envies', {
        name: f.name.trim(), category: f.category || null, price_chf: price, reference_url: f.link.trim() || null, note: f.note.trim() || null, verifier: check,
      });
      onAdded(f.name.trim());
    } catch (e) {
      if (e instanceof HttpError && e.status === 409) setDuplicate(String(e.body.message));
      else setError(httpMessage(e, 'Ajout impossible. Réessayez.'));
    } finally {
      setBusy(false);
    }
  };
  return (
    <form
      className="wishlist-edit offer-card"
      aria-label="Ajouter une bouteille"
      onSubmit={(e) => {
        e.preventDefault();
        void save(true);
      }}
    >
      <label className="field">
        <span>Nom de la bouteille</span>
        <input value={f.name} required maxLength={200} autoComplete="off" autoFocus onChange={(e) => set({ name: e.target.value })} />
      </label>
      <div className="idea-criteria">
        <label className="field">
          <span>Type (facultatif)</span>
          <select value={f.category} onChange={(e) => set({ category: e.target.value })}>
            <option value="">Non précisé</option>
            {categories.map((c) => (
              <option key={c.slug} value={c.slug}>
                {c.name}
              </option>
            ))}
          </select>
        </label>
        <label className="field">
          <span>Prix vu (CHF, facultatif)</span>
          <input inputMode="decimal" value={f.price} onChange={(e) => set({ price: e.target.value })} />
        </label>
      </div>
      <label className="field">
        <span>Lien du marchand (facultatif)</span>
        <input type="url" inputMode="url" placeholder="https://" maxLength={500} value={f.link} onChange={(e) => set({ link: e.target.value })} />
      </label>
      <label className="field">
        <span>Commentaire (facultatif)</span>
        <input maxLength={2000} value={f.note} onChange={(e) => set({ note: e.target.value })} />
      </label>
      {error && <p role="alert">{error}</p>}
      {duplicate && (
        <p className="notice" role="alert">
          {duplicate}{' '}
          <button type="button" className="btn-link" disabled={busy} onClick={() => void save(false)}>
            Ajouter quand même
          </button>
        </p>
      )}
      <div className="wishlist-actions">
        <button type="submit" className="btn btn-primary" disabled={busy}>
          Ajouter à la liste
        </button>
        <button type="button" className="btn" onClick={onClose}>
          Annuler
        </button>
      </div>
    </form>
  );
}
