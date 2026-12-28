import { useState, type FormEvent } from 'react';
import { HttpError } from '../shared/http';
import { isGuestChanged, notebookApi, notebookError, type Identity } from './notebook';

/**
 * Connexion à Mon carnet (lot 3f, décision 0025) : e-mail et mot de passe. Mot de passe oublié
 * ou jamais choisi : un lien par e-mail, qui permet ensuite de choisir le mot de passe. Pas de passkey pour les invités.
 */
export function PasswordLogin({ idPrefix, linkMinutes, onIdentity }: { idPrefix: string; linkMinutes: number; onIdentity: (i: Identity) => void }) {
  const [mode, setMode] = useState<'password' | 'link'>('password');
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [busy, setBusy] = useState(false);
  const [sent, setSent] = useState(false);
  const [message, setMessage] = useState<string | null>(null);

  const run = async (e: FormEvent, action: () => Promise<void>) => {
    e.preventDefault();
    setBusy(true);
    setMessage(null);
    try {
      await action();
    } catch (err) {
      setMessage(notebookError(err));
    } finally {
      setBusy(false);
    }
  };

  const emailField = (
    <div className="field">
      <label htmlFor={`${idPrefix}-email`}>Ton adresse e-mail</label>
      <input
        id={`${idPrefix}-email`}
        type="email"
        autoComplete="email"
        inputMode="email"
        required
        maxLength={254}
        value={email}
        onChange={(e) => setEmail(e.target.value)}
      />
    </div>
  );

  return (
    <div className="carnet-login">
      {mode === 'password' ? (
        <form
          className="carnet-form"
          onSubmit={(e) =>
            void run(e, async () => {
              const me = await notebookApi.loginWithPassword(email.trim(), password);
              setPassword('');
              onIdentity(me);
            })
          }
        >
          {emailField}
          <div className="field">
            <label htmlFor={`${idPrefix}-password`}>Mot de passe</label>
            <input
              id={`${idPrefix}-password`}
              type="password"
              autoComplete="current-password"
              required
              maxLength={200}
              value={password}
              onChange={(e) => setPassword(e.target.value)}
            />
          </div>
          <button className="btn btn-primary" type="submit" disabled={busy}>
            Me connecter
          </button>
          <button
            className="btn btn-link"
            type="button"
            onClick={() => {
              setMode('link');
              setMessage(null);
            }}
          >
            Mot de passe oublié ?
          </button>
        </form>
      ) : sent ? (
        <p className="carnet-sent" role="status">
          Si l’adresse est valide, un lien personnel vient d’y être envoyé. Il fonctionne une seule fois, pendant {linkMinutes} minutes : ouvre-le
          dans ce navigateur, puis choisis ton mot de passe.
        </p>
      ) : (
        <form
          className="carnet-form"
          onSubmit={(e) =>
            void run(e, async () => {
              await notebookApi.requestLink(email.trim());
              setSent(true);
            })
          }
        >
          <p className="muted">
            Reçois un lien par e-mail pour ouvrir ton carnet, puis choisis ton mot de passe. Ouvre-le de préférence là où ton
            carnet est encore ouvert ; si le lien ne l’ouvre pas, demande-en un à tes hôtes.
          </p>
          {emailField}
          <button className="btn btn-primary" type="submit" disabled={busy}>
            Recevoir mon lien
          </button>
          <button className="btn btn-link" type="button" onClick={() => setMode('password')}>
            J’ai déjà un mot de passe
          </button>
        </form>
      )}
      {message && (
        <p className="carnet-error" role="alert">
          {message}
        </p>
      )}
    </div>
  );
}

/** Choix ou changement du mot de passe. L'ancien n'est demandé que si la dernière connexion n'est plus récente (décision 0066). */
export function PasswordChoice({
  identity,
  onIdentity,
  onStale,
  onSaved,
}: {
  identity: Extract<Identity, { identified: true }>;
  onIdentity: (i: Identity) => void;
  onStale: () => void;
  /** Le formulaire peut disparaître (premier choix) : le message de réussite est affiché par le parent. */
  onSaved: (message: string) => void;
}) {
  const [current, setCurrent] = useState('');
  const [password, setPassword] = useState('');
  const [shown, setShown] = useState(false);
  const [busy, setBusy] = useState(false);
  const [message, setMessage] = useState<string | null>(null);
  const free = identity.canSetPassword;

  const submit = async (e: FormEvent) => {
    e.preventDefault();
    setBusy(true);
    setMessage(null);
    try {
      const me = await notebookApi.setPassword(identity.ref, password, password, free ? null : current);
      setCurrent('');
      setPassword('');
      setShown(false);
      onSaved('Mot de passe enregistré. Tes autres connexions ont été fermées.');
      onIdentity(me);
    } catch (err) {
      // Connexion devenue ancienne entre-temps : l'état est relu, et l'ancien mot de passe demandé.
      if (isGuestChanged(err) || (free && err instanceof HttpError && err.status === 422)) onStale();
      setMessage(notebookError(err));
    } finally {
      setBusy(false);
    }
  };

  return (
    <form className="carnet-form carnet-password" onSubmit={(e) => void submit(e)} aria-label={identity.hasPassword ? 'Changer de mot de passe' : 'Choisir mon mot de passe'}>
      {!free && (
        <div className="field">
          <label htmlFor="carnet-current">Mot de passe actuel</label>
          <input id="carnet-current" type="password" autoComplete="current-password" required maxLength={200} value={current} onChange={(e) => setCurrent(e.target.value)} />
        </div>
      )}
      <div className="field">
        <label htmlFor="carnet-new">Nouveau mot de passe (10 caractères au moins)</label>
        <input id="carnet-new" type={shown ? 'text' : 'password'} autoComplete="new-password" required minLength={10} maxLength={200} value={password} onChange={(e) => setPassword(e.target.value)} />
      </div>
      <label className="check">
        <input type="checkbox" checked={shown} onChange={(e) => setShown(e.target.checked)} />
        Afficher le mot de passe
      </label>
      <button className="btn btn-primary" type="submit" disabled={busy}>
        Enregistrer le mot de passe
      </button>
      {message && (
        <p className="carnet-message" role="status">
          {message}
        </p>
      )}
    </form>
  );
}
