import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import logo from '../../images/marque/logo-horizontal-C.svg';
import { AccessPage } from './AccessPage';

function App({ logoutUrl }: { logoutUrl: string }) {
  const csrf = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '';
  return (
    <>
      <header className="admin-top">
        <img src={logo} alt="L’Entre-Temps" />
        <form method="POST" action={logoutUrl}>
          <input type="hidden" name="_token" value={csrf} />
          <button className="btn" type="submit">Se déconnecter</button>
        </form>
      </header>
      <main className="admin-wrap">
        <AccessPage />
      </main>
    </>
  );
}

const root = document.getElementById('gestion')!;
createRoot(root).render(
  <StrictMode>
    <App logoutUrl={root.dataset.logout ?? '/gestion/logout'} />
  </StrictMode>,
);
