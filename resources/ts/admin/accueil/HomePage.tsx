import { useEffect, useMemo, useState, type MouseEvent } from 'react';
import { normalize } from '../../guest/search';
import { Icon, type IconName } from '../../shared/Icon';
import { CHARLES } from '../../shared/charles';
import { api, type Row } from '../collection/api';
import { navigate } from '../router';

/**
 * Accueil de la gestion en tuiles (mandat du 27.12, lot 7b) : les usages courants d'abord, les fonctions
 * techniques regroupées plus discrètement. Chaque tuile mène à un écran existant : aucun accès n'est supprimé.
 */
interface Tile {
  label: string;
  hint: string;
  to: string;
  icon: IconName;
}

const ADD = '/gestion/collection?ajouter=1';

/** Accueil validé le 31.12 : l'ajout en tête, puis consulter et gérer côte à côte, les dégustations, et le sommelier sur toute la largeur… */
const MAIN: Tile[] = [
  { label: 'Ma carte', hint: 'Consulter les fiches et avis', to: '/gestion/carte', icon: 'bottle' },
  { label: 'Gérer mes bouteilles', hint: 'Ajouter, modifier, archiver', to: '/gestion/collection', icon: 'settings' },
  { label: 'Mes dégustations', hint: 'Évaluer, historique', to: '/gestion/mes-degustations', icon: 'glass' },
  { label: 'Dégustations organisées', hint: 'Préparer, animer, bilan', to: '/gestion/degustations', icon: 'event' },
];

/** … puis des liens compacts, dans l'ordre validé. Les fonctions techniques restent dans Paramètres. */
const LINKS: Tile[] = [
  { label: 'Statistiques', hint: '', to: '/gestion/statistiques', icon: 'chart' },
  { label: 'Avis des invités', hint: '', to: '/gestion/avis', icon: 'reviews' },
  { label: 'Accès à la carte invités', hint: '', to: '/gestion/acces', icon: 'qr' },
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
        <span className="search">
          <Icon name="search" className="search-glyph" />
          <input type="search" value={query} onChange={(e) => setQuery(e.target.value)} placeholder="Nom, marque ou catégorie" autoComplete="off" />
        </span>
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

function CharlesEntry({ hint, to, onClick }: { hint: string; to: string; onClick: (e: MouseEvent) => void }) {
  return (
    <a className="charles-card" href={to} onClick={onClick}>
      <Icon name="bow" className="charles-bow" />
      <span className="charles-card-text">
        <strong>{CHARLES}</strong>
        <span className="muted">{hint}</span>
      </span>
      <span className="chevron" aria-hidden="true">
        ›
      </span>
    </a>
  );
}

export function HomePage() {
  const go = (to: string) => (e: MouseEvent) => {
    e.preventDefault();
    navigate(to);
  };
  return (
    <section className="home" aria-labelledby="accueil-titre">
      <h1 id="accueil-titre" className="card-title">
        Accueil
      </h1>
      <QuickSearch go={go} />
      <a className="btn btn-primary add-bottle" href={ADD} onClick={go(ADD)}>
        + Ajouter une bouteille
      </a>
      <nav className="home-group" aria-label="Accès principaux">
        <ul className="tiles tiles-main tiles-home">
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
        <CharlesEntry hint="Mon sommelier · Mes goûts, conseils d’achat" to="/gestion/sommelier" onClick={go('/gestion/sommelier')} />
      </nav>
      <nav className="home-group home-links" aria-label="Autres rubriques">
        <ul className="home-link-list">
          {LINKS.map((t) => (
            <li key={t.to}>
              <a className="home-link" href={t.to} onClick={go(t.to)}>
                <Icon name={t.icon} className="home-link-icon" />
                <span>{t.label}</span>
                <span className="chevron" aria-hidden="true">
                  ›
                </span>
              </a>
            </li>
          ))}
        </ul>
      </nav>
    </section>
  );
}
