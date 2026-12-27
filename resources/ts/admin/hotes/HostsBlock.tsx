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
interface Hosts {
  hosts: HostRow[];
  secondEnabled: boolean;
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
      <p className="muted small">
        La collection est commune ; évaluations, favoris, intentions de racheter, profil et conseils sont propres à chaque hôte. Chacun consulte
        l’avis de l’autre sans pouvoir le modifier.
      </p>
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
      {data && !data.secondEnabled && data.hosts.length < 2 && (
        <p className="muted small">Second hôte : pas encore activé. Son compte individuel (avec sa propre clé d’accès) sera créé avec votre accord.</p>
      )}
    </section>
  );
}
