import { useState, type ReactNode } from 'react';
import { Icon, type IconName } from '../shared/Icon';
import { isGuestChanged, notebookApi, notebookData, notebookError, type Identity } from './notebook';
import { PasswordChoice } from './PasswordLogin';
import { InstallSetting } from './Proposals';

function PrivacyNote() {
  return (
    <div className="privacy-note" data-testid="carnet-visible-hotes">
      <h3>Tes hôtes</h3>
      <p>Ils voient ton prénom, ton adresse e-mail, tes évaluations, tes favoris et ton profil gustatif tant qu’il est actif.</p>
      <h3>Ce qui reste privé</h3>
      <p>
        Les autres invités ne voient rien de ton carnet, et ce que tu consultes sur la carte n’est pas suivi. Une évaluation privée jusqu’ici le reste, un avis
        envoyé sans ton nom aussi.
      </p>
      <p className="muted small">Les avis donnés pendant une dégustation organisée ne portent pas ton nom. Une bouteille gardée sans avis n’est pas montrée.</p>
    </div>
  );
}

const plural = (n: number, one: string, many: string) => `${n} ${n > 1 ? many : one}`;

/** Groupe de réglages : un titre, une carte, une ligne par réglage. */
function Group({ title, children }: { title: string; children: ReactNode }) {
  return (
    <section className="settings-group" aria-label={title}>
      <h2>{title}</h2>
      <div className="settings-card">{children}</div>
    </section>
  );
}

/** Ligne qui s'ouvre sur place. */
function Fold({ icon, label, children }: { icon: IconName; label: string; children: ReactNode }) {
  return (
    <details className="settings-row">
      <summary>
        <Icon name={icon} className="settings-icon" />
        <span>{label}</span>
      </summary>
      <div className="settings-body">{children}</div>
    </details>
  );
}

/** Ligne qui agit aussitôt. */
function Action({ icon, label, disabled, onClick }: { icon: IconName; label: string; disabled: boolean; onClick: () => void }) {
  return (
    <button type="button" className="settings-row settings-action" disabled={disabled} onClick={onClick}>
      <Icon name={icon} className="settings-icon" />
      <span>{label}</span>
    </button>
  );
}

/** Réglages sans compte : où sont les souvenirs, et l'installation. */
export function LocalSettings({ device = false }: { device?: boolean }) {
  return (
    <>
    {device && (
      <Group title="Sur cet appareil">
        <p className="settings-body">Sans compte, tes dégustations et tes favoris restent dans ce navigateur : effacer ses données les supprime.</p>
      </Group>
    )}
    <Group title="Application">
      <Fold icon="home" label="Ajouter à l’écran d’accueil">
        <InstallSetting />
      </Fold>
    </Group>
    </>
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
      <section className="amber-card settings-identity" aria-label="Mon compte">
        <p className="settings-who">
          <Icon name="user" className="settings-icon" />
          <span>
            {identity.firstName && <strong>{identity.firstName}</strong>}
            <span className="muted small">{identity.email}</span>
          </span>
        </p>
      </section>

      <Group title="Sécurité">
        <Fold icon="lock" label={identity.hasPassword ? 'Modifier mon mot de passe' : 'Choisir mon mot de passe'}>
          {identity.hasPassword || identity.canSetPassword ? (
            <PasswordChoice identity={identity} onIdentity={onIdentity} onStale={onStale} onSaved={onNotice} />
          ) : (
            <p className="muted">Pas encore de mot de passe : demande un lien par e-mail depuis l’écran de connexion pour en choisir un.</p>
          )}
        </Fold>
        <Action
          icon="check"
          label="Fermer mes autres connexions"
          disabled={busy}
          onClick={() => {
            if (!window.confirm('Fermer ton carnet sur tous tes autres appareils ? Il reste ouvert ici.')) return;
            void run(async () => {
              const r = await notebookApi.closeOthers(identity.ref);
              onNotice(r.closedSessions ? `${plural(r.closedSessions, 'autre connexion fermée', 'autres connexions fermées')}.` : 'Aucune autre connexion ouverte.');
            });
          }}
        />
      </Group>

      <Group title="Confidentialité">
        <Fold icon="guests" label="Qui voit mes informations ?">
          <PrivacyNote />
        </Fold>
        <a className="settings-row settings-action" href={notebookData.exportUrl(identity.ref)} download>
          <Icon name="download" className="settings-icon" />
          <span>
            Télécharger mon carnet <span className="muted small">(JSON)</span>
          </span>
        </a>
      </Group>

      <LocalSettings />

      <Group title="Session">
        <Action
          icon="logout"
          label="Me déconnecter de cet appareil"
          disabled={busy}
          onClick={() =>
            void run(async () => {
              await notebookApi.leave();
              onIdentity({ identified: false });
            })
          }
        />
      </Group>

      <button
        className="btn settings-erase"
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
        <strong>Effacer mon carnet et mon adresse</strong>
        <span className="small">Suppression définitive, à confirmer.</span>
      </button>
      {error && (
        <p className="carnet-error" role="alert">
          {error}
        </p>
      )}
    </>
  );
}
