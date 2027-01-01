import { useCallback, useEffect, useState, type FormEvent } from 'react';
import { Icon } from '../../shared/Icon';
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
  const [open, setOpen] = useState<string | null>(null);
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
    <section className="guests-admin settings">
      <h1 className="card-title">Comptes <span>invités</span></h1>
      <input type="search" aria-label="Rechercher un invité" placeholder="Rechercher un invité…" value={query} onChange={(e) => setQuery(e.target.value)} autoComplete="off" />
      {guests !== null && !enabled && <p className="notice">Mon carnet est actuellement masqué pour les invités (réglage GUEST_NOTEBOOK).</p>}
      {message && <p role="status">{message}</p>}
      {guests === null ? (
        !message && <p>Chargement…</p>
      ) : guests.length === 0 ? (
        <p>Aucun invité identifié.</p>
      ) : (
        <>
          <p className="muted small">{count(shown.length, 'compte invité', 'comptes invités')}</p>
          {shown.length === 0 && <p className="muted">Aucun invité ne correspond.</p>}
          <ul className="card-list">
            {shown.map((g) => {
              const expanded = open === g.id;
              const label = g.firstName ?? g.email;
              return (
                <li key={g.id} className="offer-card guest-card" data-testid="guest" data-open={expanded}>
                  <button
                    className="guest-head"
                    type="button"
                    aria-expanded={expanded}
                    aria-label={`${expanded ? 'Replier' : 'Déplier'} le compte de ${label}`}
                    onClick={() => {
                      setOpen(expanded ? null : g.id);
                      setLinking(null);
                    }}
                  >
                    <span className="guest-avatar">
                      <Icon name="user" className="settings-icon" />
                    </span>
                    <span>
                      <strong>{label}</strong>
                      {g.firstName && <span className="muted small guest-mail">{g.email}</span>}
                    </span>
                    <span className="chevron" aria-hidden="true">
                      {expanded ? '⌃' : '⌄'}
                    </span>
                  </button>
                  <p className={g.emailVerified ? 'guest-state ok' : 'guest-state'}>{g.emailVerified ? 'Adresse vérifiée' : 'Adresse non vérifiée'}</p>
                  <p className="muted small">Dernière connexion : {date(g.lastLoginAt)}</p>
                  <button className={expanded ? 'btn btn-primary ia-wide' : 'btn ia-wide'} type="button" onClick={() => navigate(`/gestion/avis?invite=${g.id}`)}>
                    Ses avis et son profil
                  </button>
                  {expanded && (
                    <div className="guest-more">
                      <h3>Informations du compte</h3>
                      <p className="muted">{g.hasPassword ? 'Mot de passe choisi' : 'Sans mot de passe'}</p>
                      <p className="muted">Inscription : {date(g.createdAt)}</p>
                      <p className="muted">{count(g.sessions, 'session ouverte', 'sessions ouvertes')}</p>
                      {g.pendingLink && <p className="muted">Lien envoyé à {g.pendingLink}, pas encore ouvert.</p>}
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
                        enabled && (
                          <button className="btn ia-wide" type="button" onClick={() => setLinking(g.id)}>
                            Corriger l’adresse ou le mot de passe
                          </button>
                        )
                      )}
                      <button className="btn btn-danger ia-wide" type="button" disabled={busy} onClick={() => void erase(g)}>
                        Effacer cet invité
                      </button>
                    </div>
                  )}
                </li>
              );
            })}
          </ul>
          <details className="offer-card advice-more">
            <summary>Que signifie « adresse vérifiée » ?</summary>
            <p>La personne a ouvert un lien reçu à cette adresse. Une adresse « non vérifiée » a seulement été saisie à l’inscription. La carte reste accessible sans compte.</p>
          </details>
        </>
      )}
    </section>
  );
}
