import { StrictMode, useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { createRoot } from 'react-dom/client';
import logo from '../../images/marque/logo-horizontal-C.svg';
import { HttpError, requestJson } from '../shared/http';
import { extractAccessToken } from './access';
import { CardView } from './CardView';
import { Fiche } from './Fiche';
import { ficheFromUrl } from './navigation';
import { clearDeviceData, pushRecent } from './prefs';
import type { Catalog } from './types';

type State =
  | { kind: 'loading' }
  | { kind: 'denied' }
  | { kind: 'expired' }
  | { kind: 'error' }
  | { kind: 'ready'; catalog: Catalog };

/** Revalidation périodique tant que la carte est au premier plan. */
const REFRESH_MS = 10 * 60 * 1000;

async function openSessionFromFragment(): Promise<void> {
  const token = extractAccessToken(window.location.hash);
  if (window.location.hash) {
    // Le jeton disparaît de la barre d'adresse et de l'historique.
    history.replaceState(null, '', window.location.pathname + window.location.search);
  }
  if (token) {
    await requestJson('POST', '/api/card/session', { token });
  }
}

function urlWithFiche(id: string | null): string {
  const params = new URLSearchParams(window.location.search);
  if (id) params.set('fiche', id);
  else params.delete('fiche');
  const qs = params.toString();
  return window.location.pathname + (qs ? `?${qs}` : '');
}

function Header() {
  const [compact, setCompact] = useState(false);
  useEffect(() => {
    const onScroll = () => setCompact(window.scrollY > 24);
    onScroll();
    window.addEventListener('scroll', onScroll, { passive: true });
    return () => window.removeEventListener('scroll', onScroll);
  }, []);
  return (
    <header className={`card-top${compact ? ' compact' : ''}`}>
      <img src={logo} alt="L’Entre-Temps — L’harmonie des sens" />
    </header>
  );
}

type LoadResult = { kind: 'ready'; catalog: Catalog } | { kind: 'unauthorized' } | { kind: 'error' };

async function fetchCatalog(initial: boolean): Promise<LoadResult> {
  try {
    if (initial) await openSessionFromFragment();
    return { kind: 'ready', catalog: await requestJson<Catalog>('GET', '/api/card/bottles') };
  } catch (e) {
    return e instanceof HttpError && e.status === 401 ? { kind: 'unauthorized' } : { kind: 'error' };
  }
}

const EMPTY: Catalog['bottles'] = [];

function App() {
  const [state, setState] = useState<State>({ kind: 'loading' });
  const [openId, setOpenId] = useState<string | null>(null);
  const [navIds, setNavIds] = useState<string[]>([]);
  const [notice, setNotice] = useState<string | null>(null);
  const [recentVersion, setRecentVersion] = useState(0);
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
        setOpenId(null);
        setState({ kind: initial ? 'denied' : 'expired' });
        return;
      }
      if (result.kind === 'error') {
        // Erreur passagère après le premier chargement : la carte reste affichée.
        if (initial) setState({ kind: 'error' });
        return;
      }
      const ids = new Set(result.catalog.bottles.map((b) => b.id));
      setState({ kind: 'ready', catalog: result.catalog });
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
    [markRecent],
  );

  useEffect(() => {
    let alive = true;
    void fetchCatalog(true).then((r) => alive && apply(r, true));
    return () => {
      alive = false;
    };
  }, [apply]);

  // Revalidation au retour au premier plan et à intervalle régulier (collection, révocation, réglages).
  useEffect(() => {
    if (!ready) return;
    const refresh = () => {
      if (document.visibilityState === 'visible') void fetchCatalog(false).then((r) => apply(r, false));
    };
    document.addEventListener('visibilitychange', refresh);
    const timer = window.setInterval(refresh, REFRESH_MS);
    return () => {
      document.removeEventListener('visibilitychange', refresh);
      window.clearInterval(timer);
    };
  }, [ready, apply]);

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

  // Pas de défilement de la page derrière la fiche : la position est conservée au retour.
  useEffect(() => {
    if (!openId) return;
    const previous = document.body.style.overflow;
    document.body.style.overflow = 'hidden';
    return () => {
      document.body.style.overflow = previous;
    };
  }, [openId]);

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
    if (pushed.current) {
      pushed.current = false;
      history.back();
    } else {
      history.replaceState(null, '', urlWithFiche(null));
    }
    setOpenId(null);
    window.setTimeout(() => opener.current?.focus({ preventScroll: true }), 0);
  }, []);

  const liveNavIds = navIds.filter((id) => byId.has(id));
  const open = openId ? byId.get(openId) : undefined;

  return (
    <>
      <Header />
      <main className="card-wrap" aria-hidden={open ? true : undefined}>
        {state.kind === 'loading' && (
          <p className="muted" role="status">
            Chargement de la carte…
          </p>
        )}
        {state.kind === 'denied' && (
          <div className="notice" role="alert">
            <h1>Accès à la carte</h1>
            <p>Ce lien n’est pas ou plus valable. Demandez un nouveau lien ou le QR code à votre hôte.</p>
          </div>
        )}
        {state.kind === 'expired' && (
          <div className="notice" role="alert">
            <h1>Accès expiré</h1>
            <p>Votre accès à la carte a expiré ou a été retiré. Demandez un nouveau lien ou le QR code à votre hôte.</p>
          </div>
        )}
        {state.kind === 'error' && (
          <div className="notice" role="alert">
            <p>La carte est momentanément indisponible. Réessayez dans un instant.</p>
          </div>
        )}
        {state.kind === 'ready' && <CardView catalog={state.catalog} onOpen={openFiche} recentVersion={recentVersion} />}
      </main>
      {notice && (
        <p className="toast" role="status">
          {notice}
        </p>
      )}
      {state.kind === 'ready' && open && (
        <Fiche
          bottle={open}
          ids={liveNavIds.length ? liveNavIds : bottles.map((b) => b.id)}
          axes={state.catalog.axes}
          families={state.catalog.families}
          onNavigate={navigate}
          onClose={close}
        />
      )}
    </>
  );
}

createRoot(document.getElementById('carte')!).render(
  <StrictMode>
    <App />
  </StrictMode>,
);
