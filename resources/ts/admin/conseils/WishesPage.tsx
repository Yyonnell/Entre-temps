import { useEffect, useState } from 'react';
import { requestJson } from '../../shared/http';
import { navigate, usePath } from '../router';
import { WISHES } from './wish';
import { WishForm } from './WishForm';
import { Wishlist } from './Wishlist';

/** Mon sommelier › Ma liste d'envies : la liste, l'ajout et le détail, chacun à son adresse (décision 0098). */
export function WishesPage() {
  const view = usePath().slice(WISHES.length + 1);
  const [categories, setCategories] = useState<{ slug: string; name: string }[] | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [message, setMessage] = useState<string | null>(null);
  useEffect(() => {
    requestJson<{ categories: { slug: string; name: string }[] }>('GET', '/gestion/api/conseils/profil')
      .then((s) => setCategories(s.categories))
      .catch(() => setError('Liste indisponible.'));
  }, []);
  useEffect(() => void window.scrollTo({ top: 0 }), [view]);
  const adding = view === 'ajouter';
  return (
    <section className="plus advice" aria-labelledby={view && !adding ? undefined : 'envies-titre'} aria-label={view && !adding ? 'Détail de l’envie' : undefined}>
      {adding ? (
        <h1 id="envies-titre" className="card-title">Ajouter une <span>envie</span></h1>
      ) : (
        !view && <h1 id="envies-titre" className="card-title">Ma liste d’<span>envies</span></h1>
      )}
      {!categories ? (
        error ? <p role="alert">{error}</p> : <p>Chargement…</p>
      ) : adding ? (
        <WishForm
          categories={categories}
          onAdded={(id, text) => {
            setMessage(text);
            navigate(id ? `${WISHES}/${id}` : WISHES);
          }}
        />
      ) : (
        <Wishlist categories={categories} view={view || null} message={message} setMessage={setMessage} />
      )}
    </section>
  );
}
