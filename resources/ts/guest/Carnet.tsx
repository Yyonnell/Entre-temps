import { useCallback, useEffect, useMemo, useState, type FormEvent } from 'react';
import { HttpError } from '../shared/http';
import { webauthnSupported } from '../shared/webauthn';
import {
  filterTastings,
  groupByDate,
  notebookApi,
  notebookData,
  notebookError,
  isGuestChanged,
  RATING_LABELS,
  type Identity,
  type NotebookData,
  type Tasting,
} from './notebook';
import { ProfileSection } from './ProfileSection';
import { TastingForm } from './TastingForm';
import type { PublicBottle, RefItem } from './types';

const LINK_MINUTES = 15;

const formatDate = (iso: string) => new Date(`${iso}T12:00:00`).toLocaleDateString('fr-CH', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' });

const STATE_LABEL = { finished: 'Terminée', removed: 'Plus à la carte' } as const;

/** Dégustations de l'invité (lot 3c) : chronologie par date, recherche, coups de cœur, compléter, modifier, supprimer. */
function Tastings({
  ownerRef,
  data,
  bottles,
  families,
  onData,
  onOpen,
  onStale,
}: {
  ownerRef: string;
  onStale: () => void;
  data: NotebookData;
  bottles: PublicBottle[];
  families: RefItem[];
  onData: (d: NotebookData) => void;
  onOpen: (id: string) => void;
}) {
  const [query, setQuery] = useState('');
  const [hearts, setHearts] = useState(false);
  const [editing, setEditing] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const [message, setMessage] = useState<string | null>(null);
  const byId = useMemo(() => new Map(bottles.map((b) => [b.id, b])), [bottles]);
  const favoriteNames = useMemo(() => new Set(data.favorites.map((f) => f.bottle.name)), [data.favorites]);
  const groups = groupByDate(filterTastings(data.tastings, query, hearts, favoriteNames));
  const familyLabel = useMemo(() => new Map(families.map((f) => [f.key, f.label])), [families]);

  const run = async (action: () => Promise<void>) => {
    setBusy(true);
    setMessage(null);
    try {
      await action();
      onData(await notebookData.load(ownerRef));
    } catch (e) {
      if (isGuestChanged(e)) onStale();
      setMessage(notebookError(e));
    } finally {
      setBusy(false);
    }
  };

  const item = (t: Tasting) => {
    const live = t.bottle.id ? byId.get(t.bottle.id) : undefined;
    return (
      <li key={t.id} className="carnet-item" data-testid="carnet-tasting">
        <div className="carnet-item-head">
          {live?.photo.thumb ? <img src={live.photo.thumb} alt="" loading="lazy" className="carnet-thumb" /> : <span className="carnet-thumb empty" aria-hidden="true" />}
          <div>
            {live ? (
              <button type="button" className="link carnet-name" onClick={() => onOpen(live.id)}>
                {t.bottle.name}
              </button>
            ) : (
              <span className="carnet-name">{t.bottle.name}</span>
            )}
            {t.bottle.state !== 'available' && <span className="badge">{STATE_LABEL[t.bottle.state]}</span>}
            <p className="carnet-rating">{t.rating ? RATING_LABELS[t.rating] : 'Dégusté · Sans évaluation'}</p>
          </div>
        </div>
        {t.flavors.length > 0 && <p className="muted">{t.flavors.map((k) => familyLabel.get(k) ?? k).join(' · ')}</p>}
        {t.comment && <p className="carnet-comment">{t.comment}</p>}
        {editing === t.id ? (
          <TastingForm
            initial={{ tasted_on: t.tastedOn, rating: t.rating, comment: t.comment ?? '', flavors: t.flavors }}
            families={families}
            submitLabel="Enregistrer"
            busy={busy}
            onCancel={() => setEditing(null)}
            onSubmit={(input) =>
              void run(async () => {
                await notebookData.update(ownerRef, t.id, input);
                setEditing(null);
                setMessage('Dégustation mise à jour.');
              })
            }
          />
        ) : (
          <div className="carnet-item-actions">
            <button className="btn" type="button" disabled={busy} onClick={() => setEditing(t.id)}>
              {t.rating ? 'Modifier' : 'Compléter mon avis'}
            </button>
            <button
              className="btn"
              type="button"
              disabled={busy}
              onClick={() => {
                if (!window.confirm(`Supprimer cette dégustation de ${t.bottle.name} ?`)) return;
                void run(async () => {
                  await notebookData.remove(ownerRef, t.id);
                  setMessage('Dégustation supprimée.');
                });
              }}
            >
              Supprimer
            </button>
          </div>
        )}
      </li>
    );
  };

  return (
    <div className="carnet-tastings">
      {data.tastings.length === 0 ? (
        <p className="muted">
          Votre carnet est vide. Sur une fiche, touchez « J’ai dégusté » pour garder le souvenir d’une bouteille, avec ou sans appréciation.
        </p>
      ) : (
        <>
          <div className="carnet-filters">
            <div className="field">
              <label htmlFor="carnet-search">Rechercher dans mon carnet</label>
              <input id="carnet-search" type="search" value={query} onChange={(e) => setQuery(e.target.value)} />
            </div>
            <div className="carnet-filter-buttons" role="group" aria-label="Filtre">
              <button type="button" className="btn" aria-pressed={!hearts} onClick={() => setHearts(false)}>
                Toutes
              </button>
              <button type="button" className="btn" aria-pressed={hearts} onClick={() => setHearts(true)}>
                Coups de cœur
              </button>
            </div>
          </div>
          {groups.length === 0 ? (
            <p className="muted">Aucune dégustation ne correspond.</p>
          ) : (
            groups.map((g) => (
              <section key={g.date} className="carnet-day" aria-label={formatDate(g.date)}>
                <h3>{formatDate(g.date)}</h3>
                <ul className="carnet-list">{g.items.map(item)}</ul>
              </section>
            ))
          )}
        </>
      )}
      {data.favorites.length > 0 && (
        <>
          <h2>Mes favoris</h2>
          <ul className="carnet-favorites">
            {data.favorites.map((f) => (
              <li key={f.id} data-testid="carnet-favorite">
                {f.bottle.id && byId.has(f.bottle.id) ? (
                  <button type="button" className="link" onClick={() => onOpen(f.bottle.id!)}>
                    {f.bottle.name}
                  </button>
                ) : (
                  <span>{f.bottle.name}</span>
                )}
                {f.bottle.state !== 'available' && <span className="badge">{STATE_LABEL[f.bottle.state]}</span>}
                <button
                  className="btn"
                  type="button"
                  disabled={busy}
                  aria-label={`Retirer ${f.bottle.name} de mes favoris`}
                  onClick={() =>
                    void run(async () => {
                      await notebookData.removeFavorite(ownerRef, f.id);
                      setMessage('Retiré de vos favoris.');
                    })
                  }
                >
                  Retirer
                </button>
              </li>
            ))}
          </ul>
        </>
      )}
      {message && (
        <p className="carnet-message" role="status">
          {message}
        </p>
      )}
    </div>
  );
}

/**
 * Mon carnet, volet identité (lot 3b) : retrouver son carnet par lien e-mail, reconnaître
 * facultativement cet appareil (empreinte, Face ID…), quitter ou effacer. La carte reste
 * consultable sans identification ; rien n'est stocké sur l'appareil hormis le cookie de session.
 */
export function Carnet({
  identity,
  onIdentity,
  data,
  onData,
  bottles,
  families,
  onOpen,
  onStale,
  onProfileChange,
}: {
  onStale: () => void;
  onProfileChange: () => void;
  identity: Identity | null;
  onIdentity: (i: Identity) => void;
  data: NotebookData | null;
  onData: (d: NotebookData) => void;
  bottles: PublicBottle[];
  families: RefItem[];
  onOpen: (id: string) => void;
}) {
  const [email, setEmail] = useState('');
  const [deviceName, setDeviceName] = useState('Mon téléphone');
  const [busy, setBusy] = useState(false);
  const [message, setMessage] = useState<string | null>(null);
  const [sent, setSent] = useState(false);
  const deviceSupported = webauthnSupported();

  const refresh = useCallback(async () => {
    try {
      const me = await notebookApi.me();
      if (me) onIdentity(me);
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
      // Un autre invité s'est connecté dans un autre onglet : on n'affiche plus que le sien.
      if (isGuestChanged(e)) onStale();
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
      {data ? (
        <Tastings ownerRef={identity.ref} data={data} bottles={bottles} families={families} onData={onData} onOpen={onOpen} onStale={onStale} />
      ) : (
        <p className="muted">Chargement de votre carnet…</p>
      )}
      <ProfileSection ownerRef={identity.ref} revision={data} onStale={onStale} onChange={onProfileChange} />
      <p>
        <a href={notebookData.exportUrl(identity.ref)} download>
          Télécharger mon carnet (JSON)
        </a>
      </p>

      <h2>Mes appareils reconnus</h2>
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
                    await notebookApi.removeDevice(identity.ref, k.id);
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
                await notebookApi.addDevice(identity.ref, deviceName.trim());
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
              const r = await notebookApi.closeOthers(identity.ref);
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
              await notebookApi.erase(identity.ref);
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
