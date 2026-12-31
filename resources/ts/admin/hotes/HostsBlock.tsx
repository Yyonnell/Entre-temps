import { useEffect, useState } from 'react';
import { requestJson } from '../../shared/http';
import { explain } from '../collection/api';

interface HostRow {
  name: string;
  displayName: string | null;
  isOwner: boolean;
  me: boolean;
  linked: boolean;
}
interface CardVisibility {
  scores: boolean;
  comments: boolean;
  favorites: boolean;
}
interface Hosts {
  hosts: HostRow[];
  secondEnabled: boolean;
  myCard: CardVisibility;
}

const CARD_TOGGLES: [keyof CardVisibility, string, string][] = [
  ['scores', 'Mes notes', 'Ma dernière note sur 100 (hors évaluations exclues) apparaît dans « L’avis des hôtes ».'],
  ['comments', 'Mes commentaires', 'Le commentaire de cette évaluation apparaît sous mon nom affiché.'],
  ['favorites', 'Mes favoris', 'Un cœur signale mes bouteilles favorites.'],
];

/**
 * Lot 8b-2 : ce que l'hôte connecté publie dans « L'avis des hôtes ». Chaque hôte règle les siens,
 * indépendamment de l'autre ; tout est privé par défaut, aucune moyenne, jamais d'adresse e-mail.
 */
export function MyCardOpinion() {
  const [card, setCard] = useState<CardVisibility | null>(null);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    let alive = true;
    requestJson<Hosts>('GET', '/gestion/api/hotes')
      .then((d) => alive && setCard(d.myCard))
      .catch((e: unknown) => alive && setError(explain(e)));
    return () => {
      alive = false;
    };
  }, []);

  const save = async (key: keyof CardVisibility, value: boolean) => {
    setError(null);
    try {
      setSaving(true);
      const d = await requestJson<Hosts>('PUT', '/gestion/api/hotes/moi', { card: { [key]: value } });
      setCard(d.myCard);
    } catch (e) {
      setError(explain(e));
    } finally {
      setSaving(false);
    }
  };

  return (
    <div data-testid="mon-avis-carte">
      {error && (
        <p className="error" role="alert">
          {error}
        </p>
      )}
      {card &&
        CARD_TOGGLES.map(([key, label]) => (
          <label key={key} className="switch-row">
            <span>{label}</span>
            <input type="checkbox" role="switch" checked={card[key]} disabled={saving} onChange={(e) => void save(key, e.target.checked)} />
          </label>
        ))}
      <details className="help-fold">
        <summary>Ce que cela montre</summary>
        <ul>
          {CARD_TOGGLES.map(([key, label, help]) => (
            <li key={key}>
              <strong>{label}</strong> : {help}
            </li>
          ))}
        </ul>
        <p>Masqués par défaut. Ces choix ne concernent que vous : l’autre hôte règle les siens. Une évaluation précise peut être exclue depuis la fiche.</p>
        <p>Sur une carte déjà ouverte, le changement s’applique dès son retour au premier plan, et au plus tard en 10 minutes.</p>
      </details>
    </div>
  );
}

/**
 * Lot 8b : Paramètres › Hôtes. Chaque hôte choisit son nom affiché (jamais son adresse e-mail). La
 * création d'un second compte se fait en console et reste fermée tant que Lionel ne l'a pas activée.
 */
export function HostsBlock() {
  const [data, setData] = useState<Hosts | null>(null);
  const [name, setName] = useState('');
  const [notice, setNotice] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    let alive = true;
    requestJson<Hosts>('GET', '/gestion/api/hotes')
      .then((d) => {
        if (!alive) return;
        setData(d);
        setName(d.hosts.find((h) => h.me)?.displayName ?? '');
      })
      .catch((e: unknown) => alive && setError(explain(e)));
    return () => {
      alive = false;
    };
  }, []);

  const save = async () => {
    setError(null);
    try {
      const d = await requestJson<Hosts>('PUT', '/gestion/api/hotes/moi', { display_name: name.trim() || null });
      setData(d);
      setNotice('Nom affiché enregistré.');
    } catch (e) {
      setError(explain(e));
    }
  };

  return (
    <section className="plus-block" aria-labelledby="hotes-titre" data-testid="hotes">
      <h2 id="hotes-titre">Hôtes</h2>
      {error && (
        <p className="error" role="alert">
          {error}
        </p>
      )}
      {data && (
        <ul className="plain-list">
          {data.hosts.map((h) => (
            <li key={`${h.isOwner}-${h.name}`}>
              <strong>{h.name}</strong>
              <span className="muted small">
                {' '}
                {[h.me ? 'c’est vous' : null, h.isOwner ? 'propriétaire historique' : 'second hôte', h.linked ? null : 'compte non relié'].filter(Boolean).join(' · ')}
              </span>
            </li>
          ))}
        </ul>
      )}
      <form
        className="inline-form"
        onSubmit={(e) => {
          e.preventDefault();
          void save();
        }}
      >
        <label className="field">
          <span>Mon nom affiché</span>
          <input value={name} maxLength={60} onChange={(e) => setName(e.target.value)} placeholder="Ex. un prénom" />
        </label>
        <button className="btn" type="submit">
          Enregistrer
        </button>
      </form>
      {notice && (
        <p className="notice" role="status">
          {notice}
        </p>
      )}
      <details className="help-fold">
        <summary>Ce qui est commun, ce qui est à chacun</summary>
        <p>
          La collection est commune ; évaluations, favoris, intentions de racheter, profil et conseils sont propres à chaque hôte. Chacun consulte
          l’avis de l’autre sans pouvoir le modifier.
        </p>
      </details>
      {data && !data.secondEnabled && data.hosts.length < 2 && (
        <p className="muted small">Second hôte : pas encore activé. Son compte individuel (avec sa propre clé d’accès) sera créé avec votre accord.</p>
      )}
    </section>
  );
}
