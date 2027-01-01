import { useEffect, useRef, useState, type FormEvent } from 'react';
import { HttpError, onConfirmationRequired, requestJson } from '../shared/http';
import { browserErrorMessage, credentialToJSON, passkeysSupported, requestOptionsFromJSON, type RequestOptionsJSON } from './webauthn';

/**
 * Confirmation d'identité sur place (décision 0091). L'action demandée attend dans la mémoire de la page, jamais dans
 * une adresse ni dans le stockage du navigateur : actualiser, quitter ou annuler l'abandonne. Une fois l'identité
 * confirmée, la même demande repart une seule fois, et le serveur la contrôle entièrement comme une nouvelle.
 */
export const DELAY_MS = 5 * 60 * 1000;
const CANCELLED = 'Confirmation annulée : rien n’a été fait. Vous pouvez relancer l’action.';
const EXPIRED = 'Confirmation expirée : rien n’a été fait. Relancez l’action.';
const SIGNED_OUT = 'Votre session a changé : rien n’a été fait. Rechargez la page, puis reconnectez-vous.';
const WAITING = 'Une confirmation est déjà en cours : rien n’a été fait.';

interface Pending {
  id: number;
  strong: boolean;
  deadline: number;
  /** Répond une seule fois, pour cette confirmation seulement : un effet tardif ne touche pas la suivante. */
  settle: (refused: string | null) => void;
  /** Levé dès la réponse : une clé d'accès encore demandée par le navigateur est abandonnée. */
  over: AbortSignal;
  /** Lectures arrivées en même temps (chargement d'une page) : elles suivent la même confirmation. */
  outcome: Promise<string | null>;
}

/** Jeton CSRF renouvelé avec la session : balise de la page et formulaire de déconnexion. */
function renewCsrf(token: string): void {
  document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.setAttribute('content', token);
  document.querySelectorAll<HTMLInputElement>('input[name="_token"]').forEach((i) => (i.value = token));
}

let lastId = 0;
/** Preuve en route. Elle renouvelle la session : la suivante attend sa fin, pour partir avec le bon jeton. */
let proving: Promise<unknown> = Promise.resolve();

export function ConfirmIdentity() {
  const [pending, setPending] = useState<Pending | null>(null);
  const current = useRef<Pending | null>(null);

  useEffect(() => {
    let visit = 0;
    const leave = () => {
      visit++;
      current.current?.settle(CANCELLED);
    };
    window.addEventListener('popstate', leave);
    window.addEventListener('gestion:navigate', leave);
    const forget = onConfirmationRequired((code, write) => {
      const strong = code === 'strong_confirmation_required';
      const open = current.current;
      if (open) return write || (strong && !open.strong) ? Promise.resolve(WAITING) : open.outcome;
      const end = new AbortController();
      let answer: (refused: string | null) => void = () => undefined;
      const outcome = new Promise<string | null>((resolve) => (answer = resolve));
      const own: Pending = {
        id: ++lastId,
        strong,
        deadline: Date.now() + DELAY_MS,
        over: end.signal,
        outcome,
        settle: (refused) => {
          if (end.signal.aborted) return;
          end.abort();
          if (current.current === own) current.current = null;
          setPending((shown) => (shown === own ? null : shown));
          answer(refused);
        },
      };
      current.current = own;
      setPending(own);
      return outcome;
    }, () => visit);
    return () => {
      window.removeEventListener('popstate', leave);
      window.removeEventListener('gestion:navigate', leave);
      forget();
      current.current?.settle(CANCELLED);
    };
  }, []);

  return pending && <ConfirmDialog key={pending.id} pending={pending} />;
}

function ConfirmDialog({ pending }: { pending: Pending }) {
  const dialog = useRef<HTMLDialogElement>(null);
  const [passkey, setPasskey] = useState(false);
  const [password, setPassword] = useState('');
  const [code, setCode] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const { settle, deadline, strong, over } = pending;

  useEffect(() => {
    const el = dialog.current;
    if (el && !el.open) el.showModal();
    const timer = window.setTimeout(() => settle(EXPIRED), deadline - Date.now());
    return () => window.clearTimeout(timer);
  }, [settle, deadline]);

  useEffect(() => {
    if (strong || !passkeysSupported()) return;
    let current = true;
    requestJson<{ passkey: boolean }>('GET', '/gestion/confirmer')
      .then((r) => current && setPasskey(r.passkey))
      .catch(() => undefined); // Le mot de passe et le code restent proposés.
    return () => {
      current = false;
    };
  }, [strong]);

  const attempt = async (prove: () => Promise<{ csrf: string }>, refusal: string) => {
    if (busy) return;
    setBusy(true);
    setError(null);
    try {
      await proving;
      over.throwIfAborted();
      const proof = prove();
      proving = proof.catch(() => undefined);
      // Même annulée entre-temps, une preuve acceptée a renouvelé la session : son jeton est toujours repris.
      renewCsrf((await proof).csrf);
      // Déjà annulée ou expirée : `settle` a répondu, rien ne repart.
      settle(Date.now() > deadline ? EXPIRED : null);
    } catch (e) {
      if (over.aborted) return;
      if (e instanceof HttpError && (e.status === 401 || e.status === 403 || e.status === 419)) return settle(SIGNED_OUT);
      if (e instanceof HttpError && e.status === 429) setError('Trop de tentatives. Patientez une minute.');
      else if (e instanceof HttpError && e.status < 500) setError(refusal);
      else if (e instanceof HttpError || e instanceof TypeError) setError('Confirmation impossible pour l’instant. Vérifiez la connexion, puis réessayez.');
      else setError(browserErrorMessage(e));
      setCode('');
      setBusy(false);
    }
  };

  const byPasskey = () =>
    attempt(async () => {
      const { options } = await requestJson<{ options: RequestOptionsJSON }>('GET', '/gestion/passkeys/confirm/options');
      const credential = (await navigator.credentials.get({ publicKey: requestOptionsFromJSON(options), signal: over })) as PublicKeyCredential | null;
      if (!credential) throw new DOMException('Aucune clé', 'NotAllowedError');
      over.throwIfAborted();
      return requestJson<{ csrf: string }>('POST', '/gestion/passkeys/confirm', { credential: credentialToJSON(credential) });
    }, 'Clé d’accès non reconnue ou refusée.');
  const byPassword = (e: FormEvent) => {
    e.preventDefault();
    void attempt(() => requestJson<{ csrf: string }>('POST', '/gestion/confirmer', { password, code }), 'Mot de passe ou code incorrect.');
  };

  return (
    <dialog
      ref={dialog}
      className="confirm-identity"
      aria-labelledby="confirmer-titre"
      onCancel={(e) => {
        e.preventDefault();
        settle(CANCELLED);
      }}
      onClose={() => settle(CANCELLED)}
    >
      <h2 id="confirmer-titre">
        Confirmez votre <span>identité</span>
      </h2>
      <p className="muted">
        {strong ? 'Cette action exige votre mot de passe et le code de votre application d’authentification.' : 'Cette action est protégée.'} Elle reprendra ensuite d’elle-même.
      </p>
      {passkey && (
        <button type="button" className="btn btn-primary" disabled={busy} onClick={() => void byPasskey()}>
          Confirmer avec une clé d’accès
        </button>
      )}
      {passkey && <p className="separator muted">ou avec votre mot de passe</p>}
      <form onSubmit={byPassword}>
        <div className="field">
          <label htmlFor="confirmer-mdp">Mot de passe</label>
          <input id="confirmer-mdp" type="password" autoComplete="current-password" required value={password} onChange={(e) => setPassword(e.target.value)} />
        </div>
        <div className="field">
          <label htmlFor="confirmer-code">Code à 6 chiffres</label>
          <input id="confirmer-code" type="text" inputMode="numeric" autoComplete="one-time-code" pattern="[0-9 ]{6,7}" required value={code} onChange={(e) => setCode(e.target.value)} />
        </div>
        {error && (
          <p className="error" role="alert">
            {error}
          </p>
        )}
        <div className="row">
          <button type="submit" className={passkey ? 'btn' : 'btn btn-primary'} disabled={busy}>
            {busy ? 'Vérification…' : 'Confirmer'}
          </button>
          <button type="button" className="link-button" onClick={() => settle(CANCELLED)}>
            Annuler
          </button>
        </div>
      </form>
    </dialog>
  );
}
