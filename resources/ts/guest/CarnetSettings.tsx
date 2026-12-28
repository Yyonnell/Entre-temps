import { useState } from 'react';
import { isGuestChanged, notebookApi, notebookData, notebookError, type Identity } from './notebook';
import { PasswordChoice } from './PasswordLogin';
import { InstallSetting } from './Proposals';

function PrivacyNote() {
  return (
    <p className="muted" data-testid="carnet-visible-hotes">
      Les hôtes voient ton prénom, ton adresse e-mail, les dégustations, avis et favoris que tu enregistres ici, et ton profil gustatif seulement si tu l’actives. Les
      autres invités ne voient rien de ton carnet, et ce que tu consultes sur la carte n’est pas suivi. Ce que tu avais gardé sur ton appareil
      avant de te connecter reste privé, et un avis envoyé anonymement le reste.
    </p>
  );
}

/** Réglages sans compte : installation seulement. */
export function LocalSettings() {
  return (
    <section className="carnet-setting" aria-labelledby="reglage-installation">
      <h2 id="reglage-installation">Application sur l’écran d’accueil</h2>
      <InstallSetting />
    </section>
  );
}

/** Réglages de Mon carnet, séparés du contenu (décision 0057) : compte, mot de passe, confidentialité, export, connexions, sortie, effacement. */
export function CarnetSettings({
  identity,
  onIdentity,
  onStale,
  onNotice,
}: {
  identity: Extract<Identity, { identified: true }>;
  onIdentity: (i: Identity) => void;
  onStale: () => void;
  onNotice: (text: string) => void;
}) {
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const run = async (action: () => Promise<void>) => {
    setBusy(true);
    setError(null);
    try {
      await action();
    } catch (e) {
      setError(notebookError(e));
      // Un autre invité s'est connecté dans un autre onglet : on n'affiche plus que le sien.
      if (isGuestChanged(e)) {
        onNotice(notebookError(e));
        onStale();
      }
    } finally {
      setBusy(false);
    }
  };

  return (
    <>
      <section className="carnet-setting" aria-labelledby="reglage-compte">
        <h2 id="reglage-compte">Mon compte</h2>
        <p>
          {identity.firstName && <strong>{identity.firstName} </strong>}
          <span className="muted">{identity.email}</span>
        </p>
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
              const r = await notebookApi.closeOthers(identity.ref);
              onNotice(r.closedSessions ? `${r.closedSessions} autre(s) connexion(s) fermée(s).` : 'Aucune autre connexion ouverte.');
            })
          }
        >
          Fermer mes autres connexions
        </button>
      </section>

      <section className="carnet-setting" aria-labelledby="reglage-mot-de-passe">
        <h2 id="reglage-mot-de-passe">Mon mot de passe</h2>
        {identity.hasPassword || identity.canSetPassword ? (
          <PasswordChoice identity={identity} onIdentity={onIdentity} onStale={onStale} onSaved={onNotice} />
        ) : (
          <p className="muted">Pas encore de mot de passe : demande un lien par e-mail depuis l’écran de connexion pour en choisir un.</p>
        )}
      </section>

      <section className="carnet-setting" aria-labelledby="reglage-confidentialite">
        <h2 id="reglage-confidentialite">Confidentialité</h2>
        <PrivacyNote />
        <a className="btn" href={notebookData.exportUrl(identity.ref)} download>
          Télécharger mon carnet (JSON)
        </a>
      </section>

      <LocalSettings />

      <section className="carnet-setting" aria-labelledby="reglage-effacer">
        <h2 id="reglage-effacer">Effacer mon carnet</h2>
        <button
          className="btn btn-danger"
          type="button"
          disabled={busy}
          onClick={() => {
            if (!window.confirm('Effacer ton carnet ? Ton adresse, ton mot de passe et tes dégustations seront supprimés définitivement.')) return;
            void run(async () => {
              await notebookApi.erase(identity.ref);
              onNotice('Ton carnet et ton adresse ont été effacés.');
              onIdentity({ identified: false });
            });
          }}
        >
          Effacer mon carnet et mon adresse
        </button>
      </section>
      {error && (
        <p className="carnet-error" role="alert">
          {error}
        </p>
      )}
    </>
  );
}
