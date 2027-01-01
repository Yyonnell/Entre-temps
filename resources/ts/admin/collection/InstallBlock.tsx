import { useState, useSyncExternalStore } from 'react';
import press from '../../../images/marque/icone-pressoir.svg';
import { canPrompt, isIos, isStandalone, promptInstall, subscribe } from '../../shared/install';

/** « Installer la gestion » (point 11) : geste explicite, jamais de bandeau ; la carte invités n'est pas concernée. */
export function InstallPage() {
  const available = useSyncExternalStore(subscribe, canPrompt, () => false);
  const [message, setMessage] = useState<string | null>(null);
  const standalone = isStandalone();

  return (
    <section className="settings" aria-labelledby="installer-titre" data-testid="installer-gestion">
      <h1 id="installer-titre" className="card-title">
        Installer <span>l’application</span>
      </h1>
      <div className="offer-card install-card">
      <img src={press} alt="" width="72" height="72" />
      <h2>Application sur l’écran d’accueil</h2>
      {standalone ? (
        <p className="muted">La gestion est ouverte comme une application installée.</p>
      ) : available ? (
        <>
          <p className="muted">Ajoutez la gestion à l’écran d’accueil de cet appareil, avec son icône, ouverte sans barre du navigateur.</p>
          <button
            type="button"
            className="btn btn-primary ia-wide"
            onClick={() =>
              void promptInstall().then((ok) => setMessage(ok ? 'Gestion installée sur cet appareil.' : 'Installation annulée.'))
            }
          >
            Installer sur cet appareil
          </button>
        </>
      ) : isIos() ? (
        <p className="muted">Sur iPhone ou iPad, dans Safari : bouton Partager, puis « Sur l’écran d’accueil ».</p>
      ) : (
        <p className="muted">Depuis le menu du navigateur : « Installer l’application » ou « Ajouter à l’écran d’accueil ».</p>
      )}
      <p className="muted small">Connexion inchangée (clé d’accès ou mot de passe et code). Rien n’est conservé hors ligne ; la carte des invités reste une simple page web.</p>
      {message && <p role="status">{message}</p>}
      </div>
    </section>
  );
}
