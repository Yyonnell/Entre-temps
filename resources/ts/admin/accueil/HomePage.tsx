import { useEffect, useMemo, useState, type MouseEvent, type ReactNode } from 'react';
import { normalize } from '../../guest/search';
import { api, type Row } from '../collection/api';
import { navigate } from '../router';

/**
 * Accueil de la gestion en tuiles (mandat du 27.12, lot 7b) : les usages courants d'abord, les fonctions
 * techniques regroupées plus discrètement. Chaque tuile mène à un écran existant : aucun accès n'est supprimé.
 */
export type IconName =
  | 'home' | 'more'
  | 'bottle' | 'plus' | 'check' | 'chart' | 'glass' | 'event' | 'guests' | 'reviews' | 'qr' | 'idea'
  | 'import' | 'backup' | 'ai' | 'settings' | 'lock' | 'heart';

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
  heart: <path d="M12 20s-7-4.4-7-10a4 4 0 0 1 7-2.6A4 4 0 0 1 19 10c0 5.6-7 10-7 10z" />,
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

/** Mandat ergonomie du 27.12 (option B) : quatre grandes tuiles pour l'usage courant… */
const MAIN: Tile[] = [
  { label: 'Collection', hint: 'Bouteilles, fiches, recherche', to: '/gestion/collection', icon: 'bottle' },
  { label: 'Ajouter une bouteille', hint: 'Une seule ou en série', to: '/gestion/collection?ajouter=1', icon: 'plus' },
  { label: 'Mes dégustations', hint: 'Évaluer, historique', to: '/gestion/mes-degustations', icon: 'glass' },
  { label: 'Mon sommelier', hint: 'Mes goûts, conseils d’achat', to: '/gestion/sommelier', icon: 'idea' },
];

/** … puis des liens compacts, dans l'ordre validé. Les fonctions techniques restent dans Paramètres. */
const LINKS: Tile[] = [
  { label: 'Statistiques', hint: '', to: '/gestion/statistiques', icon: 'chart' },
  { label: 'Dégustations organisées', hint: '', to: '/gestion/degustations', icon: 'event' },
  { label: 'Avis des invités', hint: '', to: '/gestion/avis', icon: 'reviews' },
  { label: 'Carte invités', hint: '', to: '/gestion/acces', icon: 'qr' },
  { label: 'Contrôle qualité', hint: '', to: '/gestion/qualite', icon: 'check' },
  { label: 'Paramètres', hint: '', to: '/gestion/parametres', icon: 'settings' },
];

const fiche = (id: string) => `/gestion/collection?fiche=${id}`;

/** Recherche rapide d'une bouteille, relue par l'API authentifiée ; rien n'est gardé dans le navigateur. */
function QuickSearch({ go }: { go: (to: string) => (e: MouseEvent) => void }) {
  const [bottles, setBottles] = useState<Row[] | null>(null);
  const [query, setQuery] = useState('');

  useEffect(() => {
    let alive = true;
    Promise.all([api.list('available'), api.list('finished')])
      .then(([a, f]) => alive && setBottles([...a.bottles, ...f.bottles]))
      .catch(() => alive && setBottles([]));
    return () => {
      alive = false;
    };
  }, []);

  const found = useMemo(() => {
    const q = normalize(query.trim());
    if (!bottles || q.length < 2) return [];
    return bottles.filter((b) => normalize([b.name, b.brand, b.expression, b.category].filter(Boolean).join(' ')).includes(q)).slice(0, 8);
  }, [bottles, query]);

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
      <QuickSearch go={go} />
      <nav className="home-group" aria-label="Accès principaux">
        <ul className="tiles tiles-main">
          {MAIN.map((t) => (
            <li key={t.to}>
              <a className="tile" href={t.to} onClick={go(t.to)}>
                <Icon name={t.icon} />
                <span className="tile-label">{t.label}</span>
                <span className="tile-hint">{t.hint}</span>
              </a>
            </li>
          ))}
        </ul>
      </nav>
      <nav className="home-group home-links" aria-label="Autres rubriques">
        <ul className="home-link-list">
          {LINKS.map((t) => (
            <li key={t.to}>
              <a className="home-link" href={t.to} onClick={go(t.to)}>
                <Icon name={t.icon} className="home-link-icon" />
                <span>{t.label}</span>
              </a>
            </li>
          ))}
        </ul>
      </nav>
    </section>
  );
}
