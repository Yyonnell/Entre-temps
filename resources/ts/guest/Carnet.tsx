import { useCallback, useEffect, useRef, useState, type ReactNode } from 'react';
import { HttpError } from '../shared/http';
import { CHARLES } from '../shared/charles';
import { Icon, type IconName } from '../shared/Icon';
import { CarnetSettings, LocalSettings } from './CarnetSettings';
import { Tastings } from './CarnetTastings';
import type { CarnetNavigation, CarnetView } from './carnetView';
import { draftsAsNotebook, useDrafts } from './drafts';
import { activeEvents, eventsApi, openEvent, visitKey, type EventSummary } from './events';
import { EveningWindow } from './EveningWindow';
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
  profil: ['Mon profil', 'gustatif'],
  reglages: ['Mes', 'paramètres'],
};

/** Pages accessibles sans compte : les souvenirs de l'appareil et l'installation. */
const LOCAL_VIEWS: CarnetView[] = ['degustations', 'reglages'];

function Entry({ icon, label, hint, onClick }: { icon: IconName; label: string; hint?: string; onClick: () => void }) {
  return (
    <li>
      <button type="button" className="entry" onClick={onClick}>
        <Icon name={icon} />
        <span className="entry-text">
          <strong>{label}</strong>
          {hint && <span className="muted">{hint}</span>}
        </span>
        <span className="chevron" aria-hidden="true">
          ›
        </span>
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
        ‹ Mon carnet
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
  onFavorites,
  covered,
}: {
  /** Une fiche est ouverte par-dessus le carnet. */
  covered: boolean;
  /** Fiche d'une bouteille, sur ses évaluations. */
  onHistory: (bottle: string) => void;
  /** La carte, réduite à ses favoris. */
  onFavorites: () => void;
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
  const { view, open, evening, openEvening: showEvening, closeEvening } = nav;
  const home = () => open('accueil');
  /** « Compléter mes évaluations », depuis un bilan : ses dégustations encore sans avis. */
  const [completing, setCompleting] = useState(false);
  if (completing && view !== 'degustations' && !evening) setCompleting(false);
  // Fenêtre fermée, par son bouton ou par le retour du téléphone : elle ne se rouvre pas au prochain chargement.
  useEffect(() => {
    if (!evening) openEvent.set(null);
  }, [evening]);

  // Participations : à reprendre depuis l'accueil, ou à retrouver parmi les dégustations ; relues à chaque retour.
  const [events, setEvents] = useState<{ owner: string | null; list: EventSummary[] } | null>(null);
  const wanted = !evening && (view === 'accueil' || view === 'degustations');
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

  /** La dégustation organisée, au-dessus de la page où l'on était. */
  const withEvening = (page: ReactNode) => (
    <>
      <div inert={evening}>{page}</div>
      {evening && (
        <EveningWindow back={view === 'degustations' ? 'Mes dégustations' : 'Mon carnet'} covered={covered} onClose={closeEvening}>
          <OrganisedTastings
            key={ref ?? 'appareil'}
            ownerRef={ref}
            joinToken={joinToken}
            onJoined={onJoined}
            onOpen={onOpen}
            onStale={onStale}
            onNotebookChange={() => ref && void notebookData.load(ref).then(onData, () => undefined)}
            onIdentity={onIdentity}
            saving={savingEvent}
            onSaving={onSavingEvent}
            onComplete={() => {
              setCompleting(true);
              if (view === 'degustations') closeEvening();
              else open('degustations');
            }}
          />
        </EveningWindow>
      )}
    </>
  );
  const shared = { bottles, onStale, onNotice };
  const openEvening = (visit: string) => {
    openEvent.set(visit);
    showEvening();
  };
  const gear = (
    <button type="button" className="round carnet-gear" aria-label="Mes paramètres" onClick={() => open('reglages')}>
      <Icon name="gear" className="tabbar-icon" />
    </button>
  );
  /** Ce qui est en cours passe avant tout le reste. */
  const current = running.length > 0 && (
    <ul className="carnet-now" aria-label="En cours">
      {running.map((e) => (
        <li key={visitKey(e)} className="amber-card">
          <span className="kicker">{e.invited ? 'Invitation' : 'Dégustation en cours'}</span>
          <strong>{e.title}</strong>
          <button type="button" className="btn btn-primary" onClick={() => openEvening(visitKey(e))}>
            {e.invited ? 'Ouvrir mon invitation' : 'Reprendre ma dégustation'}
          </button>
        </li>
      ))}
    </ul>
  );
  const scan = (
    <div className="carnet-evenings" data-testid="carnet-rejoindre">
      <JoinTasting onScanned={onScanned} label="Scanner le QR d’une dégustation" />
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
      return withEvening(
        <Page key={view} view={view} onBack={home}>
          {view === 'reglages' ? (
            <LocalSettings device />
          ) : (
            <div data-testid="carnet-local">
              <p className="muted">Gardé dans ce navigateur seulement : effacer ses données supprime ces souvenirs.</p>
              <Tastings
                  key={completing ? 'a-evaluer' : 'toutes'}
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
            </div>
          )}
        </Page>
      );
    }
    return withEvening(
      <section className="carnet" aria-labelledby="carnet-titre">
        {heading}
        {current}
        {(hasDrafts || finished.length > 0) && (
          <>
            <p className="muted carnet-device">Sur cet appareil</p>
            <ul className="entry-list" aria-label="Mon carnet">
              <Entry icon="glass" label="Mes dégustations" hint={tastingsHint(drafts.tastings.length)} onClick={() => open('degustations')} />
              {hasDrafts && <Entry icon="heart" label="Mes favoris" hint={count(drafts.favorites.length, 'favori')} onClick={onFavorites} />}
            </ul>
          </>
        )}
        <div className="card-block">
          <h2 id="carnet-sauvegarder">{hasDrafts ? 'Sauvegarder mes dégustations' : 'Créer ou retrouver mon carnet'}</h2>
          <p className="muted">Avec ton carnet, enrichis ton profil gustatif pour recevoir des conseils personnalisés de {CHARLES} et retrouve à tout moment tes dégustations et tes favoris.</p>
          <AccountAccess key={access.at} initial={access.mode} idPrefix="carnet" onIdentity={onIdentity} />
        </div>
        {scan}
      </section>
    );
  }

  if (view !== 'accueil') {
    return withEvening(
      <Page key={view} view={view} onBack={home}>
        {view === 'reglages' && <CarnetSettings identity={identity} onIdentity={onIdentity} onStale={onStale} onNotice={onNotice} />}
        {view === 'profil' && <ProfileSection ownerRef={identity.ref} types={types} axes={axes} revision={data} onAdvise={onAdvise} onStale={onStale} onChange={onProfileChange} />}
        {view === 'degustations' &&
          (data === null ? (
            <p className="muted" role="status">
              Chargement de ton carnet…
            </p>
          ) : (
            <Tastings key={completing ? 'a-evaluer' : 'toutes'} ops={remoteOps(identity.ref, onData)} data={data} families={families} axes={axes} pendingFirst={completing} visits={finished} onEvent={openEvening} onHistory={onHistory} onOpen={onOpen} {...shared} />
          ))}
      </Page>
    );
  }

  return withEvening(
    <section className="carnet" aria-labelledby="carnet-titre">
      {heading}
      <p role="status" className="carnet-who">
        {identity.firstName ? `Bonjour ${identity.firstName}` : `Carnet de ${identity.email}`}
      </p>
      {current}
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
      <ul className="entry-list" aria-label="Mon carnet">
        <Entry icon="glass" label="Mes dégustations" hint={data ? tastingsHint(data.tastings.length) : undefined} onClick={() => open('degustations')} />
        <Entry icon="heart" label="Mes favoris" hint={data ? count(data.favorites.length, 'favori') : undefined} onClick={onFavorites} />
        <Entry icon="radar" label="Mon profil gustatif" hint="Goûts et arômes" onClick={() => open('profil')} />
      </ul>
      {scan}
    </section>
  );
}
