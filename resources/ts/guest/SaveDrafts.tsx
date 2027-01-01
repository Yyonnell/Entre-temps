import { useId, useState, type FormEvent } from 'react';
import { postpone, type Drafts } from './drafts';
import { notebookApi, notebookError, type Identity } from './notebook';
import { PasswordLogin } from './PasswordLogin';

/** Proposition compacte et reportable sur la carte, après la première dégustation sans compte (décision 0056). */
export function SaveBanner({ drafts, onSave }: { drafts: Drafts; onSave: () => void }) {
  const n = drafts.tastings.length;
  if (n <= drafts.later) return null;
  return (
    <div className="save-banner" role="region" aria-label="Sauvegarder mes dégustations" data-testid="proposer-sauvegarde">
      <p>{n > 1 ? `${n} dégustations gardées` : 'Dégustation gardée'} sur cet appareil seulement.</p>
      <button type="button" className="btn-link btn-save" onClick={onSave}>
        Sauvegarder mes dégustations
      </button>
      <button type="button" className="btn-link btn-later" onClick={() => postpone()}>
        Plus tard
      </button>
    </div>
  );
}

/** `link` : connexion, directement sur la demande d'un lien par e-mail. */
export type AccessMode = 'register' | 'login' | 'link';

/** Inscription minimale ou connexion, au choix. Aucune obligation : tout le reste de la carte marche sans compte. */
export function AccountAccess({ initial, idPrefix, onIdentity }: { initial: AccessMode; idPrefix: string; onIdentity: (i: Identity) => void }) {
  const [mode, setMode] = useState<AccessMode>(initial);
  return (
    <div className="account-access">
      <div className="carnet-filter-buttons" role="group" aria-label="Inscription ou connexion">
        <button type="button" className="btn" aria-pressed={mode === 'register'} onClick={() => setMode('register')}>
          Créer mon carnet
        </button>
        <button type="button" className="btn" aria-pressed={mode !== 'register'} onClick={() => setMode('login')}>
          J’ai déjà un carnet
        </button>
      </div>
      {mode === 'register' ? <RegisterForm onIdentity={onIdentity} /> : <PasswordLogin idPrefix={idPrefix} initial={mode === 'link' ? 'link' : 'password'} onIdentity={onIdentity} />}
    </div>
  );
}

function RegisterForm({ onIdentity }: { onIdentity: (i: Identity) => void }) {
  const id = useId();
  const [firstName, setFirstName] = useState('');
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [confirmation, setConfirmation] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const submit = async (e: FormEvent) => {
    e.preventDefault();
    if (password !== confirmation) return setError('Les deux mots de passe ne correspondent pas.');
    setBusy(true);
    setError(null);
    try {
      onIdentity(await notebookApi.register(firstName.trim(), email.trim(), password, confirmation));
    } catch (err) {
      setError(notebookError(err));
    } finally {
      setBusy(false);
    }
  };

  return (
    <form className="carnet-form" aria-label="Créer mon carnet" onSubmit={(e) => void submit(e)}>
      <div className="field">
        <label htmlFor={`${id}-prenom`}>Prénom</label>
        <input id={`${id}-prenom`} autoComplete="given-name" required maxLength={60} value={firstName} onChange={(e) => setFirstName(e.target.value)} />
      </div>
      <div className="field">
        <label htmlFor={`${id}-email`}>E-mail</label>
        <input id={`${id}-email`} type="email" inputMode="email" autoComplete="email" required maxLength={254} value={email} onChange={(e) => setEmail(e.target.value)} />
      </div>
      <div className="field">
        <label htmlFor={`${id}-mdp`}>Mot de passe (10 caractères au moins)</label>
        <input id={`${id}-mdp`} type="password" autoComplete="new-password" required minLength={10} maxLength={200} value={password} onChange={(e) => setPassword(e.target.value)} />
      </div>
      <div className="field">
        <label htmlFor={`${id}-confirmation`}>Confirmation</label>
        <input id={`${id}-confirmation`} type="password" autoComplete="new-password" required minLength={10} maxLength={200} value={confirmation} onChange={(e) => setConfirmation(e.target.value)} />
      </div>
      <p className="muted" data-testid="inscription-information">
        Ton profil gustatif se construit avec tes avis. Actif, il est visible par les hôtes, jamais par les autres invités ; tu peux le désactiver dans Mon carnet. Ton adresse sert uniquement à retrouver ton carnet : ni transmise, ni utilisée pour de la publicité.
      </p>
      <button className="btn btn-primary" type="submit" disabled={busy}>
        Créer mon carnet
      </button>
      {error && (
        <p className="carnet-error" role="alert">
          {error}
        </p>
      )}
    </form>
  );
}
