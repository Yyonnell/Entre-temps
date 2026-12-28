import { useEffect, useState } from 'react';
import { requestJson } from '../../shared/http';
import { explain } from '../collection/api';

interface Ref {
  id: string | null;
  name: string;
}
interface Who {
  id: string;
  email: string;
}
interface Tasting {
  id: string;
  guest: Who;
  bottle: Ref;
  tastedOn: string;
  rating: number | null;
  ratingLabel: string | null;
  comment: string | null;
  flavors: string[];
}
interface Favorite {
  id: string;
  guest: Who;
  bottle: Ref;
  since: string | null;
}
interface ProfileAxis {
  key: string;
  label: string;
  effective: number | null;
  correction: number | 'ignore' | null;
  confidence: string;
}
interface Profile {
  guest: Who;
  basis: { liked: number; disliked: number; unrated: number };
  axes: ProfileAxis[];
  families: { liked: { key: string; label: string; count: number }[] };
  confidence: string;
}
interface Reviews {
  enabled: boolean;
  tastings: Tasting[];
  truncated: boolean;
  favorites: Favorite[];
  profiles: Profile[];
  filters: { guests: Who[]; bottles: { id: string; name: string }[] };
}
interface Filters {
  invite: string;
  bouteille: string;
  du: string;
  au: string;
}

const LEVELS = ['', 'très faible', 'faible', 'moyen', 'marqué', 'très marqué'];
const fmt = (iso: string | null) => (iso ? new Date(`${iso}T12:00:00`).toLocaleDateString('fr-CH') : '—');

/**
 * Plus › Avis invités (lot 3e, CDC §5) : lecture seule de ce que les invités ont explicitement enregistré
 * dans Mon carnet, et des seuls profils gustatifs qu'ils ont activés. Rien n'est modifiable ici.
 */
export function GuestReviewsPage() {
  const [filters, setFilters] = useState<Filters>(() => ({ invite: '', bouteille: new URLSearchParams(window.location.search).get('bouteille') ?? '', du: '', au: '' }));
  const [data, setData] = useState<{ key: string; reviews: Reviews } | null>(null);
  const [error, setError] = useState<string | null>(null);
  const query = new URLSearchParams(Object.entries(filters).filter(([, v]) => v !== '')).toString();

  // Relu à chaque filtre et au retour au premier plan : un profil désactivé ou un invité effacé disparaît.
  const [refresh, setRefresh] = useState(0);
  useEffect(() => {
    const onVisible = () => document.visibilityState === 'visible' && setRefresh((n) => n + 1);
    document.addEventListener('visibilitychange', onVisible);
    return () => document.removeEventListener('visibilitychange', onVisible);
  }, []);
  useEffect(() => {
    let alive = true;
    requestJson<Reviews>('GET', `/gestion/api/avis${query ? `?${query}` : ''}`)
      .then((reviews) => {
        if (alive) {
          setData({ key: query, reviews });
          setError(null);
        }
      })
      .catch((e) => alive && setError(explain(e)));
    return () => {
      alive = false;
    };
  }, [query, refresh]);

  // Jamais de résultats d'un ancien filtre sous le nouveau.
  const r = data && data.key === query ? data.reviews : null;
  const filters0 = data?.reviews.filters ?? null;
  const set = (k: keyof Filters, v: string) => setFilters((f) => ({ ...f, [k]: v }));

  return (
    <section className="reviews-admin">
      <h1>Avis des invités</h1>
      <p className="muted">
        Ce que les invités ont choisi d’enregistrer dans Mon carnet, et les profils gustatifs qu’ils ont activés. Lecture seule ; ces avis ne sont jamais
        montrés aux autres invités.
        {data && !data.reviews.enabled ? ' Mon carnet est actuellement masqué pour les invités (réglage GUEST_NOTEBOOK).' : ''}
      </p>
      <form className="reviews-filters" onSubmit={(e) => e.preventDefault()} aria-label="Filtres">
        <label className="field">
          <span>Invité</span>
          <select value={filters.invite} onChange={(e) => set('invite', e.target.value)}>
            <option value="">Tous</option>
            {filters0?.guests.map((g) => (
              <option key={g.id} value={g.id}>
                {g.email}
              </option>
            ))}
          </select>
        </label>
        <label className="field">
          <span>Bouteille</span>
          <select value={filters.bouteille} onChange={(e) => set('bouteille', e.target.value)}>
            <option value="">Toutes</option>
            {filters0?.bottles.map((b) => (
              <option key={b.id} value={b.id}>
                {b.name}
              </option>
            ))}
          </select>
        </label>
        <label className="field">
          <span>Du</span>
          <input type="date" value={filters.du} onChange={(e) => set('du', e.target.value)} />
        </label>
        <label className="field">
          <span>Au</span>
          <input type="date" value={filters.au} onChange={(e) => set('au', e.target.value)} />
        </label>
      </form>
      {error && <p role="alert">{error}</p>}
      {r === null ? (
        <p>Chargement…</p>
      ) : (
        <>
          <h2>Dégustations ({r.tastings.length})</h2>
          {r.truncated && <p className="muted">Seules les plus récentes sont affichées : précisez les filtres.</p>}
          {r.tastings.length === 0 ? (
            <p className="muted">Aucune dégustation pour ces filtres.</p>
          ) : (
            <ul className="reviews-list">
              {r.tastings.map((t) => (
                <li key={t.id} data-testid="review-tasting">
                  <strong>{t.bottle.name}</strong>
                  <span className="muted">
                    {fmt(t.tastedOn)} · {t.guest.email} · {t.ratingLabel ?? 'Sans avis'}
                  </span>
                  {t.comment && <p>{t.comment}</p>}
                </li>
              ))}
            </ul>
          )}
          <h2>Favoris ({r.favorites.length})</h2>
          {r.favorites.length === 0 ? (
            <p className="muted">Aucun favori pour ces filtres.</p>
          ) : (
            <ul className="reviews-list">
              {r.favorites.map((f) => (
                <li key={f.id} data-testid="review-favorite">
                  <strong>{f.bottle.name}</strong>
                  <span className="muted">
                    {f.guest.email} · depuis le {fmt(f.since)}
                  </span>
                </li>
              ))}
            </ul>
          )}
          <h2>Profils gustatifs activés ({r.profiles.length})</h2>
          <p className="muted">
            Un profil est global et non daté
            {filters.bouteille || filters.du || filters.au ? ' : seuls les invités concernés par la bouteille ou la période choisie figurent ici.' : '.'}
          </p>
          {r.profiles.length === 0 ? (
            <p className="muted">Aucun invité n’a activé son profil{filters.invite ? ' (pour ce filtre)' : ''}.</p>
          ) : (
            <ul className="reviews-list">
              {r.profiles.map((p) => (
                <li key={p.guest.id} data-testid="review-profile">
                  <strong>{p.guest.email}</strong>
                  <span className="muted">
                    {p.basis.liked} appréciée(s), {p.basis.disliked} moins appréciée(s) · confiance {p.confidence}
                  </span>
                  <p>
                    {p.axes
                      .filter((a) => a.effective !== null)
                      .map((a) => `${a.label} ${LEVELS[a.effective ?? 0]}${a.correction !== null ? ' (corrigé par l’invité)' : ''}`)
                      .join(' · ') || 'Aucune caractéristique retenue.'}
                  </p>
                  {p.families.liked.length > 0 && <p className="muted">Arômes appréciés : {p.families.liked.map((f) => f.label).join(', ')}</p>}
                </li>
              ))}
            </ul>
          )}
        </>
      )}
    </section>
  );
}
