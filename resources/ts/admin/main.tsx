import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import logo from '../../images/marque/logo-horizontal-C.svg';
import { AccessPage } from './AccessPage';
import { SecurityPage } from './SecurityPage';

// Navigation provisoire : la structure complète (Collection, Carte, Plus › Paramètres) arrive avec la mission 1b.
const pages = [
  { path: '/gestion/acces', label: 'Accès invités' },
  { path: '/gestion/securite', label: 'Sécurité' },
];

function App({ logoutUrl }: { logoutUrl: string }) {
  const csrf = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '';
  const current = window.location.pathname === '/gestion/securite' ? '/gestion/securite' : '/gestion/acces';
  return (
    <>
      <header className="admin-top">
        <img src={logo} alt="L’Entre-Temps" />
        <form method="POST" action={logoutUrl}>
          <input type="hidden" name="_token" value={csrf} />
          <button className="btn" type="submit">Se déconnecter</button>
        </form>
      </header>
      <nav className="admin-nav" aria-label="Administration">
        {pages.map((page) => (
          <a key={page.path} href={page.path} aria-current={page.path === current ? 'page' : undefined}>
            {page.label}
          </a>
        ))}
      </nav>
      <main className="admin-wrap">{current === '/gestion/securite' ? <SecurityPage /> : <AccessPage />}</main>
    </>
  );
}

const root = document.getElementById('gestion')!;
createRoot(root).render(
  <StrictMode>
    <App logoutUrl={root.dataset.logout ?? '/gestion/logout'} />
  </StrictMode>,
);
