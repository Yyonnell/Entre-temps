import { useCallback, useEffect, useState, type FormEvent } from 'react';
import { HttpError } from '../shared/http';
import { webauthnSupported } from '../shared/webauthn';
import { notebookApi, notebookError, type Identity } from './notebook';

const LINK_MINUTES = 30;

/**
 * Mon carnet, volet identité (lot 3b) : retrouver son carnet par lien e-mail, reconnaître
 * facultativement cet appareil (empreinte, Face ID…), quitter ou effacer. La carte reste
 * consultable sans identification ; rien n'est stocké sur l'appareil hormis le cookie de session.
 */
export function Carnet({ identity, onIdentity }: { identity: Identity | null; onIdentity: (i: Identity) => void }) {
  const [email, setEmail] = useState('');
  const [deviceName, setDeviceName] = useState('Mon téléphone');
  const [busy, setBusy] = useState(false);
  const [message, setMessage] = useState<string | null>(null);
  const [sent, setSent] = useState(false);
  const deviceSupported = webauthnSupported();

  const refresh = useCallback(async () => {
    try {
      onIdentity(await notebookApi.me());
    } catch (e) {
      if (e instanceof HttpError && e.status === 401) onIdentity({ identified: false });
    }
  }, [onIdentity]);

  useEffect(() => {
    if (identity === null) void refresh();
  }, [identity, refresh]);

  const run = async (action: () => Promise<void>) => {
    setBusy(true);
    setMessage(null);
    try {
      await action();
    } catch (e) {
      setMessage(notebookError(e));
    } finally {
      setBusy(false);
    }
  };

  const sendLink = (e: FormEvent) => {
    e.preventDefault();
    void run(async () => {
      await notebookApi.requestLink(email.trim());
      setSent(true);
    });
  };

  if (identity === null) {
    return (
      <p className="muted" role="status">
        Chargement…
      </p>
    );
  }

  if (!identity.identified) {
    return (
      <section className="carnet" aria-labelledby="carnet-titre">
        <h1 id="carnet-titre">Mon carnet</h1>
        <p>
          Gardez le souvenir de vos dégustations et retrouvez-les sur tous vos appareils. C’est facultatif : la carte reste consultable sans
          identification.
        </p>
        {sent ? (
          <p className="carnet-sent" role="status">
            Si l’adresse est valide, un lien personnel vient d’y être envoyé. Il fonctionne une seule fois, pendant {LINK_MINUTES} minutes.
          </p>
        ) : (
          <form className="carnet-form" onSubmit={sendLink}>
            <div className="field">
              <label htmlFor="carnet-email">Votre adresse e-mail</label>
              <input
                id="carnet-email"
                type="email"
                autoComplete="email"
                inputMode="email"
                required
                maxLength={254}
                value={email}
                onChange={(e) => setEmail(e.target.value)}
              />
            </div>
            <button className="btn btn-primary" type="submit" disabled={busy}>
              Recevoir mon lien
            </button>
          </form>
        )}
        {deviceSupported && (
          <p>
            <button className="btn" type="button" disabled={busy} onClick={() => void run(async () => onIdentity(await notebookApi.loginWithDevice()))}>
              Utiliser l’empreinte ou Face ID de cet appareil
            </button>
          </p>
        )}
        <p className="muted carnet-note">Votre adresse sert uniquement à retrouver votre carnet. Aucune publicité, aucun partage.</p>
        {message && (
          <p className="carnet-error" role="alert">
            {message}
          </p>
        )}
      </section>
    );
  }

  return (
    <section className="carnet" aria-labelledby="carnet-titre">
      <h1 id="carnet-titre">Mon carnet</h1>
      <p role="status" className="carnet-who">
        Carnet de {identity.email}
      </p>
      <p className="muted">Vos dégustations, favoris et appréciations apparaîtront ici.</p>

      <h2>Appareils reconnus</h2>
      {identity.devices.length === 0 ? (
        <p className="muted">Aucun. Sans appareil reconnu, un nouveau lien par e-mail suffit pour revenir.</p>
      ) : (
        <ul className="carnet-devices">
          {identity.devices.map((k) => (
            <li key={k.id} data-testid="carnet-device">
              <span>{k.name}</span>
              <button
                className="btn"
                type="button"
                disabled={busy}
                onClick={() =>
                  void run(async () => {
                    await notebookApi.removeDevice(k.id);
                    await refresh();
                    setMessage(`« ${k.name} » retiré. Vos autres connexions ont été fermées.`);
                  })
                }
              >
                Retirer
              </button>
            </li>
          ))}
        </ul>
      )}
      {deviceSupported && (
        <div className="carnet-add">
          <div className="field">
            <label htmlFor="carnet-device-name">Nom de cet appareil</label>
            <input id="carnet-device-name" maxLength={60} value={deviceName} onChange={(e) => setDeviceName(e.target.value)} />
          </div>
          <button
            className="btn"
            type="button"
            disabled={busy || deviceName.trim() === ''}
            onClick={() =>
              void run(async () => {
                await notebookApi.addDevice(deviceName.trim());
                await refresh();
                setMessage('Appareil reconnu : la prochaine fois, l’empreinte ou Face ID suffira.');
              })
            }
          >
            Reconnaître cet appareil
          </button>
        </div>
      )}

      <h2>Confidentialité</h2>
      <div className="carnet-actions">
        <button
          className="btn"
          type="button"
          disabled={busy}
          onClick={() =>
            void run(async () => {
              await notebookApi.leave();
              onIdentity({ identified: false });
            })
          }
        >
          Quitter mon carnet sur cet appareil
        </button>
        <button
          className="btn"
          type="button"
          disabled={busy}
          onClick={() =>
            void run(async () => {
              const r = await notebookApi.closeOthers();
              setMessage(r.closedSessions ? `${r.closedSessions} autre(s) connexion(s) fermée(s).` : 'Aucune autre connexion ouverte.');
            })
          }
        >
          Fermer mes autres connexions
        </button>
        <button
          className="btn"
          type="button"
          disabled={busy}
          onClick={() => {
            if (!window.confirm('Effacer votre carnet ? Votre adresse et vos appareils reconnus seront supprimés définitivement.')) return;
            void run(async () => {
              await notebookApi.erase();
              onIdentity({ identified: false });
              setMessage('Votre carnet et votre adresse ont été effacés.');
            });
          }}
        >
          Effacer mon carnet et mon adresse
        </button>
      </div>
      {message && (
        <p className="carnet-message" role="status">
          {message}
        </p>
      )}
    </section>
  );
}
