import { useCallback, useEffect, useRef, useState, type ReactNode } from 'react';
import { HttpError } from '../shared/http';
import { Icon, type IconName } from '../shared/Icon';
import { Favorites } from './CarnetFavorites';
import { CarnetSettings, LocalSettings } from './CarnetSettings';
import { Tastings } from './CarnetTastings';
import type { CarnetNavigation, CarnetView } from './carnetView';
import { draftsAsNotebook, useDrafts } from './drafts';
import { activeEvents, eventsApi, openEvent, visitKey, type EventSummary } from './events';
import type { HistoryOf } from './history';
import { JoinTasting } from './JoinTasting';
import { notebookApi, notebookData, type Identity, type NotebookData } from './notebook';
import { localOps, remoteOps } from './notebookOps';
import { OrganisedTastings } from './OrganisedTastings';
import { unsent } from './reviews';
import { PasswordChoice } from './PasswordLogin';
import { ProfileSection } from './ProfileSection';
import { AccountAccess, type AccessMode } from './SaveDrafts';
import { ShareReview } from './ShareReview';
import type { PublicBottle, RefItem } from './types';

const TITLES: Record<Exclude<CarnetView, 'accueil'>, [string, string]> = {
  degustations: ['Mes', 'dégustations'],
  favoris: ['Mes', 'favoris'],
  profil: ['Mon profil', 'gustatif'],
  organisees: ['Dégustations', 'organisées'],
  reglages: ['', 'Réglages'],
};

/** Pages accessibles sans compte : les souvenirs de l'appareil, les dégustations qu'il a rejointes et l'installation. */
const LOCAL_VIEWS: CarnetView[] = ['degustations', 'favoris', 'organisees', 'reglages'];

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
  types,
  families,
  axes,
  onOpen,
  onStale,
  onNotice,
  onProfileChange,
  onAdvise,
  joinToken = null,
  onScanned,
  onJoined,
  savingEvent,
  onSavingEvent,
  onAttach,
  attachFailed,
  onHistory,
}: {
  onHistory: (of: HistoryOf) => void;
  nav: CarnetNavigation;
  /** Formulaire demandé depuis la carte (inscription ou connexion) ; `at` change à chaque demande. */
  access: { mode: AccessMode; at: number };
  onAttach: () => void;
  /** Dernier rattachement des souvenirs de l'appareil en échec : un nouvel essai est proposé. */
  attachFailed: boolean;
  joinToken?: string | null;
  /** QR d'une dégustation lu par la caméra : même suite que par le lien. */
  onScanned: (token: string) => void;
  onJoined: () => void;
  /** Dégustation organisée à enregistrer dès que l'invité est identifié. */
  savingEvent: string | null;
  onSavingEvent: (id: string | null) => void;
  onStale: () => void;
  /** Confirmation discrète, visible où que l'on soit dans la page. */
  onNotice: (text: string) => void;
  onProfileChange: () => void;
  /** « Me conseiller » avec son profil, pour ce type de spiritueux (vide : tous). */
  onAdvise: (type: string) => void;
  identity: Identity | null;
  onIdentity: (i: Identity) => void;
  data: NotebookData | null;
  onData: (d: NotebookData) => void;
  bottles: PublicBottle[];
  /** Types de spiritueux de la carte. */
  types: RefItem[];
  families: RefItem[];
  axes: RefItem[];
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
  const known = identity !== null;
  const ref = identity?.identified ? identity.ref : null;
  const { view, open } = nav;
  const home = () => open('accueil');
  /** « Compléter mes évaluations », depuis un bilan : ses dégustations encore sans avis. */
  const [completing, setCompleting] = useState(false);
  if (completing && view !== 'degustations' && view !== 'organisees') setCompleting(false);

  // Participations : à reprendre depuis l'accueil, ou à retrouver parmi les dégustations ; relues à chaque retour.
  const [events, setEvents] = useState<{ owner: string | null; list: EventSummary[] } | null>(null);
  const wanted = view === 'accueil' || view === 'degustations';
  useEffect(() => {
    if (!known || !wanted) return;
    let alive = true;
    (ref === null ? eventsApi.device : eventsApi.account(ref))
      .list()
      .then((r) => alive && setEvents({ owner: ref, list: r.events }))
      .catch(() => undefined);
    return () => {
      alive = false;
    };
  }, [known, ref, wanted, view]);
  const mine = events?.owner === ref ? events.list : [];
  const running = activeEvents(mine);
  const finished = mine.filter((e) => e.status === 'terminee');

  if (identity === null) {
    return (
      <p className="muted" role="status">
        Chargement…
      </p>
    );
  }

  const join = <JoinTasting onScanned={onScanned} />;
  const organised = (ownerRef: string | null) => (
    <OrganisedTastings
      key={ownerRef ?? 'appareil'}
      ownerRef={ownerRef}
      joinToken={joinToken}
      onJoined={onJoined}
      onOpen={onOpen}
      onStale={onStale}
      onNotebookChange={() => ownerRef && void notebookData.load(ownerRef).then(onData, () => undefined)}
      onIdentity={onIdentity}
      saving={savingEvent}
      onSaving={onSavingEvent}
      join={join}
      onComplete={() => {
        setCompleting(true);
        open('degustations');
      }}
    />
  );
  const shared = { bottles, onStale, onNotice };
  const openEvening = (visit: string) => {
    openEvent.set(visit);
    open('organisees');
  };
  const gear = (
    <button type="button" className="round carnet-gear" aria-label="Réglages" onClick={() => open('reglages')}>
      <Icon name="gear" className="tabbar-icon" />
    </button>
  );
  /** Rejoindre par le QR, ou reprendre ce qui est en cours sans perdre l'accès à une nouvelle dégustation. */
  const evenings = (
    <div className="carnet-evenings" data-testid="carnet-rejoindre">
      {running.length > 1 && <p className="muted small">Reprendre ma dégustation :</p>}
      {running.map((e) => (
        <button key={visitKey(e)} type="button" className="btn btn-primary" onClick={() => openEvening(visitKey(e))}>
          {(e.invited || running.length === 1) && <span>{e.invited ? 'Ouvrir mon invitation' : 'Reprendre ma dégustation'}</span>}
          <span className="small">{e.title}</span>
        </button>
      ))}
      <JoinTasting onScanned={onScanned} label={running.length > 0 ? 'Rejoindre une autre dégustation' : undefined} />
    </div>
  );
  const heading = (
    <div className="hero carnet-hero">
      <h1 id="carnet-titre" className="card-title">
        Mon <span>carnet</span>
      </h1>
      {gear}
    </div>
  );

  /** Sans bouteille au carnet, une soirée terminée est annoncée à sa place, jamais ajoutée au compte. */
  const tastingsHint = (n: number) => (n === 0 && finished.length > 0 ? count(finished.length, 'soirée') : count(n, 'dégustation'));

  if (!identity.identified) {
    const local = draftsAsNotebook(drafts, bottles);
    if (LOCAL_VIEWS.includes(view) && view !== 'accueil') {
      return (
        <Page key={view} view={view} onBack={home}>
          {view === 'reglages' ? (
            <LocalSettings />
          ) : view === 'organisees' ? (
            organised(null)
          ) : (
            <div data-testid="carnet-local">
              <p className="muted">Gardé dans ce navigateur seulement : effacer ses données supprime ces souvenirs.</p>
              {view === 'favoris' ? (
                <Favorites ops={localOps} data={local} onOpen={onOpen} {...shared} />
              ) : (
                <Tastings
                  ops={localOps}
                  data={local}
                  visits={finished}
                  onEvent={openEvening}
                  families={families} axes={axes}
                  onHistory={onHistory}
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
        <ul className="tiles tiles-main" aria-label="Mon carnet">
          {(hasDrafts || finished.length > 0) && <Tile icon="glass" label="Mes dégustations" hint={tastingsHint(drafts.tastings.length)} onClick={() => open('degustations')} />}
          {hasDrafts && <Tile icon="heart" label="Mes favoris" hint={count(drafts.favorites.length, 'favori')} onClick={() => open('favoris')} />}
        </ul>
        {evenings}
        <h2 id="carnet-sauvegarder">{hasDrafts ? 'Sauvegarder mes dégustations' : 'Créer ou retrouver mon carnet'}</h2>
        <p>Retrouve tes dégustations sur tous tes appareils. C’est facultatif.</p>
        <AccountAccess key={access.at} initial={access.mode} idPrefix="carnet" onIdentity={onIdentity} />
        <p className="muted carnet-note">Ton adresse sert uniquement à retrouver ton carnet. Elle n’est ni transmise ni utilisée pour de la publicité.</p>
      </section>
    );
  }

  if (view !== 'accueil') {
    return (
      <Page key={view} view={view} onBack={home}>
        {view === 'reglages' && <CarnetSettings identity={identity} onIdentity={onIdentity} onStale={onStale} onNotice={onNotice} />}
        {view === 'profil' && <ProfileSection ownerRef={identity.ref} types={types} axes={axes} revision={data} onAdvise={onAdvise} onStale={onStale} onChange={onProfileChange} />}
        {view === 'organisees' && organised(identity.ref)}
        {(view === 'degustations' || view === 'favoris') &&
          (data === null ? (
            <p className="muted" role="status">
              Chargement de ton carnet…
            </p>
          ) : view === 'favoris' ? (
            <Favorites ops={remoteOps(identity.ref, onData)} data={data} onOpen={onOpen} {...shared} />
          ) : (
            <Tastings ops={remoteOps(identity.ref, onData)} data={data} families={families} axes={axes} pendingFirst={completing} visits={finished} onEvent={openEvening} onHistory={onHistory} onOpen={onOpen} {...shared} />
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
          {drafts.tastings.some(unsent)
            ? 'Des évaluations de cet appareil n’ont pas encore pu être envoyées à tes hôtes, sans ton nom. Elles rejoindront ensuite ton carnet.'
            : 'Des souvenirs de cet appareil attendent encore de rejoindre ton carnet.'}{' '}
          <button type="button" className="link" onClick={onAttach}>
            Réessayer
          </button>
        </p>
      )}
      {identity.canSetPassword && !identity.hasPassword && (
        <div className="carnet-password-first">
          <h2>Choisis ton mot de passe</h2>
          <p className="muted">La prochaine fois, ton adresse e-mail et ce mot de passe suffiront pour retrouver ton carnet.</p>
          <PasswordChoice identity={identity} onIdentity={onIdentity} onStale={onStale} onSaved={onNotice} />
        </div>
      )}
      <ul className="tiles tiles-main" aria-label="Mon carnet">
        <Tile icon="glass" label="Mes dégustations" hint={data ? tastingsHint(data.tastings.length) : undefined} onClick={() => open('degustations')} />
        <Tile icon="heart" label="Mes favoris" hint={data ? count(data.favorites.length, 'favori') : undefined} onClick={() => open('favoris')} />
        <Tile icon="radar" label="Mon profil gustatif" hint="Goûts et arômes" onClick={() => open('profil')} />
      </ul>
      {evenings}
    </section>
  );
}
