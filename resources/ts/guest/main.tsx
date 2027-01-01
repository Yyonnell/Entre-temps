import { StrictMode, useCallback, useEffect, useLayoutEffect, useMemo, useRef, useState } from 'react';
import { createRoot } from 'react-dom/client';
import logo from '../../images/marque/logo-horizontal-C.svg';
import { HttpError, requestJson } from '../shared/http';
import { Icon, type IconName } from '../shared/Icon';
import { captureInstallPrompt } from '../shared/install';
import { extractAccessToken, extractNotebookToken } from './access';
import { eventsApi, extractEventToken, openEvent } from './events';
import { JoinTasting } from './JoinTasting';
import { OrganisedTastings } from './OrganisedTastings';
import { arbitrate } from './gate';
import { affinity, similar } from './affinity';
import { targetLevels, type Level } from './advisor';
import { AffinitySection, SimilarSection } from './FicheLinks';
import { Carnet } from './Carnet';
import { notebookApi, notebookData, type Identity, type NotebookData } from './notebook';
import { attachDrafts, getDrafts, useDrafts } from './drafts';
import { sendWaiting, unsent } from './reviews';
import { NotebookZone } from './NotebookZone';
import { isStandalone } from '../shared/install';
import { AccountBanner, InstallBanner, ResumeAccess } from './Proposals';
import { draftsAsNotebook } from './drafts';
import { summarize } from './history';
import { localOps, remoteOps, STATE_LABEL, useNotebookRun } from './notebookOps';
import { SaveBanner, type AccessMode } from './SaveDrafts';
import { Advisor, type AdvisorGate } from './Advisor';
import { EMPTY_PREFS, type AdvisorPrefs } from './advisor';
import { CardView, Photo, type MyCard, type Scope } from './CardView';
import { useCarnetView } from './carnetView';
import { Compare } from './Compare';
import { clearSelection, loadSelection, MAX_COMPARE, saveSelection, toggleSelected } from './compare';
import { Fiche } from './Fiche';
import { ficheFromUrl } from './navigation';
import { clearDeviceData, pushRecent } from './prefs';
import type { Catalog } from './types';
import { unfinished } from './unfinished';

type State =
  | { kind: 'loading' }
  | { kind: 'denied' }
  | { kind: 'expired' }
  | { kind: 'error' }
  | { kind: 'ready'; catalog: Catalog };

/** Revalidation périodique tant que la carte est au premier plan. */
const REFRESH_MS = 10 * 60 * 1000;
/** « Me conseiller » affiché : la pause d'une dégustation à l'aveugle est revérifiée plus souvent (revue de la PR 59). */
const ADVISOR_CHECK_MS = 60 * 1000;
/** « Me conseiller » affiché : délai laissé à une vérification périodique avant de retirer les suggestions. */
const ADVISOR_GRACE_MS = 3 * 1000;

/** Mon carnet (lot 3b) : visible seulement si l'administration l'a activé (GUEST_NOTEBOOK). */
const NOTEBOOK_ENABLED = document.getElementById('carte')?.dataset.carnet === '1';

/** Résultat de l'ouverture d'un lien Mon carnet présent dans l'URL, lu une fois par l'application. */
let notebookLink: { identity: Identity } | 'invalid' | 'host' | null = null;

/** Jeton d'un lien de dégustation organisée (lot 6e-2), lu une fois puis gardé en mémoire seulement. */
let eventToken: string | null = null;

async function openSessionFromFragment(): Promise<void> {
  const token = extractAccessToken(window.location.hash);
  const notebookToken = NOTEBOOK_ENABLED ? extractNotebookToken(window.location.hash) : null;
  eventToken = NOTEBOOK_ENABLED ? extractEventToken(window.location.hash) : null;
  if (window.location.hash) {
    // Le jeton disparaît de la barre d'adresse et de l'historique.
    history.replaceState(null, '', window.location.pathname + window.location.search);
  }
  if (notebookToken) {
    // Indépendant de l'accès à la carte : le carnet peut être reconnu sur un nouvel appareil
    // avant que la carte n'y soit ouverte avec son propre lien.
    try {
      notebookLink = { identity: await notebookApi.consume(notebookToken) };
    } catch (e) {
      notebookLink = e instanceof HttpError && e.code === 'ask_host' ? 'host' : 'invalid';
    }
  }
  cardToken = token;
  await enterCard();
}

/** Jeton de la carte tant que le serveur n'a pas répondu : « Réessayer » le renvoie. En mémoire seulement, oublié dès la réponse. */
let cardToken: string | null = null;
async function enterCard(): Promise<void> {
  const token = cardToken;
  if (!token) return;
  try {
    await requestJson('POST', '/api/card/session', { token });
    cardToken = null;
  } catch (e) {
    if (e instanceof HttpError && e.status >= 400 && e.status < 500 && e.status !== 429) cardToken = null;
    throw e;
  }
}

function urlWithFiche(id: string | null): string {
  const params = new URLSearchParams(window.location.search);
  if (id) params.set('fiche', id);
  else params.delete('fiche');
  const qs = params.toString();
  return window.location.pathname + (qs ? `?${qs}` : '');
}

/** Adresse jamais confirmée, carnet non ouvert ici : seul un hôte peut dire à qui il est (décision 0064). */
const ASK_HOST =
  'Pour protéger ce carnet, ce lien ne l’ouvre pas sur un nouvel appareil. Demande à tes hôtes de t’envoyer un lien, et tu retrouveras tout. Si ton carnet est encore ouvert dans un autre navigateur, ouvre-y ce lien.';

/** Distance de défilement sur laquelle l'en-tête passe de l'état « repos » à l'état compact. */
const COMPACT_RANGE = 120;

/**
 * En-tête fixe et opaque, compacté progressivement : logo centré au repos sur smartphone,
 * qui rapetisse et glisse vers la gauche au fil du défilement (aucun saut, aucun recouvrement).
 */
function Header({ onHome }: { onHome?: () => void }) {
  const ref = useRef<HTMLElement>(null);
  const img = useRef<HTMLImageElement>(null);
  const linked = onHome !== undefined;
  useEffect(() => {
    let frame = 0;
    const update = () => {
      frame = 0;
      const header = ref.current;
      const logo = img.current;
      if (!header || !logo) return;
      const p = Math.min(1, Math.max(0, window.scrollY / COMPACT_RANGE));
      header.style.setProperty('--p', p.toFixed(3));
      const centred = getComputedStyle(header).getPropertyValue('--centred').trim() === '1';
      const pad = parseFloat(getComputedStyle(header).paddingLeft) || 0;
      const shift = centred ? Math.max(0, (header.clientWidth - 2 * pad - logo.getBoundingClientRect().width) / 2) * (1 - p) : 0;
      logo.style.transform = `translateX(${shift.toFixed(1)}px)`;
    };
    const schedule = () => {
      if (!frame) frame = requestAnimationFrame(update);
    };
    update();
    const logo = img.current;
    logo?.addEventListener('load', update);
    window.addEventListener('scroll', schedule, { passive: true });
    window.addEventListener('resize', schedule);
    return () => {
      cancelAnimationFrame(frame);
      logo?.removeEventListener('load', update);
      window.removeEventListener('scroll', schedule);
      window.removeEventListener('resize', schedule);
    };
  }, [linked]); // le logo est recréé quand il devient un bouton
  return (
    <>
      <header className="card-top" ref={ref}>
        {onHome ? (
          // Le logo ramène à la carte (mandat du 26.12, point 1).
          <button type="button" className="card-home" onClick={onHome} aria-label="L’Entre-Temps — retour à l’accueil">
            <img ref={img} src={logo} alt="" />
          </button>
        ) : (
          <img ref={img} src={logo} alt="L’Entre-Temps — L’harmonie des sens" />
        )}
      </header>
      <div className="card-top-spacer" aria-hidden="true" />
    </>
  );
}

type LoadResult = { kind: 'ready'; catalog: Catalog } | { kind: 'unauthorized' } | { kind: 'error' };

async function fetchCatalog(initial: boolean): Promise<LoadResult> {
  try {
    await (initial ? openSessionFromFragment() : enterCard());
    return { kind: 'ready', catalog: await requestJson<Catalog>('GET', '/api/card/bottles') };
  } catch (e) {
    return e instanceof HttpError && e.status === 401 ? { kind: 'unauthorized' } : { kind: 'error' };
  }
}

const EMPTY: Catalog['bottles'] = [];

type Tab = 'carte' | 'conseil' | 'carnet';

/** Barre fixe des invités, même logique que la gestion (décision 0057) : la comparaison est un mode de la carte. */
const BAR: { key: Tab | 'comparer'; label: string; icon: IconName }[] = [
  { key: 'carte', label: 'La carte', icon: 'bottle' },
  { key: 'comparer', label: 'Comparer', icon: 'compare' },
  { key: 'conseil', label: 'Me conseiller', icon: 'bow' },
  { key: 'carnet', label: 'Mon carnet', icon: 'notebook' },
];

function App() {
  const [state, setState] = useState<State>({ kind: 'loading' });
  const [openId, setOpenId] = useState<string | null>(null);
  const [navIds, setNavIds] = useState<string[]>([]);
  const [notice, setNotice] = useState<string | null>(null);
  const [recentVersion, setRecentVersion] = useState(0);
  const [selection, setSelection] = useState<string[]>(loadSelection);
  const [selecting, setSelecting] = useState(false);
  const [tab, setTabState] = useState<Tab>('carte');
  // Chaque rubrique retrouve sa position de défilement.
  const tabRef = useRef<Tab>('carte');
  const scrolls = useRef<Partial<Record<Tab, number>>>({});
  const setTab = useCallback((next: Tab) => {
    if (next === tabRef.current) return;
    scrolls.current[tabRef.current] = window.scrollY;
    tabRef.current = next;
    setTabState(next);
  }, []);
  useLayoutEffect(() => {
    window.scrollTo(0, scrolls.current[tab] ?? 0);
  }, [tab]);
  const carnetNav = useCarnetView();
  const openCarnetView = carnetNav.open;
  const [access, setAccess] = useState<{ mode: AccessMode; at: number }>({ mode: 'register', at: 0 });
  const [identity, setIdentityState] = useState<Identity | null>(null);
  // Changement d'invité (sortie, autre carnet ouvert ailleurs) : brouillons et vues du carnet sont recréés.
  const [carnetEpoch, setCarnetEpoch] = useState(0);
  // Profil gustatif activé, désactivé ou corrigé : « Me conseiller » relit le profil avant de s'en servir.
  const [profileEpoch, setProfileEpoch] = useState(0);
  const bumpProfile = useCallback(() => setProfileEpoch((e) => e + 1), []);
  const identityRef = useRef<Identity | null>(null);
  const setIdentity = useCallback((next: Identity | null) => {
    const before = identityRef.current?.identified ? identityRef.current.ref : null;
    const after = next?.identified ? next.ref : null;
    identityRef.current = next;
    if (before && before !== after) {
      setCarnetEpoch((e) => e + 1);
      unfinished.clear();
      openEvent.set(null);
      openCarnetView('accueil');
    }
    if (next) unfinished.follow(next.identified);
    setIdentityState(next);
  }, [openCarnetView]);
  const refreshIdentity = useCallback(() => {
    notebookApi
      .me()
      .then((me) => me && setIdentity(me))
      .catch(() => undefined);
  }, [setIdentity]);
  // Données rattachées à l'adresse (masquée) qui les a chargées : jamais affichées à un autre invité de l'appareil.
  const [carnet, setCarnetState] = useState<{ owner: string; data: NotebookData } | null>(null);
  const [carnetMounted, setCarnetMounted] = useState(false);
  // Lien d'une dégustation organisée (lot 6e-2) : en mémoire jusqu'à l'inscription, jamais sur l'appareil.
  const [joinToken, setJoinToken] = useState<string | null>(null);
  const clearJoin = useCallback(() => setJoinToken(null), []);
  // Dégustation ouverte par son seul QR, sans accès à la carte (décision 0062) : écran limité à l'événement.
  const [eventOnly, setEventOnly] = useState(false);
  const joinedAlone = useCallback(() => {
    setJoinToken(null);
    // Carnet déjà ouvert dans ce navigateur : reconnu après l'admission.
    refreshIdentity();
  }, [refreshIdentity]);
  /** Dégustation à enregistrer dans le carnet dès que l'invité est identifié. */
  const [savingEvent, setSavingEvent] = useState<string | null>(null);
  const [linkOutcome, setLinkOutcome] = useState<'ok' | 'invalid' | 'host' | null>(null);
  const [advice, setAdvice] = useState<AdvisorPrefs>(EMPTY_PREFS);
  /** Monté à la première ouverture seulement (aucune image chargée tant qu'on reste sur la carte). */
  const [advisorMounted, setAdvisorMounted] = useState(false);
  /** Change à chaque « Me conseiller selon mes goûts » : le profil est alors demandé explicitement. */
  const [adviseEpoch, setAdviseEpoch] = useState(0);
  /** Comparaison ouverte ; `back` = fiche à rouvrir en la quittant (null : retour à la carte). */
  const [comparing, setComparing] = useState<{ back: string | null } | null>(null);
  const [ficheFromCompare, setFicheFromCompare] = useState(false);
  /** Référence demandée depuis une fiche alors que la comparaison est complète. */
  const [pendingAdd, setPendingAdd] = useState<string | null>(null);
  const pushed = useRef(false);
  const opener = useRef<HTMLElement | null>(null);
  const openRef = useRef<string | null>(null);
  const ready = state.kind === 'ready';

  const markRecent = useCallback((id: string) => {
    pushRecent(id);
    setRecentVersion((v) => v + 1);
  }, []);

  const apply = useCallback(
    (result: LoadResult, initial: boolean) => {
      if (result.kind === 'unauthorized') {
        // Accès expiré ou révoqué : plus aucune donnée de la carte en mémoire ni sur l'appareil.
        clearDeviceData();
        unfinished.clear();
        setIdentity(null);
        setCarnetMounted(false);
        setTab('carte');
        clearSelection();
        setSelection([]);
        setSelecting(false);
        setComparing(null);
        setFicheFromCompare(false);
        setPendingAdd(null);
        setNavIds([]);
        setOpenId(null);
        setState({ kind: initial ? 'denied' : 'expired' });
        // Dégustations déjà rejointes sur cet appareil : retrouvées, avec le carnet ouvert s'il y en a un.
        if (NOTEBOOK_ENABLED) {
          eventsApi.device
            .list()
            .then((r) => {
              if (r.events.length === 0) return;
              setEventOnly(true);
              refreshIdentity();
            })
            .catch(() => undefined);
        }
        return;
      }
      if (result.kind === 'error') {
        // Erreur passagère après le premier chargement : la carte reste affichée.
        if (initial) setState({ kind: 'error' });
        return;
      }
      const ids = new Set(result.catalog.bottles.map((b) => b.id));
      setState({ kind: 'ready', catalog: result.catalog });
      // Références retirées de la carte (terminées, dépubliées) : purgées de la sélection gardée.
      setSelection((list) => (list.every((id) => ids.has(id)) ? list : list.filter((id) => ids.has(id))));
      setPendingAdd((id) => (id && ids.has(id) ? id : null));
      if (initial) {
        // Fiche demandée dans l'URL (lien direct ou rechargement).
        const id = ficheFromUrl(window.location.search);
        if (id && ids.has(id)) {
          setNavIds(result.catalog.bottles.map((b) => b.id));
          setOpenId(id);
          markRecent(id);
        } else if (id) {
          history.replaceState(null, '', urlWithFiche(null));
        }
      } else if (openRef.current && !ids.has(openRef.current)) {
        // La référence ouverte a quitté la carte (archivée, retirée) : la fiche se ferme.
        setOpenId(null);
        history.replaceState(null, '', urlWithFiche(null));
        pushed.current = false;
        setNotice('Cette référence n’est plus à la carte.');
      }
    },
    [markRecent, setIdentity, setTab, refreshIdentity],
  );

  useEffect(() => {
    let alive = true;
    void fetchCatalog(true).then((r) => {
      if (!alive) return;
      apply(r, true);
      const link = notebookLink;
      notebookLink = null;
      const join = eventToken;
      eventToken = null;
      if (join && r.kind === 'ready') {
        setJoinToken(join);
        setCarnetMounted(true);
        setTab('carnet');
        openCarnetView('organisees');
      } else if (join) {
        setJoinToken(join);
        setEventOnly(true);
      } else if (r.kind === 'ready' && NOTEBOOK_ENABLED && openEvent.get()) {
        // Rechargement pendant une dégustation : on y revient.
        setCarnetMounted(true);
        setTab('carnet');
        openCarnetView('organisees');
      }
      if (link === 'invalid' || link === 'host') setLinkOutcome(link);
      else if (link) {
        setLinkOutcome('ok');
        setIdentity(link.identity);
        if (r.kind === 'ready') {
          setCarnetMounted(true);
          setTab('carnet');
        }
      }
    });
    return () => {
      alive = false;
    };
  }, [apply, setIdentity, setTab, openCarnetView]);

  const reopen = () => void fetchCatalog(false).then((r) => apply(r, true));
  const retry = () => {
    setState({ kind: 'loading' });
    reopen();
  };

  // Mon carnet : chargé dès que l'invité est identifié, oublié dès qu'il ne l'est plus (rien sur l'appareil).
  const owner = identity?.identified ? identity.ref : null;
  const carnetData = owner && carnet?.owner === owner ? carnet.data : null;
  const setCarnet = useCallback((data: NotebookData) => owner && setCarnetState({ owner, data }), [owner]);
  useEffect(() => {
    if (!NOTEBOOK_ENABLED || !owner) return;
    let alive = true;
    notebookData
      .load(owner)
      .then((data) => alive && setCarnetState({ owner, data }))
      .catch(() => alive && refreshIdentity());
    return () => {
      alive = false;
    };
  }, [owner, refreshIdentity]);

  // Souvenirs gardés sans compte (décision 0056) : rattachés dès que l'invité est identifié, effacés de l'appareil
  // seulement après l'accord du serveur. Un échec laisse tout en place ; nouvel essai au retour ou à la demande.
  const drafts = useDrafts();
  const waiting = drafts.tastings.length + drafts.favorites.length;
  const attaching = useRef(false);
  const [attachFailed, setAttachFailed] = useState(false);
  const attach = useCallback(
    (ref: string) => {
      if (attaching.current) return;
      attaching.current = true;
      setAttachFailed(false);
      // Une évaluation annoncée aux hôtes part d'abord, sans nom ; tant que l'envoi n'est pas confirmé, elle reste ici.
      sendWaiting()
        .then(async (never) => ({ never, n: await attachDrafts(ref, (t) => unsent(t) && !never.has(t.key)) }))
        .then(async ({ never, n }) => {
          const held = getDrafts().tastings.some(unsent);
          if (held) setAttachFailed(true);
          if (never.size > 0) setNotice(`${never.size > 1 ? 'Des évaluations n’ont' : 'Une évaluation n’a'} pas pu être transmise${never.size > 1 ? 's' : ''} à tes hôtes : ${never.size > 1 ? 'elles sont gardées privées' : 'elle est gardée privée'} dans ton carnet.`);
          else if (held) setNotice('L’envoi d’une évaluation à tes hôtes n’a pas abouti : elle reste sur cet appareil, à réessayer.');
          else if (n > 0) setNotice('Tes dégustations gardées sur cet appareil sont dans ton carnet.');
          setCarnetState({ owner: ref, data: await notebookData.load(ref) });
        })
        .catch(() => {
          setAttachFailed(true);
          setNotice('Tes dégustations restent sur cet appareil : l’enregistrement dans ton carnet n’a pas abouti.');
        })
        .finally(() => {
          attaching.current = false;
        });
    },
    [],
  );
  useEffect(() => {
    if (!NOTEBOOK_ENABLED || !ready || waiting === 0) return;
    if (identity === null) refreshIdentity();
    else if (identity.identified) attach(identity.ref);
  }, [ready, waiting, identity, attach, refreshIdentity]);
  const openCarnet = useCallback(() => {
    setSelecting(false);
    setCarnetMounted(true);
    setTab('carnet');
  }, [setTab]);
  const openAccess = (mode: AccessMode) => {
    setAccess((a) => ({ mode, at: a.at + 1 }));
    openCarnet();
    openCarnetView('accueil');
  };
  // Bandeau « Mon carnet » : il ne paraît que si l'invité n'est pas connecté, ce qu'il faut d'abord savoir.
  useEffect(() => {
    if (NOTEBOOK_ENABLED && ready && identity === null) refreshIdentity();
  }, [ready, identity, refreshIdentity]);

  const active = tab === 'carte' && selecting ? 'comparer' : tab;
  const go = (key: Tab | 'comparer') => {
    if (key === active) {
      // Rubrique déjà ouverte : retour à son début.
      if (key === 'carnet') openCarnetView('accueil');
      window.scrollTo({ top: 0 });
      return;
    }
    if (key === 'carnet') {
      // Toujours l'accueil du carnet, jamais une page quittée plus tôt (réglages…), sauf dégustation en cours.
      if (!openEvent.get()) openCarnetView('accueil');
      return openCarnet();
    }
    setSelecting(key === 'comparer');
    if (key === 'conseil') {
      setAdvisorMounted(true);
      setTab('conseil');
    } else setTab('carte');
  };

  // « Me conseiller » : pause et exclusions revérifiées à l'ouverture de l'onglet, au retour au premier plan, puis
  // chaque minute tant qu'il est affiché (revues ChatGPT des PR 59 et 60). Aucune suggestion tant que la
  // vérification n'a pas abouti : un échec laisse les suggestions indisponibles, avec « Réessayer ». Seule la
  // réponse la plus récente compte ; un catalogue complet demandé avant elle ne peut pas lever une pause plus récente.
  // Les « Bouteilles similaires » d'une fiche ouverte suivent la même règle.
  const gateShown = ready && (tab === 'conseil' || openId !== null);
  const [advisorGate, setAdvisorGate] = useState<AdvisorGate>('ok');
  const [gateWasShown, setGateWasShown] = useState(false);
  if (gateShown !== gateWasShown) {
    setGateWasShown(gateShown);
    // Dès le premier affichage, avant toute suggestion.
    if (gateShown && NOTEBOOK_ENABLED) setAdvisorGate('checking');
  }
  const gateSeq = useRef(0);
  const gateApplied = useRef<{ seq: number; gate: Pick<Catalog, 'advisor_paused' | 'suggestion_exclusions' | 'ai_advisor' | 'ai_advisor_paused'> } | null>(null);
  /**
   * Toute revalidation du catalogue complet passe par ici (régulière, premier plan, après 401). Arbitrage avec les
   * vérifications légères : si l'une d'elles a été demandée pendant ou après le départ du catalogue (numéro égal ou
   * supérieur, y compris en vol), le catalogue arrivé ensuite ne peut pas écraser la pause et les exclusions qu'elle a
   * vérifiées ; seule une vérification légère plus récente que toutes les autres fait foi.
   */
  const refreshCatalog = useCallback(() => {
    const startedAt = gateSeq.current;
    void fetchCatalog(false).then((r) => {
      if (r.kind === 'ready' && NOTEBOOK_ENABLED) {
        const last = gateApplied.current;
        const source = arbitrate(startedAt, gateSeq.current, last?.seq ?? null);
        if (source === 'light' && last) r = { ...r, catalog: { ...r.catalog, ...last.gate } };
        if (source === 'catalog') {
          // Le catalogue est la vérification la plus récente : les vérifications légères plus anciennes sont ignorées.
          const seq = ++gateSeq.current;
          gateApplied.current = { seq, gate: { advisor_paused: r.catalog.advisor_paused, suggestion_exclusions: r.catalog.suggestion_exclusions, ai_advisor: r.catalog.ai_advisor, ai_advisor_paused: r.catalog.ai_advisor_paused } };
          setAdvisorGate('ok');
        }
      }
      apply(r, false);
    });
  }, [apply]);
  const checkGate = useCallback(
    () => {
      const seq = ++gateSeq.current;
      // Sans réponse, rien ne reste proposé : tout de suite sur une fiche ; dans « Me conseiller », après un court délai, pour ne
      // pas faire clignoter la liste en cours de lecture chaque minute.
      const doubt = () => seq === gateSeq.current && setAdvisorGate('checking');
      if (openRef.current !== null) doubt();
      const late = window.setTimeout(doubt, ADVISOR_GRACE_MS);
      requestJson<Pick<Catalog, 'advisor_paused' | 'suggestion_exclusions' | 'ai_advisor' | 'ai_advisor_paused'>>('GET', '/api/card/conseil')
        .then((gate) => {
          if (seq !== gateSeq.current) return;
          gateApplied.current = { seq, gate };
          setState((s) => (s.kind === 'ready' ? { kind: 'ready', catalog: { ...s.catalog, ...gate } } : s));
          setAdvisorGate('ok');
        })
        .catch((e: unknown) => {
          if (seq !== gateSeq.current) return;
          setAdvisorGate('failed');
          // Session de carte expirée : la revalidation complète prend le relais (écran d'accès), avec le même arbitrage.
          if (e instanceof HttpError && e.status === 401) refreshCatalog();
        })
        .finally(() => window.clearTimeout(late));
    },
    [refreshCatalog],
  );
  useEffect(() => {
    if (!NOTEBOOK_ENABLED || !gateShown) return;
    const seqRef = gateSeq;
    checkGate();
    const onVisible = () => {
      if (document.visibilityState !== 'visible') return;
      // Retour au premier plan : l'état a pu changer pendant l'absence, rien n'est suggéré avant la vérification.
      setAdvisorGate('checking');
      checkGate();
    };
    document.addEventListener('visibilitychange', onVisible);
    const timer = window.setInterval(() => document.visibilityState === 'visible' && checkGate(), ADVISOR_CHECK_MS);
    return () => {
      // Une réponse arrivée après la fermeture de l'onglet est ignorée.
      seqRef.current++;
      document.removeEventListener('visibilitychange', onVisible);
      window.clearInterval(timer);
    };
  }, [gateShown, checkGate]);

  // Revalidation au retour au premier plan et à intervalle régulier (collection, révocation, réglages).
  useEffect(() => {
    if (!ready) return;
    const refresh = () => {
      if (document.visibilityState !== 'visible') return;
      refreshCatalog();
      // Mon carnet : l'identité a pu changer dans un autre onglet pendant l'absence.
      if (NOTEBOOK_ENABLED && identityRef.current !== null) refreshIdentity();
    };
    document.addEventListener('visibilitychange', refresh);
    const timer = window.setInterval(refresh, REFRESH_MS);
    return () => {
      document.removeEventListener('visibilitychange', refresh);
      window.clearInterval(timer);
    };
  }, [ready, refreshCatalog, refreshIdentity]);

  const bottles = state.kind === 'ready' ? state.catalog.bottles : EMPTY;
  const byId = useMemo(() => new Map(bottles.map((b) => [b.id, b])), [bottles]);

  useEffect(() => {
    const onPop = () => {
      const id = ficheFromUrl(window.location.search);
      if (!id) pushed.current = false;
      setOpenId(id);
    };
    window.addEventListener('popstate', onPop);
    return () => window.removeEventListener('popstate', onPop);
  }, []);

  useEffect(() => {
    openRef.current = openId;
  }, [openId]);

  useEffect(() => {
    saveSelection(selection);
  }, [selection]);

  // Pas de défilement de la page derrière la fiche ou la comparaison : la position est conservée au retour.
  const overlay = openId !== null || comparing !== null;
  useEffect(() => {
    if (!overlay) return;
    const previous = document.body.style.overflow;
    document.body.style.overflow = 'hidden';
    return () => {
      document.body.style.overflow = previous;
    };
  }, [overlay]);

  useEffect(() => {
    if (!notice) return;
    const t = window.setTimeout(() => setNotice(null), 5000);
    return () => window.clearTimeout(t);
  }, [notice]);

  const openFiche = useCallback(
    (id: string, ids: string[]) => {
      opener.current = document.activeElement instanceof HTMLElement ? document.activeElement : null;
      setNavIds(ids);
      setOpenId(id);
      markRecent(id);
      history.pushState({ fiche: id }, '', urlWithFiche(id));
      pushed.current = true;
    },
    [markRecent],
  );

  const navigate = useCallback(
    (id: string) => {
      setOpenId(id);
      markRecent(id);
      history.replaceState(pushed.current ? { fiche: id } : null, '', urlWithFiche(id));
    },
    [markRecent],
  );

  const close = useCallback(() => {
    // Sans fiche ouverte (logo depuis une page du carnet), l'historique n'est pas touché.
    if (openRef.current === null) return;
    if (pushed.current) {
      pushed.current = false;
      history.back();
    } else {
      history.replaceState(null, '', urlWithFiche(null));
    }
    setOpenId(null);
    window.setTimeout(() => opener.current?.focus({ preventScroll: true }), 0);
  }, []);

  // Profil de l'invité pour l'accord montré dans une fiche : lu à la première fiche, puis après un nouvel avis ou une correction.
  const [levels, setLevels] = useState<{ owner: string; all: Partial<Record<string, Level>>; types: Record<string, Partial<Record<string, Level>>> } | null>(null);
  const ficheOpen = openId !== null;
  useEffect(() => {
    if (!NOTEBOOK_ENABLED || !owner || !ficheOpen) return;
    let alive = true;
    notebookData
      .profile(owner)
      .then((p) => {
        if (!alive) return;
        // Moins de trois avis marqués et aucun réglage : une seule bouteille ne fait pas un goût, rien n'est affirmé.
        const enough = p.enabled && (p.basis.liked + p.basis.disliked >= 3 || p.axes.some((a) => typeof a.correction === 'number'));
        setLevels(p.enabled ? { owner, all: Object.fromEntries((enough ? p.axes : []).flatMap((a) => (a.effective ? [[a.key, a.effective as Level]] : []))), types: (p.by_type ?? {}) as Record<string, Partial<Record<string, Level>>> } : null);
      })
      .catch(() => alive && setLevels(null));
    return () => {
      alive = false;
    };
  }, [owner, ficheOpen, profileEpoch, carnetData]);
  const mine = levels && levels.owner === owner ? levels : null;

  // « Ma sélection » sur la carte : ses favoris et ses bouteilles dégustées, d'après son carnet ou, sans compte, son appareil.
  const own = useMemo(() => (owner ? carnetData : draftsAsNotebook(drafts, bottles)), [owner, carnetData, drafts, bottles]);
  const ownOps = owner ? remoteOps(owner, setCarnet) : localOps;
  const removal = useNotebookRun(ownOps, refreshIdentity, setNotice);
  const selectionOf = { owner, epoch: carnetEpoch };
  const [scope, setScope] = useState<{ value: Scope; owner: string | null; epoch: number }>({ value: 'all', ...selectionOf });
  const myCard: MyCard | undefined = NOTEBOOK_ENABLED
    ? {
        // Un autre invité repart de toute la carte.
        scope: scope.owner === owner && scope.epoch === carnetEpoch ? scope.value : 'all',
        onScope: (value) => setScope({ value, ...selectionOf }),
        favorites: new Map((own?.favorites ?? []).flatMap((f) => (f.bottle.id ? [[f.bottle.id, f.id]] : []))),
        tasted: new Map(
          [...new Set((own?.tastings ?? []).flatMap((t) => (t.bottle.id && !t.planned ? [t.bottle.id] : [])))].map((id) => [id, summarize(own!.tastings.filter((t) => t.bottle.id === id)).average]),
        ),
        retired: (own?.favorites ?? [])
          .filter((f) => !f.bottle.id || !byId.has(f.bottle.id))
          .map((f) => ({ id: f.id, name: f.bottle.name, state: f.bottle.state === 'available' ? null : STATE_LABEL[f.bottle.state] })),
        onRemove: (id) =>
          void removal.run(async () => {
            await ownOps.removeFavorite(id);
            return 'Retiré de tes favoris.';
          }),
        busy: removal.busy,
        error: removal.error,
      }
    : undefined;
  /** Fiche à ouvrir sur ses évaluations, depuis le carnet. */
  const [jumpTo, setJumpTo] = useState<string | null>(null);
  const [slot, setSlot] = useState<HTMLDivElement | null>(null);

  const liveNavIds = navIds.filter((id) => byId.has(id));
  const open = openId ? byId.get(openId) : undefined;
  // Seules les références encore à la carte restent comparées (une bouteille terminée ou retirée en sort).
  const liveSelection = selection.filter((id) => byId.has(id));
  const selected = liveSelection.map((id) => byId.get(id)!);

  const toggleCompare = (id: string) => {
    const r = toggleSelected(liveSelection, id);
    if (r.full) setNotice(`${MAX_COMPARE} références au plus : retires-en une pour en ajouter une autre.`);
    setSelection(r.list);
  };
  const compareFromFiche = (id: string) => {
    if (!liveSelection.includes(id)) {
      if (liveSelection.length >= MAX_COMPARE) setPendingAdd(id);
      else setSelection([id, ...liveSelection]);
    }
    close();
    setNotice(null);
    setComparing({ back: id });
  };
  const leaveCompare = () => {
    const back = comparing?.back ?? null;
    setComparing(null);
    setFicheFromCompare(false);
    setPendingAdd(null);
    if (back && byId.has(back)) openFiche(back, liveSelection.length ? liveSelection : bottles.map((b) => b.id));
  };
  const ficheFromComparison = (id: string) => {
    setFicheFromCompare(true);
    openFiche(id, liveSelection);
  };
  const closeFiche = () => {
    setJumpTo(null);
    close();
    if (!ficheFromCompare) {
      setComparing(null);
      setPendingAdd(null);
    }
    setFicheFromCompare(false);
  };

  return (
    <>
      <Header
        onHome={
          state.kind === 'ready'
            ? () => {
                closeFiche();
                setComparing(null);
                setPendingAdd(null);
                scrolls.current.carte = 0;
                setTab('carte');
                window.scrollTo({ top: 0 });
              }
            : undefined
        }
      />
      <main className={selecting ? 'card-wrap with-tray' : 'card-wrap'} aria-hidden={open || comparing ? true : undefined}>
        {state.kind === 'loading' && (
          <div className="access-state">
            <p className="muted" role="status">
              Chargement de la carte…
            </p>
          </div>
        )}
        {eventOnly && (state.kind === 'denied' || state.kind === 'expired') && (
          <section className="carnet" aria-labelledby="degustation-seule" data-testid="degustation-seule">
            <h1 id="degustation-seule" className="card-title">
              Ma <span>dégustation</span>
            </h1>
            <OrganisedTastings
              key={identity?.identified ? identity.ref : 'appareil'}
              ownerRef={identity?.identified ? identity.ref : null}
              joinToken={joinToken}
              onJoined={joinedAlone}
              onOpen={() => undefined}
              onStale={refreshIdentity}
              onNotebookChange={() => undefined}
              onIdentity={setIdentity}
              saving={savingEvent}
              onSaving={setSavingEvent}
              join={<JoinTasting onScanned={setJoinToken} />}
            />
            {identity?.identified && (
              <p className="muted small">
                Carnet de {identity.firstName ?? identity.email}{' '}
                <button type="button" className="link" onClick={() => void notebookApi.leave().then(() => setIdentity({ identified: false }), refreshIdentity)}>
                  Quitter mon carnet
                </button>
              </p>
            )}
            <ResumeAccess onOpened={reopen} />
          </section>
        )}
        {state.kind === 'denied' && !eventOnly && (
          <div className="access-state" role="alert">
            <Icon name="scan" className="access-icon" />
            <h1 className="card-title">
              Accès à la <span>carte</span>
            </h1>
            {linkOutcome === 'ok' ? (
              <p>
                Ton carnet est reconnu sur cet appareil. Ouvre maintenant la carte avec le lien ou le QR code de ton hôte pour le
                retrouver.
              </p>
            ) : linkOutcome === 'host' ? (
              <p data-testid="lien-hote">{ASK_HOST}</p>
            ) : (
              <p>{isStandalone() ? 'Demande le lien ou le QR code à ton hôte pour ouvrir la carte.' : 'Ce lien n’est pas ou plus valable. Demande un nouveau lien ou le QR code à ton hôte.'}</p>
            )}
            <ResumeAccess onOpened={reopen} />
          </div>
        )}
        {state.kind === 'expired' && !eventOnly && (
          <div className="access-state" role="alert">
            <Icon name="lock" className="access-icon" />
            <h1 className="card-title">
              Accès <span>expiré</span>
            </h1>
            <p>Ton accès à la carte a expiré ou a été retiré. Demande un nouveau lien ou le QR code à ton hôte.</p>
            <ResumeAccess onOpened={reopen} />
          </div>
        )}
        {state.kind === 'error' && (
          <div className="access-state" role="alert">
            <Icon name="alert" className="access-icon" />
            <h1 className="card-title">
              Carte <span>indisponible</span>
            </h1>
            <p>La carte est momentanément indisponible. Réessaie dans un instant.</p>
            <button type="button" className="btn btn-primary" onClick={retry}>
              Réessayer
            </button>
          </div>
        )}
        {state.kind === 'ready' && (
          <>
            <nav className="guest-bar" aria-label="Rubriques">
              {BAR.filter((b) => NOTEBOOK_ENABLED || b.key !== 'carnet').map((b) => (
                <button key={b.key} type="button" aria-current={active === b.key ? 'page' : undefined} onClick={() => go(b.key)}>
                  <Icon name={b.icon} className="tabbar-icon" />
                  <span>{b.label}</span>
                </button>
              ))}
            </nav>
            {linkOutcome === 'host' && (
              <p className="notice" role="alert" data-testid="lien-hote">
                {ASK_HOST}
              </p>
            )}
            {linkOutcome === 'invalid' && (
              <p className="notice" role="alert">
                Ce lien Mon carnet n’est plus valable (déjà utilisé ou expiré).{' '}
                {identity?.identified ? (
                  'Demandes-en un nouveau dans Mon carnet.'
                ) : (
                  <button
                    type="button"
                    className="link"
                    onClick={() => {
                      setLinkOutcome(null);
                      openAccess('link');
                    }}
                  >
                    Recevoir un nouveau lien
                  </button>
                )}
              </p>
            )}
            {/* Les deux vues restent montées : recherche, filtres et préférences sont conservés au retour. */}
            <div hidden={tab !== 'carte'}>
              {/* Une seule proposition de compte à la fois : la sauvegarde des dégustations déjà gardées passe d'abord. */}
              {NOTEBOOK_ENABLED &&
                identity?.identified === false &&
                (drafts.tastings.length > drafts.later ? (
                  <SaveBanner drafts={drafts} onSave={() => openAccess('register')} />
                ) : (
                  <AccountBanner onAccess={openAccess} />
                ))}
              <InstallBanner />
              <CardView
                catalog={state.catalog}
                onOpen={openFiche}
                recentVersion={recentVersion}
                compare={{ selecting, selected: liveSelection, onToggle: toggleCompare }}
                mine={myCard}
              />
            </div>
            {advisorMounted && (
              <div hidden={tab !== 'conseil'}>
                <Advisor
                  catalog={state.catalog}
                  gate={NOTEBOOK_ENABLED ? advisorGate : 'ok'}
                  onRetryGate={() => {
                    setAdvisorGate('checking');
                    checkGate();
                  }}
                  prefs={advice}
                  onChange={setAdvice}
                  onOpen={openFiche}
                  compare={{ selected: liveSelection, onToggle: toggleCompare, onCompare: () => (setNotice(null), setComparing({ back: null })) }}
                  notebook={
                    NOTEBOOK_ENABLED
                      ? {
                          identityRef: identity?.identified ? identity.ref : null,
                          identityEpoch: carnetEpoch,
                          profileEpoch,
                          visible: tab === 'conseil',
                          adviseEpoch,
                          onIdentity: setIdentity,
                          onCarnet: () => {
                            openCarnet();
                            openCarnetView('profil');
                          },
                        }
                      : undefined
                  }
                />
              </div>
            )}
            {NOTEBOOK_ENABLED && carnetMounted && (
              <div hidden={tab !== 'carnet'}>
                <Carnet
                  nav={carnetNav}
                  access={access}
                  onNotice={setNotice}
                  onStale={refreshIdentity}
                  onProfileChange={bumpProfile}
                  onAdvise={(type) => {
                    setAdvice({ ...EMPTY_PREFS, category: type || null });
                    setAdviseEpoch((n) => n + 1);
                    go('conseil');
                  }}
                  identity={identity}
                  onIdentity={setIdentity}
                  data={carnetData}
                  onData={setCarnet}
                  bottles={state.catalog.bottles}
                  types={state.catalog.categories}
                  families={state.catalog.families}
                  axes={state.catalog.axes}
                  onOpen={(id, ids) => openFiche(id, ids ?? state.catalog.bottles.map((b) => b.id))}
                  joinToken={joinToken}
                  onJoined={clearJoin}
                  onScanned={(token) => {
                    setJoinToken(token);
                    openCarnetView('organisees');
                  }}
                  savingEvent={savingEvent}
                  onSavingEvent={setSavingEvent}
                  attachFailed={attachFailed}
                  onHistory={(id) => {
                    setJumpTo(id);
                    openFiche(id, [id]);
                  }}
                  onFavorites={() => {
                    setScope({ value: 'favorites', ...selectionOf });
                    scrolls.current.carte = 0;
                    setSelecting(false);
                    setTab('carte');
                  }}
                  onAttach={() => identity?.identified && attach(identity.ref)}
                />
              </div>
            )}
          </>
        )}
      </main>
      {notice && (
        <p className="toast" role="status">
          {notice}
        </p>
      )}
      {state.kind === 'ready' && selecting && !open && !comparing && (
        <div className="compare-tray" role="region" aria-label="Sélection à comparer">
          <ul className="compare-slots">
            {Array.from({ length: MAX_COMPARE }, (_, i) => selected[i]).map((b, i) =>
              b ? (
                <li key={b.id} className="compare-slot">
                  <Photo bottle={b} size="list" />
                  <span className="compare-slot-name">{b.name}</span>
                  <button type="button" className="compare-slot-remove" aria-label={`Retirer ${b.name}`} onClick={() => toggleCompare(b.id)}>
                    <span aria-hidden="true">×</span>
                  </button>
                </li>
              ) : (
                <li key={`vide-${i}`} className={`compare-slot empty${i === selected.length ? ' next' : ''}`} aria-hidden="true">
                  <span className="compare-slot-number">{i + 1}</span>
                  {i < 2 ? 'À choisir' : 'Facultatif'}
                </li>
              ),
            )}
          </ul>
          <div className="compare-tray-actions">
            <p className="muted small" role="status">
              {selected.length === 0 ? 'Sélectionne deux bouteilles' : selected.length === 1 ? 'Encore une bouteille' : ''}
            </p>
            {selected.length > 0 ? (
              <button type="button" className="btn" onClick={() => setSelection([])}>
                Vider
              </button>
            ) : (
              <button type="button" className="btn" onClick={() => setSelecting(false)}>
                Terminer
              </button>
            )}
            <button type="button" className="btn btn-primary" disabled={selected.length < 2} onClick={() => (setNotice(null), setComparing({ back: null }))}>
              Comparer ({selected.length})
            </button>
          </div>
        </div>
      )}
      {state.kind === 'ready' && comparing && !open && (
        <Compare
          bottles={selected}
          pool={bottles}
          axes={state.catalog.axes}
          backLabel={comparing.back ? 'Retour à la fiche' : tab === 'conseil' ? 'Retour aux conseils' : 'Retour à la carte'}
          onAdd={(id) => setSelection([...liveSelection.filter((x) => x !== id), id].slice(0, MAX_COMPARE))}
          onReplace={(index, id) => setSelection(liveSelection.map((x, i) => (i === index ? id : x)).filter((x, i, a) => a.indexOf(x) === i))}
          onRemove={(id) => {
            setSelection(liveSelection.filter((x) => x !== id));
            setPendingAdd(null);
          }}
          onOpenFiche={ficheFromComparison}
          onClose={leaveCompare}
          pending={
            pendingAdd && byId.has(pendingAdd) && liveSelection.length >= MAX_COMPARE && !liveSelection.includes(pendingAdd)
              ? {
                  bottle: byId.get(pendingAdd)!,
                  onReplace: (index) => {
                    setSelection(liveSelection.map((x, i) => (i === index ? pendingAdd : x)));
                    setPendingAdd(null);
                  },
                  onCancel: () => setPendingAdd(null),
                }
              : null
          }
        />
      )}
      {state.kind === 'ready' && open && (
        <Fiche
          bottle={open}
          ids={liveNavIds.length ? liveNavIds : bottles.map((b) => b.id)}
          axes={state.catalog.axes}
          families={state.catalog.families}
          onNavigate={navigate}
          onClose={closeFiche}
          actionsSlot={NOTEBOOK_ENABLED ? setSlot : undefined}
          afterProfile={
            mine && (
              <AffinitySection
                affinity={affinity(open, targetLevels(mine.types[open.categoryKey ?? ''] ?? mine.all), state.catalog.axes)}
                voice="tu"
                basis={`D’après ${mine.types[open.categoryKey ?? ''] ? `tes avis en ${open.category}` : 'tous tes avis'} et tes réglages de profil. Calcul de l’application, sans IA.`}
              />
            )
          }
          extra={
            <>
            {NOTEBOOK_ENABLED && (
              <NotebookZone
                key={`${open.id}:${carnetEpoch}`}
                onStale={refreshIdentity}
                onSave={() => {
                  closeFiche();
                  setComparing(null);
                  openAccess('register');
                }}
                bottle={open}
                onNotice={setNotice}
                slot={slot}
                jump={jumpTo === open.id}
                families={state.catalog.families}
                axes={state.catalog.axes}
                identity={identity}
                data={carnetData}
                onIdentity={setIdentity}
                onData={setCarnet}
              />
            )}
            {/* Pendant une dégustation à l'aveugle, aucune bouteille n'est suggérée ; celles d'une dégustation en cours sont écartées. État non vérifié : rien. */}
            {!state.catalog.advisor_paused && (!NOTEBOOK_ENABLED || advisorGate === 'ok') && <SimilarSection list={similar(open, bottles, state.catalog.families, state.catalog.suggestion_exclusions)} onOpen={navigate} />}
            </>
          }
          compare={
            ficheFromCompare && comparing
              ? { label: '‹ Retour à la comparaison', onClick: closeFiche }
              : { label: 'Comparer', onClick: () => compareFromFiche(open.id) }
          }
        />
      )}
    </>
  );
}

captureInstallPrompt();
createRoot(document.getElementById('carte')!).render(
  <StrictMode>
    <App />
  </StrictMode>,
);
