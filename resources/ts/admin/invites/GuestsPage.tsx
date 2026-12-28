import { useCallback, useEffect, useState } from 'react';
import { requestJson } from '../../shared/http';
import { explain } from '../collection/api';

interface GuestRow {
  id: string;
  email: string;
  firstName: string | null;
  createdAt: string | null;
  lastLoginAt: string | null;
  hasPassword: boolean;
  sessions: number;
}

const date = (iso: string | null) => (iso ? new Date(iso).toLocaleDateString('fr-CH') : '—');

/** Plus › Invités de Mon carnet : adresses confirmées par lien e-mail, effacement à la demande. */
export function GuestsPage() {
  const [guests, setGuests] = useState<GuestRow[] | null>(null);
  const [enabled, setEnabled] = useState(false);
  const [message, setMessage] = useState<string | null>(null);

  const load = useCallback(() => {
    requestJson<{ enabled: boolean; guests: GuestRow[] }>('GET', '/gestion/api/invites')
      .then((r) => {
        setGuests(r.guests);
        setEnabled(r.enabled);
      })
      .catch((e) => setMessage(explain(e)));
  }, []);

  useEffect(load, [load]);

  const erase = async (g: GuestRow) => {
    if (!window.confirm(`Effacer ${g.email} ? Son adresse, ses connexions et ses appareils enregistrés seront supprimés.`)) return;
    try {
      await requestJson('DELETE', `/gestion/api/invites/${g.id}`);
      setMessage(`${g.email} effacé.`);
      load();
    } catch (e) {
      setMessage(explain(e));
    }
  };

  return (
    <section className="guests-admin">
      <h1>Invités de Mon carnet</h1>
      <p className="muted">
        Un invité n’apparaît ici qu’après avoir ouvert le lien reçu par e-mail. La carte reste accessible sans identification.
        {enabled ? '' : ' Mon carnet est actuellement masqué pour les invités (réglage GUEST_NOTEBOOK).'}
      </p>
      {message && <p role="status">{message}</p>}
      {guests === null ? (
        <p>Chargement…</p>
      ) : guests.length === 0 ? (
        <p>Aucun invité identifié.</p>
      ) : (
        <ul className="guests-list">
          {guests.map((g) => (
            <li key={g.id} data-testid="guest">
              <strong>{g.firstName ? `${g.firstName} (${g.email})` : g.email}</strong>
              <span className="muted">
                Depuis le {date(g.createdAt)} · dernière connexion {date(g.lastLoginAt)} · {g.hasPassword ? 'mot de passe choisi' : 'sans mot de passe'} · {g.sessions} connexion(s) ouverte(s)
              </span>
              <button className="btn" type="button" onClick={() => void erase(g)}>
                Effacer cet invité
              </button>
            </li>
          ))}
        </ul>
      )}
    </section>
  );
}
