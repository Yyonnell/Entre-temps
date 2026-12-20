import { StrictMode, useEffect, useState } from 'react';
import { createRoot } from 'react-dom/client';
import logo from '../../images/marque/logo-horizontal-C.svg';
import { HttpError, requestJson } from '../shared/http';
import { extractAccessToken } from './access';
import type { PublicBottle } from './types';

type State =
  | { kind: 'loading' }
  | { kind: 'denied' }
  | { kind: 'error' }
  | { kind: 'ready'; bottles: PublicBottle[] };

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

function BottleCard({ bottle }: { bottle: PublicBottle }) {
  const meta = [bottle.category, bottle.country].filter(Boolean).join(' · ');
  return (
    <article className="bottle">
      <div className="bottle-photo">
        {bottle.photo.thumb ? <img src={bottle.photo.thumb} alt="" loading="lazy" decoding="async" /> : <span aria-hidden="true">◈</span>}
      </div>
      <div className="bottle-body">
        <h2>{bottle.name}</h2>
        {meta && <p className="bottle-meta">{meta}</p>}
        {bottle.tags.length > 0 && (
          <div className="tags">
            {bottle.tags.slice(0, 3).map((t) => (
              <span className="tag" key={t}>{t}</span>
            ))}
          </div>
        )}
      </div>
    </article>
  );
}

function App() {
  const [state, setState] = useState<State>({ kind: 'loading' });

  useEffect(() => {
    (async () => {
      try {
        await openSessionFromFragment();
        const data = await requestJson<{ bottles: PublicBottle[] }>('GET', '/api/card/bottles');
        setState({ kind: 'ready', bottles: data.bottles });
      } catch (e) {
        setState({ kind: e instanceof HttpError && e.status === 401 ? 'denied' : 'error' });
      }
    })();
  }, []);

  return (
    <>
      <header className="card-top">
        <img src={logo} alt="L’Entre-Temps — L’harmonie des sens" />
      </header>
      <main className="card-wrap">
        {state.kind === 'loading' && <p className="muted" role="status">Chargement de la carte…</p>}
        {state.kind === 'denied' && (
          <div className="notice" role="alert">
            <h1>Accès à la carte</h1>
            <p>Ce lien n’est pas ou plus valable. Demandez un nouveau lien ou le QR code à votre hôte.</p>
          </div>
        )}
        {state.kind === 'error' && (
          <div className="notice" role="alert">
            <p>La carte est momentanément indisponible. Réessayez dans un instant.</p>
          </div>
        )}
        {state.kind === 'ready' && (
          <>
            <h1 className="card-title">La carte des spiritueux</h1>
            <p className="muted">{state.bottles.length} références disponibles</p>
            <div className="card-grid">
              {state.bottles.map((b) => (
                <BottleCard bottle={b} key={b.id} />
              ))}
            </div>
          </>
        )}
      </main>
    </>
  );
}

createRoot(document.getElementById('carte')!).render(
  <StrictMode>
    <App />
  </StrictMode>,
);
