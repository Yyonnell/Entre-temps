import { useEffect, useMemo, useState, type MouseEvent, type ReactNode } from 'react';
import { normalize } from '../../guest/search';
import { api, type HistoryRating, type Row } from '../collection/api';
import { recentIds } from '../recent';
import { navigate } from '../router';

/**
 * Accueil de la gestion en tuiles (mandat du 27.12, lot 7b) : les usages courants d'abord, les fonctions
 * techniques regroupées plus discrètement. Chaque tuile mène à un écran existant : aucun accès n'est supprimé.
 */
export type IconName =
  | 'home' | 'more'
  | 'bottle' | 'plus' | 'check' | 'chart' | 'glass' | 'event' | 'guests' | 'reviews' | 'qr' | 'idea'
  | 'import' | 'backup' | 'ai' | 'settings' | 'lock';

const PATHS: Record<IconName, ReactNode> = {
  home: <path d="M3 11l9-7 9 7M5 10v10h5v-6h4v6h5V10" />,
  more: <path d="M5 12h.01M12 12h.01M19 12h.01" />,
  bottle: <path d="M10 2h4v4l1.5 2.5A3 3 0 0 1 16 10v10a2 2 0 0 1-2 2h-4a2 2 0 0 1-2-2V10a3 3 0 0 1 .5-1.5L10 6zM8 13h8" />,
  plus: <path d="M12 4v16M4 12h16" />,
  check: <path d="M12 3l7 3v5c0 5-3 8-7 10-4-2-7-5-7-10V6zM8.5 12l2.5 2.5 4.5-5" />,
  chart: <path d="M4 20V10M10 20V4M16 20v-7M22 20H2" />,
  glass: <path d="M7 3h10l-1 8a4 4 0 0 1-8 0zM12 15v5M8 21h8" />,
  event: <path d="M4 6h16v14H4zM4 10h16M8 3v5M16 3v5M8 14h3" />,
  guests: <path d="M9 11a3.5 3.5 0 1 0 0-7 3.5 3.5 0 0 0 0 7zM2 20c0-3.5 3-6 7-6s7 2.5 7 6M16 4a3.5 3.5 0 0 1 0 7M18 14c2.4.6 4 2.9 4 6" />,
  reviews: <path d="M4 4h16v12H9l-5 4zM8 9h8M8 12h5" />,
  qr: <path d="M3 3h7v7H3zM14 3h7v7h-7zM3 14h7v7H3zM14 14h3v3h-3zM20 14v3M14 20h7M6 6h1M17 6h1M6 17h1" />,
  idea: <path d="M9 18h6M10 21h4M12 3a6 6 0 0 0-3.5 10.9c.6.5 1 1.2 1 2V16h5v-.1c0-.8.4-1.5 1-2A6 6 0 0 0 12 3z" />,
  import: <path d="M12 3v12M7 10l5 5 5-5M4 21h16" />,
  backup: <path d="M5 3h11l3 3v15H5zM8 3v6h7V3M8 21v-7h8v7" />,
  ai: <path d="M12 3l1.8 5.2L19 10l-5.2 1.8L12 17l-1.8-5.2L5 10l5.2-1.8zM19 17l.8 2.2L22 20l-2.2.8L19 23l-.8-2.2L16 20l2.2-.8z" />,
  settings: <path d="M4 6h10M18 6h2M4 12h4M12 12h8M4 18h12M20 18h0M16 4v4M10 10v4M18 16v4" />,
  lock: <path d="M6 11h12v10H6zM8 11V7a4 4 0 0 1 8 0v4M12 15v2" />,
};

export function Icon({ name, className = 'tile-icon' }: { name: IconName; className?: string }) {
  return (
    <svg className={className} viewBox="0 0 24 24" aria-hidden="true" focusable="false">
      {PATHS[name]}
    </svg>
  );
}

interface Tile {
  label: string;
  hint: string;
  to: string;
  icon: IconName;
}

const GROUPS: { title: string; tiles: Tile[] }[] = [
  {
    title: 'Ma collection',
    tiles: [
      { label: 'Collection', hint: 'Bouteilles, fiches, recherche', to: '/gestion/collection', icon: 'bottle' },
      { label: 'Ajouter', hint: 'Nouvelle bouteille', to: '/gestion/collection?ajouter=1', icon: 'plus' },
      { label: 'Contrôle qualité', hint: 'Fiches à compléter', to: '/gestion/qualite', icon: 'check' },
      { label: 'Statistiques', hint: 'Vue d’ensemble', to: '/gestion/statistiques', icon: 'chart' },
    ],
  },
  {
    title: 'Dégustations',
    tiles: [
      { label: 'Mes dégustations', hint: 'Évaluer, historique', to: '/gestion/mes-degustations', icon: 'glass' },
      { label: 'Dégustations organisées', hint: 'Soirées, aveugle, résultats', to: '/gestion/degustations', icon: 'event' },
      { label: 'Avis des invités', hint: 'Par invité, favoris, profils', to: '/gestion/avis', icon: 'reviews' },
    ],
  },
  {
    title: 'Partager et conseiller',
    tiles: [
      { label: 'Carte invités', hint: 'Lien et QR d’accès', to: '/gestion/acces', icon: 'qr' },
      { label: 'Conseils et idées d’achat', hint: 'Mon sommelier', to: '/gestion/sommelier', icon: 'idea' },
    ],
  },
];

const TECHNICAL: Tile[] = [
  { label: 'Imports', hint: '', to: '/gestion/imports', icon: 'import' },
  { label: 'Sauvegardes', hint: '', to: '/gestion/sauvegarde', icon: 'backup' },
  { label: 'IA', hint: '', to: '/gestion/ia', icon: 'ai' },
  { label: 'Comptes invités', hint: '', to: '/gestion/invites', icon: 'guests' },
  { label: 'Paramètres', hint: '', to: '/gestion/parametres', icon: 'settings' },
  { label: 'Sécurité', hint: '', to: '/gestion/securite', icon: 'lock' },
];

const fiche = (id: string) => `/gestion/collection?fiche=${id}`;
const day = (iso: string | null) => (iso ? new Date(`${iso}T12:00:00`).toLocaleDateString('fr-CH') : '');

/**
 * Lot 8a : recherche rapide, dernières fiches consultées et dernières dégustations personnelles, au-dessus des
 * tuiles. Tout est relu par l'API authentifiée ; seuls des identifiants de fiches sont gardés dans le navigateur.
 */
function QuickAccess({ go }: { go: (to: string) => (e: MouseEvent) => void }) {
  const [bottles, setBottles] = useState<Row[] | null>(null);
  const [tastings, setTastings] = useState<HistoryRating[]>([]);
  const [query, setQuery] = useState('');
  const [recent] = useState(recentIds);

  useEffect(() => {
    let alive = true;
    Promise.all([api.list('available'), api.list('finished')])
      .then(([a, f]) => alive && setBottles([...a.bottles, ...f.bottles]))
      .catch(() => alive && setBottles([]));
    api
      .history()
      .then((r) => alive && setTastings(r.ratings.slice(0, 3)))
      .catch(() => undefined);
    return () => {
      alive = false;
    };
  }, []);

  const found = useMemo(() => {
    const q = normalize(query.trim());
    if (!bottles || q.length < 2) return [];
    return bottles.filter((b) => normalize([b.name, b.brand, b.expression, b.category].filter(Boolean).join(' ')).includes(q)).slice(0, 8);
  }, [bottles, query]);
  const recentRows = useMemo(() => {
    const byId = new Map((bottles ?? []).map((b) => [b.id, b]));
    return recent.map((id) => byId.get(id)).filter((b): b is Row => !!b);
  }, [bottles, recent]);

  return (
    <section className="home-quick" aria-label="Accès rapide">
      <label className="field home-search">
        <span>Rechercher une bouteille</span>
        <input type="search" value={query} onChange={(e) => setQuery(e.target.value)} placeholder="Nom, marque ou catégorie" autoComplete="off" />
      </label>
      {found.length > 0 && (
        <ul className="plain-list home-found" data-testid="recherche-accueil">
          {found.map((b) => (
            <li key={b.id}>
              <a href={fiche(b.id)} onClick={go(fiche(b.id))}>
                <strong>{b.name}</strong> <span className="muted small">{[b.category, b.status === 'finished' ? 'terminée' : null].filter(Boolean).join(' · ')}</span>
              </a>
            </li>
          ))}
        </ul>
      )}
      {query.trim().length >= 2 && bottles && found.length === 0 && <p className="muted small">Aucune bouteille ne correspond.</p>}
      {(recentRows.length > 0 || tastings.length > 0) && (
        <div className="home-shortcuts">
          {recentRows.length > 0 && (
            <nav aria-label="Dernières fiches consultées" data-testid="fiches-recentes">
              <h2 className="home-group-title">Dernières fiches</h2>
              <ul className="chips-row">
                {recentRows.map((b) => (
                  <li key={b.id}>
                    <a className="chip-link" href={fiche(b.id)} onClick={go(fiche(b.id))}>
                      {b.name}
                    </a>
                  </li>
                ))}
              </ul>
            </nav>
          )}
          {tastings.length > 0 && (
            <nav aria-label="Mes dernières dégustations" data-testid="degustations-recentes">
              <h2 className="home-group-title">Mes dernières dégustations</h2>
              <ul className="chips-row">
                {tastings.map((t) => (
                  <li key={t.id}>
                    <a className="chip-link" href={fiche(t.bottle.id)} onClick={go(fiche(t.bottle.id))}>
                      {t.bottle.name}
                      <span className="muted small">{[t.score100 !== null ? `${t.score100}/100` : null, day(t.ratedOn)].filter(Boolean).join(' · ')}</span>
                    </a>
                  </li>
                ))}
              </ul>
            </nav>
          )}
        </div>
      )}
    </section>
  );
}

export function HomePage() {
  const go = (to: string) => (e: MouseEvent) => {
    e.preventDefault();
    navigate(to);
  };
  return (
    <section className="home" aria-labelledby="accueil-titre">
      <h1 id="accueil-titre" className="sr-only">
        Accueil de la gestion
      </h1>
      <QuickAccess go={go} />
      {GROUPS.map((g) => {
        return (
          <section key={g.title} className="home-group" aria-label={g.title}>
            <h2 className="home-group-title">{g.title}</h2>
            <ul className="tiles">
              {g.tiles.map((t) => (
                <li key={t.to}>
                  <a className="tile" href={t.to} onClick={go(t.to)}>
                    <Icon name={t.icon} />
                    <span className="tile-label">{t.label}</span>
                    {t.hint && <span className="tile-hint">{t.hint}</span>}
                  </a>
                </li>
              ))}
            </ul>
          </section>
        );
      })}
      <section className="home-group home-technical" aria-label="Technique">
        <h2 className="home-group-title">Technique</h2>
        <ul className="tiles tiles-small">
          {TECHNICAL.map((t) => (
            <li key={t.to}>
              <a className={`tile tile-small${t.icon === 'ai' ? ' tile-ai' : ''}`} href={t.to} onClick={go(t.to)}>
                <Icon name={t.icon} />
                <span className="tile-label">{t.label}</span>
              </a>
            </li>
          ))}
        </ul>
      </section>
    </section>
  );
}
