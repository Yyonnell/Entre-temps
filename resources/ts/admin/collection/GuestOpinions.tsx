import { useEffect, useState } from 'react';
import { perceptionText, type Perceptions } from '../../shared/AromaScales';
import { requestJson } from '../../shared/http';

interface Opinion {
  id: string;
  guest?: { email: string; firstName: string | null };
  tastedOn: string;
  rating: number | null;
  ratingLabel: string | null;
  comment: string | null;
  flavors: string[];
  perceptions: Perceptions;
}
interface Reviews {
  tastings: Opinion[];
  anonymous: Opinion[];
  favorites: unknown[];
  axes: { key: string; label: string }[];
}

const day = (iso: string) => new Date(`${iso}T12:00:00`).toLocaleDateString('fr-CH');
const FIRST = 3;

/**
 * Avis des invités sur une bouteille, tels que la page « Avis des invités » les montre déjà aux hôtes : seulement ce qui leur est
 * visible. Les appréciations sont comptées dans leurs mots, jamais converties en note sur 100 ; un avis sans compte reste sans nom.
 */
export function GuestOpinions({ id, families }: { id: string; families: { key: string; label: string }[] }) {
  const [loaded, setLoaded] = useState<{ id: string; reviews: Reviews | null } | null>(null);
  useEffect(() => {
    let alive = true;
    requestJson<Reviews>('GET', `/gestion/api/avis?bouteille=${id}`)
      .then((reviews) => alive && setLoaded({ id, reviews }))
      .catch(() => alive && setLoaded({ id, reviews: null }));
    return () => {
      alive = false;
    };
  }, [id]);
  if (loaded?.id !== id) return null;
  const r = loaded.reviews;
  const all = r ? [...r.tastings, ...r.anonymous].sort((a, b) => b.tastedOn.localeCompare(a.tastedOn)) : [];
  const counts = new Map<string, { rating: number; n: number }>();
  for (const o of all) if (o.rating !== null && o.ratingLabel) counts.set(o.ratingLabel, { rating: o.rating, n: (counts.get(o.ratingLabel)?.n ?? 0) + 1 });
  const unrated = all.filter((o) => o.rating === null).length;
  const item = (o: Opinion) => (
    <li key={o.id}>
      <strong>{o.ratingLabel ?? 'Sans appréciation'}</strong> · {o.guest ? (o.guest.firstName ?? o.guest.email) : 'sans nom'} · {day(o.tastedOn)}
      {o.comment && <p>« {o.comment} »</p>}
      {o.flavors.length > 0 && <p className="small">Arômes : {o.flavors.map((k) => families.find((f) => f.key === k)?.label ?? k).join(', ')}</p>}
      {r && perceptionText(o.perceptions, r.axes) && <p className="small">Perçu : {perceptionText(o.perceptions, r.axes)}</p>}
    </li>
  );
  return (
    <section className="fiche-section" aria-labelledby="avis-invites" data-testid="fiche-avis-invites">
      <h3 id="avis-invites">Avis des invités</h3>
      {!r ? (
        <p className="muted">Avis momentanément indisponibles.</p>
      ) : all.length === 0 && r.favorites.length === 0 ? (
        <p className="muted">Aucun avis pour l’instant.</p>
      ) : (
        <>
          <div className="opinion-sum" data-testid="avis-invites-synthese">
            <p className="opinion-figures">
              <span>
                <strong>{all.length}</strong> {all.length > 1 ? 'dégustations' : 'dégustation'}
              </span>
              <span>
                <strong>{r.favorites.length}</strong> {r.favorites.length > 1 ? 'favoris' : 'favori'}
              </span>
            </p>
            <dl className="technical technical-rows">
              {[...[...counts].sort((a, b) => b[1].rating - a[1].rating).map(([label, { n }]) => [label, n] as const), ...(unrated > 0 ? [['Sans appréciation', unrated] as const] : [])].map(([label, n]) => (
                <div key={label}>
                  <dt>{label}</dt>
                  <dd>{n}</dd>
                </div>
              ))}
            </dl>
          </div>
          <ul className="plain-list rating-cards">{all.slice(0, FIRST).map(item)}</ul>
          {all.length > FIRST && (
            <details className="notebook-older">
              <summary>Avis plus anciens ({all.length - FIRST})</summary>
              <ul className="plain-list rating-cards">{all.slice(FIRST).map(item)}</ul>
            </details>
          )}
        </>
      )}
    </section>
  );
}
