import { useEffect, useState } from 'react';
import { requestJson } from '../../shared/http';
import { navigate } from '../router';
import { Wishlist } from './Wishlist';

/** Mon sommelier › Ma liste d'envies (mandat du 27.12) : la liste existante, sur son propre écran. */
export function WishesPage() {
  const [categories, setCategories] = useState<{ slug: string; name: string }[] | null>(null);
  const [error, setError] = useState<string | null>(null);
  useEffect(() => {
    requestJson<{ categories: { slug: string; name: string }[] }>('GET', '/gestion/api/conseils/profil')
      .then((s) => setCategories(s.categories))
      .catch(() => setError('Liste indisponible.'));
  }, []);
  return (
    <section className="plus advice" aria-labelledby="envies-titre">
      <h1 id="envies-titre" className="card-title">Ma liste d’<span>envies</span></h1>
      <p className="muted">
        Une envie s’ajoute ici, ou depuis{' '}
        <a href="/gestion/sommelier/conseils" onClick={(e) => (e.preventDefault(), navigate('/gestion/sommelier/conseils'))}>
          Conseils d’achat
        </a>{' '}
        après une analyse ; son analyse datée reste consultable et peut être refaite avec votre profil du moment.
      </p>
      {categories ? <Wishlist version={0} categories={categories} /> : error ? <p role="alert">{error}</p> : <p>Chargement…</p>}
    </section>
  );
}
