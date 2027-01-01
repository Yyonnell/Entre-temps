import { useCallback, useEffect, useState, type FormEvent } from 'react';
import { requestJson } from '../../shared/http';
import { explain } from '../collection/api';
import { count, matches } from '../ListTools';
import { navigate } from '../router';

interface GuestRow {
  id: string;
  email: string;
  /** Adresse prouvée par un lien reçu ; sinon, seulement saisie à l'inscription. */
  emailVerified: boolean;
  firstName: string | null;
  createdAt: string | null;
  lastLoginAt: string | null;
  hasPassword: boolean;
  sessions: number;
  /** Adresse d'un lien envoyé par un hôte et pas encore ouvert. */
  pendingLink: string | null;
}

const date = (iso: string | null) => (iso ? new Date(iso).toLocaleDateString('fr-CH') : '—');

/** Adresse à corriger ou mot de passe perdu (décision 0064) : l'hôte répond de la personne, qui retrouve tout son carnet. */
function LinkForm({ guest, onSent, onCancel }: { guest: GuestRow; onSent: (email: string) => void; onCancel: () => void }) {
  const [email, setEmail] = useState(guest.pendingLink ?? guest.email);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const submit = async (e: FormEvent) => {
    e.preventDefault();
    setBusy(true);
    setError(null);
    try {
      await requestJson('POST', `/gestion/api/invites/${guest.id}/lien`, { email: email.trim() });
      onSent(email.trim());
    } catch (err) {
      setError(explain(err));
      setBusy(false);
    }
  };

  return (
    <form className="guests-link" onSubmit={(e) => void submit(e)} aria-label={`Envoyer un lien à ${guest.firstName ?? guest.email}`}>
      <div className="field">
        <label htmlFor={`lien-${guest.id}`}>Adresse e-mail (corrigez-la au besoin)</label>
        <input id={`lien-${guest.id}`} type="email" inputMode="email" autoComplete="off" required maxLength={254} value={email} onChange={(e) => setEmail(e.target.value)} />
      </div>
      <p className="muted">
        La personne qui ouvre ce lien voit tout le carnet : vérifiez que l’adresse et le carnet sont bien les siens ; sinon, effacez plutôt cet invité. Elle choisit un nouveau mot de passe ; l’ancienne
        adresse, l’ancien mot de passe et les autres connexions ne serviront plus. Rien ne change tant que le lien n’est pas ouvert (24 heures).
      </p>
      <div className="guests-actions">
        <button className="btn btn-primary" type="submit" disabled={busy}>
          Envoyer le lien
        </button>
        <button className="btn" type="button" onClick={onCancel}>
          Annuler
        </button>
      </div>
      {error && <p role="alert">{error}</p>}
    </form>
  );
}

/** Plus › Invités de Mon carnet : adresse prouvée ou non, effacement à la demande. */
export function GuestsPage() {
  const [guests, setGuests] = useState<GuestRow[] | null>(null);
  const [enabled, setEnabled] = useState(false);
  const [message, setMessage] = useState<string | null>(null);
  const [query, setQuery] = useState('');
  const [busy, setBusy] = useState(false);
  const [linking, setLinking] = useState<string | null>(null);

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
    setBusy(true);
    try {
      await requestJson('DELETE', `/gestion/api/invites/${g.id}`);
      setMessage(`${g.email} effacé.`);
      load();
    } catch (e) {
      setMessage(explain(e));
    } finally {
      setBusy(false);
    }
  };
  const shown = (guests ?? []).filter((g) => matches(`${g.firstName ?? ''} ${g.email}`, query));

  return (
    <section className="guests-admin">
      <h1 className="card-title">Comptes <span>invités</span></h1>
      <p className="muted">
        La carte reste accessible sans identification. Une adresse « non vérifiée » a seulement été saisie à l’inscription.
        {enabled ? '' : ' Mon carnet est actuellement masqué pour les invités (réglage GUEST_NOTEBOOK).'}
      </p>
      {message && <p role="status">{message}</p>}
      {guests === null ? (
        <p>Chargement…</p>
      ) : guests.length === 0 ? (
        <p>Aucun invité identifié.</p>
      ) : (
        <>
          {guests.length > 5 && (
            <label className="field">
              <span>Rechercher un invité</span>
              <input type="search" value={query} onChange={(e) => setQuery(e.target.value)} autoComplete="off" />
            </label>
          )}
          {shown.length === 0 && <p className="muted">Aucun invité ne correspond.</p>}
        <ul className="card-list">
          {shown.map((g) => (
            <li key={g.id} className="list-card" data-testid="guest">
              <p>
                <strong>{g.firstName ?? g.email}</strong>
                {g.firstName && <span className="muted small guest-mail">{g.email}</span>}
              </p>
              <p className="small">
                {g.emailVerified ? 'Adresse vérifiée' : 'Adresse non vérifiée'} · {g.hasPassword ? 'mot de passe choisi' : 'sans mot de passe'}
              </p>
              <p className="muted small">
                Depuis le {date(g.createdAt)} · dernière connexion {date(g.lastLoginAt)} · {count(g.sessions, 'connexion ouverte', 'connexions ouvertes')}
              </p>
              {g.pendingLink && <p className="muted small">Lien envoyé à {g.pendingLink}, pas encore ouvert.</p>}
              {linking === g.id ? (
                <LinkForm
                  guest={g}
                  onCancel={() => setLinking(null)}
                  onSent={(email) => {
                    setLinking(null);
                    setMessage(`Lien envoyé à ${email}.`);
                    load();
                  }}
                />
              ) : (
                <div className="guests-actions">
                  <button className="btn" type="button" onClick={() => navigate(`/gestion/avis?invite=${g.id}`)}>
                    Ses avis et son profil
                  </button>
                  {enabled && (
                    <button className="btn" type="button" onClick={() => setLinking(g.id)}>
                      Corriger l’adresse ou envoyer un lien
                    </button>
                  )}
                  <button className="btn btn-danger" type="button" disabled={busy} onClick={() => void erase(g)}>
                    Effacer cet invité
                  </button>
                </div>
              )}
            </li>
          ))}
        </ul>
        </>
      )}
    </section>
  );
}
