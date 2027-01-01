import { useEffect, useState } from 'react';
import { Icon } from '../shared/Icon';
import { HttpError, requestJson } from '../shared/http';
import { confirmationMessage } from './collection/api';
import { browserErrorMessage, credentialToJSON, creationOptionsFromJSON, passkeysSupported, type CreationOptionsJSON } from './webauthn';

interface PasskeyItem {
  id: number;
  name: string;
  authenticator: string | null;
  createdAt: string | null;
  lastUsedAt: string | null;
}

const dateFormat = new Intl.DateTimeFormat('fr-CH', { day: '2-digit', month: '2-digit', year: 'numeric' });
const fmt = (iso: string | null) => (iso ? dateFormat.format(new Date(iso)) : 'jamais');

/** Nom proposé pour la clé, d'après l'appareil (modifiable). */
function suggestedName(): string {
  const ua = navigator.userAgent;
  if (/iPhone/.test(ua)) return 'iPhone';
  if (/iPad/.test(ua)) return 'iPad';
  if (/Android/.test(ua)) return 'Android';
  if (/Macintosh/.test(ua)) return 'Mac';
  if (/Windows/.test(ua)) return 'Windows';
  return 'Mon appareil';
}

const closed = (n: number) => (n === 0 ? 'Aucune autre session ouverte.' : n === 1 ? '1 autre session fermée.' : `${n} autres sessions fermées.`);

export function SecurityPage() {
  const [passkeys, setPasskeys] = useState<PasskeyItem[]>([]);
  const [name, setName] = useState(suggestedName);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const [reloadKey, setReloadKey] = useState(0);
  const supported = passkeysSupported();

  useEffect(() => {
    let cancelled = false;
    requestJson<{ passkeys: PasskeyItem[] }>('GET', '/gestion/api/passkeys')
      .then((data) => {
        if (!cancelled) setPasskeys(data.passkeys);
      })
      .catch(() => {
        if (!cancelled) setError('Impossible de charger les clés d’accès.');
      });
    return () => {
      cancelled = true;
    };
  }, [reloadKey]);

  const act = async (fn: () => Promise<string | null>) => {
    setError(null);
    setNotice(null);
    setBusy(true);
    try {
      setNotice(await fn());
    } catch (e) {
      if (e instanceof HttpError && e.status === 423) setError(confirmationMessage(e));
      else if (e instanceof HttpError && e.status === 429) setError('Trop de tentatives. Patientez une minute.');
      else if (e instanceof HttpError) setError('L’opération a été refusée. Rechargez la page et réessayez.');
      else setError(browserErrorMessage(e));
    } finally {
      setBusy(false);
    }
    setReloadKey((k) => k + 1);
  };

  const register = () =>
    act(async () => {
      const { options } = await requestJson<{ options: CreationOptionsJSON }>('POST', '/gestion/api/passkeys/options');
      const credential = (await navigator.credentials.create({ publicKey: creationOptionsFromJSON(options) })) as PublicKeyCredential | null;
      if (!credential) throw new DOMException('Aucune clé', 'NotAllowedError');
      await requestJson('POST', '/gestion/api/passkeys', { name, credential: credentialToJSON(credential) });
      return `Clé « ${name} » inscrite. Vous pourrez l’utiliser à la prochaine connexion.`;
    });

  const remove = (passkey: PasskeyItem) => {
    if (!window.confirm(`Supprimer la clé « ${passkey.name} » ? Elle ne fonctionnera plus, et toutes vos autres sessions seront fermées.`)) return;
    void act(async () => {
      const { closedSessions } = await requestJson<{ closedSessions: number }>('DELETE', `/gestion/api/passkeys/${passkey.id}`);
      return `Clé supprimée. ${closed(closedSessions)}`;
    });
  };

  const closeOthers = () => {
    if (!window.confirm('Déconnecter tous vos autres appareils ? Cette session reste ouverte.')) return;
    void act(async () => {
      const { closedSessions } = await requestJson<{ closedSessions: number }>('POST', '/gestion/api/sessions/close-others');
      return closed(closedSessions);
    });
  };

  return (
    <section aria-labelledby="securite-titre" className="settings">
      <h1 id="securite-titre" className="card-title"><span>Sécurité</span></h1>
      {!supported && <p className="error">Ce navigateur ne prend pas en charge les clés d’accès.</p>}

      {error && <p className="error" role="alert">{error}</p>}
      {notice && <p role="status">{notice}</p>}

      <h2>Mes clés d’accès</h2>
      {passkeys.length === 0 && <p className="muted">Aucune clé d’accès pour l’instant.</p>}
      <ul className="card-list">
        {passkeys.map((passkey) => (
          <li key={passkey.id} className="offer-card key-card" data-testid="passkey">
            <Icon name="lock" className="settings-icon" />
            <div>
              <h3>{passkey.name}</h3>
              {passkey.authenticator && <span className="muted small">{passkey.authenticator}</span>}
              <span className="muted small">Inscrite le {fmt(passkey.createdAt)}</span>
              <span className="muted small">Dernière utilisation : {fmt(passkey.lastUsedAt)}</span>
            </div>
            <button className="link-button danger-link" type="button" disabled={busy} aria-label={`Supprimer la clé ${passkey.name}`} onClick={() => remove(passkey)}>
              Supprimer ›
            </button>
          </li>
        ))}
      </ul>
      <form
        className="offer-card"
        onSubmit={(e) => {
          e.preventDefault();
          void register();
        }}
      >
        <h2>Ajouter une clé d’accès</h2>
        <div className="field">
          <label htmlFor="passkey-name">Nom de la nouvelle clé</label>
          <input id="passkey-name" value={name} maxLength={60} required onChange={(e) => setName(e.target.value)} />
        </div>
        <button className="btn btn-primary ia-wide" type="submit" disabled={!supported || busy}>
          Inscrire une clé sur cet appareil
        </button>
      </form>
      <details className="offer-card advice-more">
        <summary>À quoi sert une clé d’accès ?</summary>
        <p>
          Une clé d’accès (passkey) vous connecte avec l’empreinte, Face ID, Touch ID ou Windows Hello. Aucune donnée biométrique ne
          quitte votre appareil. Le mot de passe et le code de l’application d’authentification restent la voie de secours.
        </p>
      </details>

      <h2>Sessions</h2>
      <div className="offer-card">
        <h3>Autres appareils</h3>
        <p className="muted">Fermer les autres sessions garde cet appareil connecté. Utile en cas de doute ou d’appareil perdu.</p>
        <button className="btn ia-wide" type="button" disabled={busy} onClick={closeOthers}>
          Déconnecter les autres appareils
        </button>
      </div>
      <p className="muted small">La connexion avec mot de passe et code d’authentification reste disponible.</p>
    </section>
  );
}
