import { useEffect, useState, type ReactNode } from 'react';
import { perceptionText, type Perceptions } from '../../shared/AromaScales';
import { requestJson } from '../../shared/http';
import { explain } from '../collection/api';
import { CardThumb, Choices, count, Filters as FilterBox, matches, Pick } from '../ListTools';

interface Ref {
  id: string | null;
  name: string;
  category: string | null;
  thumb: string | null;
}
interface Who {
  id: string;
  email: string;
  firstName: string | null;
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
  perceptions: Perceptions;
  /** Notée pendant une dégustation organisée ; laquelle n'est pas dit. */
  organised: boolean;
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
  /** Types de spiritueux assez documentés. */
  byType: { key: string; label: string; axes: ProfileAxis[]; basis: Profile['basis'] }[];
}
interface Reviews {
  enabled: boolean;
  tastings: Tasting[];
  /** Avis envoyés sans compte : aucun invité n'y est associé. */
  anonymous: Omit<Tasting, 'guest' | 'organised'>[];
  truncated: boolean;
  favorites: Favorite[];
  profiles: Profile[];
  axes: { key: string; label: string }[];
  filters: { guests: Who[]; bottles: { id: string; name: string }[] };
}
interface Filters {
  invite: string;
  bouteille: string;
  du: string;
  au: string;
}

const who = (g: Who) => (g.firstName ? `${g.firstName} (${g.email})` : g.email);
/** Prénom seul, sauf homonymes : l'adresse les distingue alors. */
const shortNames = (guests: Who[]) => {
  const seen = new Map<string, number>();
  for (const g of guests) if (g.firstName) seen.set(g.firstName, (seen.get(g.firstName) ?? 0) + 1);
  return (g: Who) => (g.firstName ? (seen.get(g.firstName)! > 1 ? who(g) : g.firstName) : g.email);
};
type Tab = 'tastings' | 'anonymous' | 'favorites' | 'profiles';
type By = 'date' | 'bouteille' | 'invite';
const LEVELS = ['', 'très faible', 'faible', 'moyen', 'marqué', 'très marqué'];
const fmt = (iso: string | null) => (iso ? new Date(`${iso}T12:00:00`).toLocaleDateString('fr-CH') : '—');

/**
 * Avis des invités (lot 3e, CDC §5 ; décision 0090) : lecture seule de ce que les invités ont explicitement enregistré dans
 * Mon carnet, et des seuls profils gustatifs qu'ils partagent. Un onglet à la fois ; les avis anonymes restent à part, sans nom.
 */
export function GuestReviewsPage() {
  const [filters, setFilters] = useState<Filters>(() => {
    const asked = new URLSearchParams(window.location.search);
    return { invite: asked.get('invite') ?? '', bouteille: asked.get('bouteille') ?? '', du: '', au: '' };
  });
  const [tab, setTab] = useState<Tab>('tastings');
  const [by, setBy] = useState<By>('date');
  const [search, setSearch] = useState('');
  const [category, setCategory] = useState('');
  const [removing, setRemoving] = useState(false);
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

  const name = shortNames(filters0?.guests ?? []);
  const kept = <T extends { bottle: Ref; guest?: Who }>(list: T[]) =>
    list.filter((x) => (category === '' || x.bottle.category === category) && matches(`${x.bottle.name} ${x.guest ? who(x.guest) : ''}`, search));
  const tastings = kept(r?.tastings ?? []);
  const anonymous = kept(r?.anonymous ?? []);
  const favorites = kept(r?.favorites ?? []);
  // Un profil est global : ni catégorie ni bouteille ne s'y appliquent, seulement le nom cherché.
  const profiles = (r?.profiles ?? []).filter((p) => matches(who(p.guest), search));
  const categories = [...new Set([...(r?.tastings ?? []), ...(r?.anonymous ?? []), ...(r?.favorites ?? [])].map((x) => x.bottle.category))]
    .filter((c): c is string => c !== null)
    .sort((a, b) => a.localeCompare(b, 'fr'));
  const groups = new Map<string, { title: string; items: Tasting[] }>();
  for (const t of tastings) {
    const [key, title] = by === 'date' ? [t.tastedOn, fmt(t.tastedOn)] : by === 'bouteille' ? [t.bottle.id ?? `retirée:${t.bottle.name}`, t.bottle.name] : [t.guest.id, name(t.guest)];
    groups.set(key, { title, items: [...(groups.get(key)?.items ?? []), t] });
  }
  const none = (what: string) => <p className="muted">{what}</p>;
  const bottle = (b: Ref, below: ReactNode) => (
    <div className="list-card-head">
      <CardThumb src={b.thumb} />
      <div className="grow">
        {b.id ? <a href={`/gestion/collection?fiche=${b.id}`}>{b.name}</a> : <strong>{b.name}</strong>}
        {b.category && <span className="muted small">{b.category}</span>}
        {below}
      </div>
    </div>
  );
  const opinion = (x: { rating: number | null; ratingLabel: string | null; comment: string | null; perceptions: Perceptions }) => {
    const text = Object.keys(x.perceptions).length > 0 ? perceptionText(x.perceptions, r?.axes ?? []) : '';
    return (
      <>
        <p>
          <span className={`opinion opinion-${x.rating ?? 'none'}`}>{x.ratingLabel ?? (x.comment || text ? 'Avis sans note' : 'Sans avis')}</span>
          {x.rating !== null && <span className="muted small"> {x.rating} / 5</span>}
        </p>
        {text && <p className="muted small">Perçu : {text}</p>}
        {x.comment && <p>{x.comment}</p>}
      </>
    );
  };

  return (
    <section className="reviews-admin">
      <h1 className="card-title">Avis des <span>invités</span></h1>
      <details className="help-fold">
        <summary>
          <span aria-hidden="true">ⓘ&nbsp;</span>Confidentialité de ces avis
        </summary>
        <p>
          Ce que les invités ont choisi d’enregistrer dans Mon carnet, et les profils gustatifs qu’ils ont activés. Lecture seule, sauf le retrait d’un avis anonyme abusif ; ces avis ne sont jamais montrés
          aux autres invités.
        </p>
        <p>Les avis anonymes sont envoyés volontairement par des invités sans compte : leur auteur n’est pas connu. Le nom d’une dégustation organisée n’est jamais montré avec celui d’un invité.</p>
      </details>
      {data && !data.reviews.enabled && <p className="notice">Mon carnet est actuellement masqué pour les invités (réglage GUEST_NOTEBOOK).</p>}
      <Choices
        label="Rubrique"
        value={tab}
        options={[
          { key: 'tastings', label: 'Évaluations', count: r ? tastings.length : undefined },
          { key: 'anonymous', label: 'Avis anonymes', count: r ? anonymous.length : undefined },
          { key: 'favorites', label: 'Favoris', count: r ? favorites.length : undefined },
          { key: 'profiles', label: 'Profils gustatifs', count: r ? profiles.length : undefined },
        ]}
        onChange={setTab}
      />
      <label className="field">
        <span>{tab === 'profiles' ? 'Rechercher un invité' : tab === 'anonymous' ? 'Rechercher une bouteille' : 'Rechercher un invité ou une bouteille'}</span>
        <input type="search" value={search} onChange={(e) => setSearch(e.target.value)} autoComplete="off" />
      </label>
      <FilterBox
        active={[...Object.values(filters), category].filter(Boolean).length}
        onReset={() => {
          setFilters({ invite: '', bouteille: '', du: '', au: '' });
          setCategory('');
        }}
      >
        <Pick label="Invité" all="Tous" value={filters.invite} options={(filters0?.guests ?? []).map((g) => [g.id, who(g)])} onChange={(v) => set('invite', v)} />
        <Pick label="Bouteille" all="Toutes" value={filters.bouteille} options={(filters0?.bottles ?? []).map((b) => [b.id, b.name])} onChange={(v) => set('bouteille', v)} />
        <Pick label="Catégorie" all="Toutes" value={category} options={categories.map((c) => [c, c])} onChange={setCategory} />
        <label className="field">
          <span>Du</span>
          <input type="date" value={filters.du} onChange={(e) => set('du', e.target.value)} />
        </label>
        <label className="field">
          <span>Au</span>
          <input type="date" value={filters.au} onChange={(e) => set('au', e.target.value)} />
        </label>
      </FilterBox>
      {error && (
        <p className="error" role="alert">
          {error}
        </p>
      )}
      {r === null ? (
        !error && <p>Chargement…</p>
      ) : tab === 'tastings' ? (
        <>
          <Choices
            label="Regrouper"
            value={by}
            options={[
              { key: 'date', label: 'Par date' },
              { key: 'bouteille', label: 'Par bouteille' },
              { key: 'invite', label: 'Par invité' },
            ]}
            onChange={setBy}
          />
          {r.truncated && <p className="muted">Seules les plus récentes sont affichées : précisez les filtres.</p>}
          {tastings.length === 0 && none('Aucune évaluation pour ces filtres.')}
          <div className="card-groups">
            {[...groups].map(([key, g]) => (
              <section key={key} aria-label={g.title}>
                <h2>
                  {g.title} {by !== 'date' && <span className="muted small">{count(g.items.length, 'dégustation')}</span>}
                </h2>
                <ul className="card-list">
                  {g.items.map((t) => (
                    <li key={t.id} className="list-card" data-testid="review-tasting">
                      {bottle(
                        t.bottle,
                        <span className="small">
                          {name(t.guest)} · {fmt(t.tastedOn)}
                        </span>,
                      )}
                      {opinion(t)}
                      <p className="muted small">{t.organised ? 'Dégustation organisée' : 'Dégustation individuelle'}</p>
                    </li>
                  ))}
                </ul>
              </section>
            ))}
          </div>
        </>
      ) : tab === 'anonymous' ? (
        <>
          {anonymous.length === 0 && none(filters.invite ? 'Un avis anonyme n’est rattaché à aucun invité : retirez ce filtre pour les voir.' : 'Aucun avis anonyme pour ces filtres.')}
          <ul className="card-list">
            {anonymous.map((a) => (
              <li key={a.id} className="list-card" data-testid="review-anonymous">
                {bottle(
                  a.bottle,
                  <span className="small">
                    <span className="badge">Anonyme</span> {fmt(a.tastedOn)}
                  </span>,
                )}
                {opinion(a)}
                <button
                  type="button"
                  className="link-button"
                  disabled={removing}
                  onClick={() => {
                    if (!window.confirm(`Retirer cet avis anonyme sur ${a.bottle.name} ? Cette suppression est définitive.`)) return;
                    setRemoving(true);
                    requestJson('DELETE', `/gestion/api/avis/anonymes/${a.id}`)
                      .then(() => setRefresh((n) => n + 1))
                      .catch((e) => setError(explain(e)))
                      .finally(() => setRemoving(false));
                  }}
                >
                  Retirer cet avis
                </button>
              </li>
            ))}
          </ul>
        </>
      ) : tab === 'favorites' ? (
        <>
          {favorites.length === 0 && none('Aucun favori pour ces filtres.')}
          <ul className="card-list">
            {favorites.map((f) => (
              <li key={f.id} className="list-card" data-testid="review-favorite">
                {bottle(
                  f.bottle,
                  <span className="small">
                    {name(f.guest)} · depuis le {fmt(f.since)}
                  </span>,
                )}
              </li>
            ))}
          </ul>
        </>
      ) : (
        <>
          {(filters.bouteille || filters.du || filters.au) && none('Un profil est global et non daté : seuls les invités concernés par la bouteille ou la période choisie figurent ici.')}
          {profiles.length === 0 && none('Aucun profil partagé pour ces filtres.')}
          <ul className="card-list">
            {profiles.map((p) => (
              <ProfileCard key={p.guest.id} profile={p} name={name(p.guest)} />
            ))}
          </ul>
        </>
      )}
    </section>
  );
}

/** Profil partagé : intensités retenues, pour tous les spiritueux ou un seul type assez documenté. */
function ProfileCard({ profile: p, name }: { profile: Profile; name: string }) {
  const [type, setType] = useState('');
  const own = p.byType.find((t) => t.key === type) ?? p;
  const axes = own.axes.filter((a) => a.effective !== null);
  return (
    <li className="list-card" data-testid="review-profile">
      <p>
        <strong>{name}</strong>
        <span className="muted small guest-mail">
          {count(own.basis.liked, 'appréciée')}, {count(own.basis.disliked, 'moins appréciée', 'moins appréciées')}
          {own === p && ` · confiance ${p.confidence}`}
        </span>
      </p>
      {p.byType.length > 0 && <Pick label="Type de spiritueux" all="Tous" value={type} options={p.byType.map((t) => [t.key, t.label])} onChange={setType} />}
      {axes.length === 0 ? (
        <p className="muted">Pas assez d’avis pour en tirer une préférence.</p>
      ) : (
        <ul className="axis-bars">
          {axes.map((a) => (
            <li key={a.key}>
              <span>{a.label}</span>
              <progress max={5} value={a.effective!} aria-hidden="true" />
              <span className="muted small">
                {LEVELS[a.effective!]}
                {a.correction !== null && ' (corrigé par l’invité)'}
              </span>
            </li>
          ))}
        </ul>
      )}
      {type === '' && p.families.liked.length > 0 && <p className="muted small">Arômes appréciés : {p.families.liked.map((f) => f.label).join(', ')}</p>}
    </li>
  );
}
