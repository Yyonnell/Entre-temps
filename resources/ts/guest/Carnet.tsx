import { useCallback, useEffect, useMemo, useState, type ReactNode } from 'react';
import { HttpError } from '../shared/http';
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
  type TastingInput,
  anonymousApi,
} from './notebook';
import { OrganisedTastings } from './OrganisedTastings';
import { draftsAsNotebook, dropDraft, getDrafts, patchDraft, setDraftFavorite, useDrafts } from './drafts';
import { PasswordChoice } from './PasswordLogin';
import { AccountAccess } from './SaveDrafts';
import { ShareReview, withdrawReview } from './ShareReview';
import { ProfileSection } from './ProfileSection';
import { TastingForm } from './TastingForm';
import type { PublicBottle, RefItem } from './types';

const LINK_MINUTES = 15;

const formatDate = (iso: string) => new Date(`${iso}T12:00:00`).toLocaleDateString('fr-CH', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' });

const STATE_LABEL = { finished: 'Terminée', removed: 'Plus à la carte' } as const;

/** Écritures d'un carnet : sur le serveur (invité identifié) ou sur l'appareil (sans compte). */
interface NotebookOps {
  update: (id: string, input: TastingInput) => Promise<unknown>;
  remove: (id: string) => Promise<unknown>;
  removeFavorite: (id: string) => Promise<unknown>;
  reload: () => Promise<void>;
}

const remoteOps = (ref: string, onData: (d: NotebookData) => void): NotebookOps => ({
  update: (id, input) => notebookData.update(ref, id, input),
  remove: (id) => notebookData.remove(ref, id),
  removeFavorite: (id) => notebookData.removeFavorite(ref, id),
  reload: async () => onData(await notebookData.load(ref)),
});

/** Sur l'appareil : un avis déjà transmis est d'abord mis à jour ou retiré chez les hôtes ; en cas d'échec, rien ne change. */
const localOps: NotebookOps = {
  update: async (id, input) => {
    const draft = getDrafts().tastings.find((t) => t.key === id);
    if (draft?.sent && draft.secret) await anonymousApi.update(id, draft.secret, input);
    patchDraft(id, input);
  },
  remove: async (id) => {
    const draft = getDrafts().tastings.find((t) => t.key === id);
    if (draft) await withdrawReview(draft);
    dropDraft(id);
  },
  removeFavorite: async (id) => void setDraftFavorite(id, '', false),
  reload: async () => undefined,
};

/** Dégustations de l'invité (lot 3c) : chronologie par date, recherche, coups de cœur, compléter, modifier, supprimer. */
function Tastings({
  ops,
  data,
  bottles,
  families,
  onOpen,
  onStale,
  footer,
}: {
  ops: NotebookOps;
  onStale: () => void;
  /** Complément par dégustation (transmission anonyme, sans compte). */
  footer?: (t: Tasting) => ReactNode;
  data: NotebookData;
  bottles: PublicBottle[];
  families: RefItem[];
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
      await ops.reload();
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
        {t.sharedAnonymously && <p className="muted">Avis envoyé anonymement : tes hôtes ne savent pas qu’il vient de toi.</p>}
        {t.isPrivate && !t.sharedAnonymously && <p className="muted">Privé : tes hôtes ne le voient pas.</p>}
        {footer?.(t)}
        {editing === t.id ? (
          <TastingForm
            initial={{ tasted_on: t.tastedOn, rating: t.rating, comment: t.comment ?? '', flavors: t.flavors }}
            families={families}
            submitLabel="Enregistrer"
            busy={busy}
            onCancel={() => setEditing(null)}
            onSubmit={(input) =>
              void run(async () => {
                await ops.update(t.id, input);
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
                  await ops.remove(t.id);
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
          Ton carnet est vide. Sur une fiche, touche « J’ai dégusté » pour garder le souvenir d’une bouteille, avec ou sans appréciation.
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
                {f.isPrivate && <span className="badge">Privé</span>}
                <button
                  className="btn"
                  type="button"
                  disabled={busy}
                  aria-label={`Retirer ${f.bottle.name} de mes favoris`}
                  onClick={() =>
                    void run(async () => {
                      await ops.removeFavorite(f.id);
                      setMessage('Retiré de tes favoris.');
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
 * consultable sans identification ; sans compte, les dégustations restent sur l'appareil (décision 0056).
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
  joinToken = null,
  onJoined = () => {},
  onAttach,
  attachFailed,
}: {
  onAttach: () => void;
  /** Dernier rattachement des souvenirs de l'appareil en échec : un nouvel essai est proposé. */
  attachFailed: boolean;
  joinToken?: string | null;
  onJoined?: () => void;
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
  const [busy, setBusy] = useState(false);
  const [message, setMessage] = useState<string | null>(null);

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

  const drafts = useDrafts();
  const hasDrafts = drafts.tastings.length > 0 || drafts.favorites.length > 0;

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
        {joinToken && (
          <p className="notice" role="status" data-testid="rejoindre-identification">
            Identifie-toi pour rejoindre la dégustation : tes appréciations seront gardées dans ton carnet.
          </p>
        )}
        {hasDrafts && (
          <div data-testid="carnet-local">
            <p className="muted">Gardé dans ce navigateur seulement : effacer ses données supprime ces souvenirs.</p>
            <Tastings
              ops={localOps}
              data={draftsAsNotebook(drafts, bottles)}
              bottles={bottles}
              families={families}
              onOpen={onOpen}
              onStale={onStale}
              footer={(t) => {
                const draft = drafts.tastings.find((d) => d.key === t.id);
                return draft && <ShareReview draft={draft} />;
              }}
            />
          </div>
        )}
        <h2 id="carnet-sauvegarder">{hasDrafts ? 'Sauvegarder mes dégustations' : 'Créer ou retrouver mon carnet'}</h2>
        <p>
          Retrouve tes dégustations sur tous tes appareils. C’est facultatif : la carte, « J’ai dégusté » et les favoris marchent sans compte.
        </p>
        <AccountAccess idPrefix="carnet" linkMinutes={LINK_MINUTES} onIdentity={onIdentity} />
        <p className="muted carnet-note">Ton adresse sert uniquement à retrouver ton carnet. Aucune publicité, aucun partage.</p>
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
        Carnet de {identity.firstName ? `${identity.firstName} (${identity.email})` : identity.email}
      </p>
      {hasDrafts && attachFailed && (
        <p className="notice" role="status">
          Des souvenirs de cet appareil attendent encore de rejoindre ton carnet.{' '}
          <button type="button" className="link" onClick={onAttach}>
            Réessayer
          </button>
        </p>
      )}
      {identity.canSetPassword && !identity.hasPassword && (
        <div className="carnet-password-first">
          <h2>Choisis ton mot de passe</h2>
          <p className="muted">La prochaine fois, ton adresse e-mail et ce mot de passe suffiront pour retrouver ton carnet.</p>
          <PasswordChoice identity={identity} onIdentity={onIdentity} onStale={onStale} onSaved={setMessage} />
        </div>
      )}
      {data ? (
        <Tastings ops={remoteOps(identity.ref, onData)} data={data} bottles={bottles} families={families} onOpen={onOpen} onStale={onStale} />
      ) : (
        <p className="muted">Chargement de ton carnet…</p>
      )}
      <OrganisedTastings
        key={identity.ref}
        ownerRef={identity.ref}
        joinToken={joinToken}
        onJoined={onJoined}
        onOpen={onOpen}
        onStale={onStale}
        onNotebookChange={() => void notebookData.load(identity.ref).then(onData, () => undefined)}
      />
      <ProfileSection ownerRef={identity.ref} revision={data} onStale={onStale} onChange={onProfileChange} />
      <p>
        <a href={notebookData.exportUrl(identity.ref)} download>
          Télécharger mon carnet (JSON)
        </a>
      </p>

      {(identity.hasPassword || !identity.canSetPassword) && (
        <>
          <h2>Mon mot de passe</h2>
          {identity.hasPassword ? (
            <PasswordChoice identity={identity} onIdentity={onIdentity} onStale={onStale} onSaved={setMessage} />
          ) : (
            <p className="muted">Pas encore de mot de passe : demande un lien par e-mail depuis l’écran de connexion pour en choisir un.</p>
          )}
        </>
      )}

      <h2>Confidentialité</h2>
      <p className="muted" data-testid="carnet-visible-hotes">
        Les hôtes voient ton prénom, ton adresse e-mail, les dégustations, avis et favoris que tu enregistres ici, et ton profil gustatif seulement si tu l’actives. Les
        autres invités ne voient rien de ton carnet, et ce que tu consultes sur la carte n’est pas suivi. Ce que tu avais gardé sur ton appareil
        avant de te connecter reste privé, et un avis envoyé anonymement le reste.
      </p>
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
            if (!window.confirm('Effacer ton carnet ? Ton adresse, ton mot de passe et tes dégustations seront supprimés définitivement.')) return;
            void run(async () => {
              await notebookApi.erase(identity.ref);
              onIdentity({ identified: false });
              setMessage('Ton carnet et ton adresse ont été effacés.');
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
