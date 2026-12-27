import type { MouseEvent, ReactNode } from 'react';
import { navigate } from '../router';

/**
 * Accueil de la gestion en tuiles (mandat du 27.12, lot 7b) : les usages courants d'abord, les fonctions
 * techniques regroupées plus discrètement. Chaque tuile mène à un écran existant : aucun accès n'est supprimé.
 */
type IconName =
  | 'bottle' | 'plus' | 'check' | 'chart' | 'glass' | 'event' | 'guests' | 'reviews' | 'qr' | 'idea'
  | 'import' | 'backup' | 'ai' | 'settings' | 'lock';

const PATHS: Record<IconName, ReactNode> = {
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

function Icon({ name }: { name: IconName }) {
  return (
    <svg className="tile-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false">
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
      { label: 'Invités', hint: 'Comptes Mon carnet', to: '/gestion/invites', icon: 'guests' },
      { label: 'Avis', hint: 'Appréciations des invités', to: '/gestion/avis', icon: 'reviews' },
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
  { label: 'Paramètres', hint: '', to: '/gestion/parametres', icon: 'settings' },
  { label: 'Sécurité', hint: '', to: '/gestion/securite', icon: 'lock' },
];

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
