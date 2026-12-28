import { useCallback, useEffect, useRef, useState, type ReactNode } from 'react';
import { createPortal } from 'react-dom';
import { HttpError } from '../shared/http';
import { Icon, type IconName } from '../shared/Icon';
import { Favorites } from './CarnetFavorites';
import { CarnetSettings, LocalSettings } from './CarnetSettings';
import { Tastings } from './CarnetTastings';
import type { CarnetNavigation, CarnetView } from './carnetView';
import { draftsAsNotebook, useDrafts } from './drafts';
import { eventsApi, eventTokenFromLink } from './events';
import { notebookApi, notebookData, type Identity, type NotebookData } from './notebook';
import { localOps, remoteOps } from './notebookOps';
import { OrganisedTastings } from './OrganisedTastings';
import { PasswordChoice } from './PasswordLogin';
import { ProfileSection } from './ProfileSection';
import { ConfirmEmail } from './ConfirmEmail';
import { AccountAccess, type AccessMode } from './SaveDrafts';
import { Scanner } from './Scanner';
import { ShareReview } from './ShareReview';
import type { PublicBottle, RefItem } from './types';

const LINK_MINUTES = 15;

const TITLES: Record<Exclude<CarnetView, 'accueil'>, [string, string]> = {
  degustations: ['Mes', 'dégustations'],
  favoris: ['Mes', 'favoris'],
  profil: ['Mon profil', 'gustatif'],
  organisees: ['Dégustations', 'organisées'],
  reglages: ['', 'Réglages'],
};

/** Pages accessibles sans compte : les souvenirs de l'appareil et l'installation. */
const LOCAL_VIEWS: CarnetView[] = ['degustations', 'favoris', 'reglages'];

function Tile({ icon, label, hint, onClick }: { icon: IconName; label: string; hint?: string; onClick: () => void }) {
  return (
    <li>
      <button type="button" className="tile" onClick={onClick}>
        <Icon name={icon} />
        <span className="tile-label">{label}</span>
        {hint && <span className="tile-hint">{hint}</span>}
      </button>
    </li>
  );
}

const count = (n: number, one: string, many = `${one}s`) => (n === 0 ? `Aucun${one === 'favori' ? '' : 'e'} ${one}` : `${n} ${n > 1 ? many : one}`);

/** Page du carnet : retour, titre au style de la carte, puis le contenu. */
function Page({ view, onBack, children }: { view: Exclude<CarnetView, 'accueil'>; onBack: () => void; children: ReactNode }) {
  const title = useRef<HTMLHeadingElement>(null);
  useEffect(() => {
    window.scrollTo({ top: 0 });
    title.current?.focus({ preventScroll: true });
  }, []);
  const [before, gold] = TITLES[view];
  return (
    <section className="carnet carnet-page" aria-labelledby="carnet-titre" data-testid={`carnet-page-${view}`}>
      <button type="button" className="link carnet-back" onClick={onBack}>
        ← Retour
      </button>
      <h1 id="carnet-titre" className="card-title" ref={title} tabIndex={-1}>
        {before} <span>{gold}</span>
      </h1>
      {children}
    </section>
  );
}

/**
 * Mon carnet (décision 0057) : accueil en tuiles, une page par usage, réglages à part. La carte reste consultable sans
 * identification ; sans compte, les dégustations restent sur l'appareil (décision 0056).
 */
export function Carnet({
  nav,
  access,
  identity,
  onIdentity,
  data,
  onData,
  bottles,
  families,
  onOpen,
  onStale,
  onNotice,
  onProfileChange,
  joinToken = null,
  onScanned,
  onJoined = () => {},
  onAttach,
  attachFailed,
}: {
  nav: CarnetNavigation;
  /** Formulaire demandé depuis la carte (inscription ou connexion) ; `at` change à chaque demande. */
  access: { mode: AccessMode; at: number };
  onAttach: () => void;
  /** Dernier rattachement des souvenirs de l'appareil en échec : un nouvel essai est proposé. */
  attachFailed: boolean;
  joinToken?: string | null;
  /** QR d'une dégustation lu par la caméra : même suite que par le lien. */
  onScanned: (token: string) => void;
  onJoined?: () => void;
  onStale: () => void;
  /** Confirmation discrète, visible où que l'on soit dans la page. */
  onNotice: (text: string) => void;
  onProfileChange: () => void;
  identity: Identity | null;
  onIdentity: (i: Identity) => void;
  data: NotebookData | null;
  onData: (d: NotebookData) => void;
  bottles: PublicBottle[];
  families: RefItem[];
  onOpen: (id: string, ids?: string[]) => void;
}) {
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
  const ref = identity?.identified ? identity.ref : null;
  const { view, open } = nav;
  const home = () => open('accueil');

  // Participations : compteur de l'accueil, relu à chaque retour ; absent s'il n'a pas pu être lu.
  const [events, setEvents] = useState<{ owner: string; count: number } | null>(null);
  const [scanning, setScanning] = useState(false);
  const atHome = view === 'accueil';
  useEffect(() => {
    if (ref === null || !atHome) return;
    let alive = true;
    eventsApi
      .list(ref)
      .then((r) => alive && setEvents({ owner: ref, count: r.events.length }))
      .catch(() => undefined);
    return () => {
      alive = false;
    };
  }, [ref, atHome]);

  if (identity === null) {
    return (
      <p className="muted" role="status">
        Chargement…
      </p>
    );
  }

  const join = (
    <>
      <button type="button" className="btn carnet-join" onClick={() => setScanning(true)}>
        <Icon name="qr" className="tabbar-icon" />
        Rejoindre une dégustation
      </button>
      {scanning &&
        createPortal(
          <Scanner
            title="Rejoindre une dégustation"
            wrong="Ce QR code n’est pas celui d’une dégustation."
            read={eventTokenFromLink}
            onToken={(token) => {
              setScanning(false);
              onScanned(token);
            }}
            onClose={() => setScanning(false)}
          />,
          document.body,
        )}
    </>
  );
  const shared = { bottles, onStale, onNotice };
  const gear = (
    <button type="button" className="round carnet-gear" aria-label="Réglages" onClick={() => open('reglages')}>
      <Icon name="gear" className="tabbar-icon" />
    </button>
  );
  const heading = (
    <div className="hero carnet-hero">
      <h1 id="carnet-titre" className="card-title">
        Mon <span>carnet</span>
      </h1>
      {gear}
    </div>
  );

  if (!identity.identified) {
    const local = draftsAsNotebook(drafts, bottles);
    if (LOCAL_VIEWS.includes(view) && view !== 'accueil') {
      return (
        <Page key={view} view={view} onBack={home}>
          {view === 'reglages' ? (
            <LocalSettings />
          ) : (
            <div data-testid="carnet-local">
              <p className="muted">Gardé dans ce navigateur seulement : effacer ses données supprime ces souvenirs.</p>
              {view === 'favoris' ? (
                <Favorites ops={localOps} data={local} onOpen={onOpen} {...shared} />
              ) : (
                <Tastings
                  ops={localOps}
                  data={local}
                  families={families}
                  onOpen={onOpen}
                  {...shared}
                  footer={(t) => {
                    const draft = drafts.tastings.find((d) => d.key === t.id);
                    return draft && <ShareReview draft={draft} />;
                  }}
                />
              )}
            </div>
          )}
        </Page>
      );
    }
    return (
      <section className="carnet" aria-labelledby="carnet-titre">
        {heading}
        {joinToken && (
          <p className="notice" role="status" data-testid="rejoindre-identification">
            Identifie-toi pour rejoindre la dégustation : tes appréciations seront gardées dans ton carnet.
          </p>
        )}
        {hasDrafts && (
          <ul className="tiles tiles-main" aria-label="Mon carnet">
            <Tile icon="glass" label="Mes dégustations" hint={count(drafts.tastings.length, 'dégustation')} onClick={() => open('degustations')} />
            <Tile icon="heart" label="Mes favoris" hint={count(drafts.favorites.length, 'favori')} onClick={() => open('favoris')} />
          </ul>
        )}
        <h2 id="carnet-sauvegarder">{hasDrafts ? 'Sauvegarder mes dégustations' : 'Créer ou retrouver mon carnet'}</h2>
        <p>Retrouve tes dégustations sur tous tes appareils. C’est facultatif.</p>
        <AccountAccess key={access.at} initial={access.mode} idPrefix="carnet" linkMinutes={LINK_MINUTES} onIdentity={onIdentity} />
        {join}
        <p className="muted carnet-note">Ton adresse sert uniquement à retrouver ton carnet. Elle n’est ni transmise ni utilisée pour de la publicité.</p>
      </section>
    );
  }

  if (view !== 'accueil') {
    return (
      <Page key={view} view={view} onBack={home}>
        {view === 'reglages' && <CarnetSettings identity={identity} onIdentity={onIdentity} onStale={onStale} onNotice={onNotice} />}
        {view === 'profil' && <ProfileSection ownerRef={identity.ref} revision={data} onStale={onStale} onChange={onProfileChange} />}
        {view === 'organisees' && (
          <OrganisedTastings
            key={identity.ref}
            ownerRef={identity.ref}
            joinToken={joinToken}
            onJoined={onJoined}
            onOpen={onOpen}
            onStale={onStale}
            onNotebookChange={() => void notebookData.load(identity.ref).then(onData, () => undefined)}
            join={join}
          />
        )}
        {(view === 'degustations' || view === 'favoris') &&
          (data === null ? (
            <p className="muted" role="status">
              Chargement de ton carnet…
            </p>
          ) : view === 'favoris' ? (
            <Favorites ops={remoteOps(identity.ref, onData)} data={data} onOpen={onOpen} {...shared} />
          ) : (
            <Tastings ops={remoteOps(identity.ref, onData)} data={data} families={families} onOpen={onOpen} {...shared} />
          ))}
      </Page>
    );
  }

  return (
    <section className="carnet" aria-labelledby="carnet-titre">
      {heading}
      <p role="status" className="carnet-who">
        {identity.firstName ? `Bonjour ${identity.firstName}` : `Carnet de ${identity.email}`}
      </p>
      {hasDrafts && attachFailed && (
        <p className="notice" role="status">
          Des souvenirs de cet appareil attendent encore de rejoindre ton carnet.{' '}
          <button type="button" className="link" onClick={onAttach}>
            Réessayer
          </button>
        </p>
      )}
      {!identity.emailVerified && <ConfirmEmail ownerRef={identity.ref} minutes={LINK_MINUTES} onStale={onStale} />}
      {identity.canSetPassword && !identity.hasPassword && (
        <div className="carnet-password-first">
          {identity.restarted && (
            <p data-testid="carnet-reparti">
              Un carnet existait à ton adresse sans qu’elle ait été confirmée. Pour protéger ce qu’il contenait, il a été effacé : celui-ci est vide.
            </p>
          )}
          <h2>Choisis ton mot de passe</h2>
          <p className="muted">La prochaine fois, ton adresse e-mail et ce mot de passe suffiront pour retrouver ton carnet.</p>
          <PasswordChoice identity={identity} onIdentity={onIdentity} onStale={onStale} onSaved={onNotice} />
        </div>
      )}
      <ul className="tiles tiles-main" aria-label="Mon carnet">
        <Tile icon="glass" label="Mes dégustations" hint={data ? count(data.tastings.length, 'dégustation') : undefined} onClick={() => open('degustations')} />
        <Tile icon="heart" label="Mes favoris" hint={data ? count(data.favorites.length, 'favori') : undefined} onClick={() => open('favoris')} />
        <Tile icon="radar" label="Mon profil gustatif" hint="Goûts et arômes" onClick={() => open('profil')} />
        <Tile
          icon="event"
          label="Mes dégustations organisées"
          hint={events?.owner === identity.ref ? count(events.count, 'participation') : undefined}
          onClick={() => open('organisees')}
        />
      </ul>
      {join}
    </section>
  );
}
