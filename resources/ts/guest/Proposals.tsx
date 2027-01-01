import { useState, useSyncExternalStore, type FormEvent } from 'react';
import { HttpError, requestJson } from '../shared/http';
import { canPrompt, isIos, isStandalone, promptInstall, subscribe } from '../shared/install';
import { tokenFromLink } from './access';
import { dismissProposal, isDismissed } from './prefs';
import { Scanner } from './Scanner';

/** Bandeau compact de l'accueil (décision 0057) : facultatif, fermé une fois pour toutes, absent une fois connecté. */
export function AccountBanner({ onAccess }: { onAccess: (mode: 'register' | 'login') => void }) {
  const [hidden, setHidden] = useState(() => isDismissed('compte'));
  if (hidden) return null;
  return (
    <section className="account-banner" aria-label="Mon carnet" data-testid="bandeau-compte">
      <p>
        Mon <span>carnet</span>
      </p>
      <button
        type="button"
        className="round small"
        aria-label="Masquer cette proposition"
        onClick={() => {
          dismissProposal('compte');
          setHidden(true);
        }}
      >
        ×
      </button>
      <div>
        <button type="button" className="btn btn-primary" onClick={() => onAccess('register')}>
          Créer mon compte
        </button>
        <button type="button" className="btn" onClick={() => onAccess('login')}>
          Me connecter
        </button>
      </div>
    </section>
  );
}

const usePrompt = () => useSyncExternalStore(subscribe, canPrompt, () => false);

function IosSteps() {
  return (
    <ol className="install-steps">
      <li>Ouvre cette page dans Safari.</li>
      <li>Sélectionne le bouton Partager.</li>
      <li>Choisis « Sur l’écran d’accueil ».</li>
    </ol>
  );
}

/** Proposition d'installation, à la première visite sur un appareil qui le permet. */
export function InstallBanner() {
  const available = usePrompt();
  const [hidden, setHidden] = useState(() => isDismissed('installation'));
  const [steps, setSteps] = useState(false);
  if (hidden || isStandalone() || !(available || isIos())) return null;
  const close = () => {
    dismissProposal('installation');
    setHidden(true);
  };
  return (
    <section className="install-banner" aria-label="Installer l’application" data-testid="bandeau-installation">
      {available ? (
        <button type="button" className="link-button" onClick={() => void promptInstall().then(close)}>
          Installer l’application
        </button>
      ) : (
        <button type="button" className="link-button" aria-expanded={steps} onClick={() => setSteps((s) => !s)}>
          Installer l’application
        </button>
      )}
      <button type="button" className="round small" aria-label="Masquer l’installation" onClick={close}>
        ×
      </button>
      {steps && <IosSteps />}
    </section>
  );
}

/** Installation accessible plus tard, dans les réglages de Mon carnet. */
export function InstallSetting() {
  const available = usePrompt();
  if (isStandalone()) return <p className="muted">L’application est installée sur cet appareil.</p>;
  if (available) {
    return (
      <button type="button" className="btn" onClick={() => void promptInstall()}>
        Installer l’application
      </button>
    );
  }
  if (isIos()) return <IosSteps />;
  return <p className="muted">Dans le menu du navigateur : « Installer l’application » ou « Ajouter à l’écran d’accueil ».</p>;
}

/**
 * Application installée sans accès (l'iPhone ne partage pas toujours la session de Safari) : l'invité scanne
 * le QR de la carte ou colle le lien reçu.
 * Même échange que par le QR code ; le lien n'est ni gardé ni affiché ailleurs.
 */
export function ResumeAccess({ onOpened }: { onOpened: () => void }) {
  const [link, setLink] = useState('');
  const [scanning, setScanning] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  if (!isStandalone()) return null;
  const enter = async (token: string) => {
    setBusy(true);
    setError(null);
    try {
      await requestJson('POST', '/api/card/session', { token });
      onOpened();
    } catch (err) {
      setError(err instanceof HttpError && err.status !== 429 ? 'Ce lien n’est plus valable. Demande un nouveau lien à ton hôte.' : 'Réessaie dans un instant.');
      setBusy(false);
    }
  };
  const submit = (e: FormEvent) => {
    e.preventDefault();
    const token = tokenFromLink(link);
    if (token) void enter(token);
    else setError('Ce texte n’est pas un lien de la carte.');
  };
  return (
    <>
      <button type="button" className="btn btn-primary" disabled={busy} onClick={() => setScanning(true)}>
        Scanner le QR code de la carte
      </button>
      <p className="separator muted">ou</p>
      <form className="resume-access" onSubmit={submit}>
        <label className="field">
          <span>Lien reçu de ton hôte</span>
          <input type="url" placeholder="Coller le lien ici" inputMode="url" autoComplete="off" required value={link} onChange={(e) => setLink(e.target.value)} />
        </label>
        <button type="submit" className="btn" disabled={busy}>
          Ouvrir la carte
        </button>
      </form>
      {error && <p role="alert">{error}</p>}
      {scanning && (
        <Scanner
          title="Ouvrir la carte"
          wrong="Ce QR code n’est pas celui de la carte."
          read={tokenFromLink}
          onToken={(token) => {
            setScanning(false);
            void enter(token);
          }}
          onClose={() => setScanning(false)}
        />
      )}
    </>
  );
}
