import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import logo from '../../images/marque/logo-horizontal-C.svg';
import { AccessPage } from './AccessPage';
import { SecurityPage } from './SecurityPage';
import { CollectionPage } from './collection/CollectionPage';
import { PlusPage } from './collection/PlusPage';
import { QualityPage } from './qualite/QualityPage';
import { StatisticsPage } from './statistiques/StatisticsPage';
import { AdvicePage } from './conseils/AdvicePage';
import { GuestReviewsPage } from './invites/GuestReviewsPage';
import { GuestsPage } from './invites/GuestsPage';
import { ImportsPage } from './imports/ImportsPage';
import { SauvegardePage } from './sauvegarde/SauvegardePage';
import { IaPage } from './ia/IaPage';
import { navigate, usePath } from './router';

const UUID = /^\/gestion\/imports\/([0-9a-f-]{36})$/i;
const importLot = (path: string) => UUID.exec(path)?.[1] ?? null;

/** Navigation : Collection et Plus seulement (Achats et Dégustations arriveront avec leurs lots). */
function App({ logoutUrl }: { logoutUrl: string }) {
  const csrf = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '';
  const path = usePath();
  const section = ['/gestion/plus', '/gestion/acces', '/gestion/securite', '/gestion/imports', '/gestion/sauvegarde', '/gestion/ia', '/gestion/conseils', '/gestion/invites', '/gestion/avis', '/gestion/statistiques', '/gestion/qualite'].some((p) => path.startsWith(p)) ? 'plus' : 'collection';

  const link = (to: string, label: string, active: boolean) => (
    <a
      href={to}
      aria-current={active ? 'page' : undefined}
      onClick={(e) => {
        e.preventDefault();
        navigate(to);
      }}
    >
      {label}
    </a>
  );

  return (
    <>
      <header className="admin-top">
        {/* Le logo ramène à la collection (mandat du 26.12, point 1). */}
        <a
          className="admin-home"
          href="/gestion/collection"
          onClick={(e) => {
            e.preventDefault();
            navigate('/gestion/collection');
          }}
        >
          <img src={logo} alt="L’Entre-Temps — Collection" />
        </a>
        <nav className="admin-nav" aria-label="Gestion">
          {link('/gestion/collection', 'Collection', section === 'collection')}
          {link('/gestion/plus', 'Plus', section === 'plus')}
        </nav>
        <form method="POST" action={logoutUrl}>
          <input type="hidden" name="_token" value={csrf} />
          <button className="btn" type="submit">Se déconnecter</button>
        </form>
      </header>
      <main className="admin-wrap">
        {path.startsWith('/gestion/imports') ? (
          <ImportsPage lot={importLot(path)} />
        ) : path.startsWith('/gestion/acces') || path.startsWith('/gestion/securite') || path.startsWith('/gestion/sauvegarde') || path.startsWith('/gestion/ia') || path.startsWith('/gestion/conseils') || path.startsWith('/gestion/invites') || path.startsWith('/gestion/avis') || path.startsWith('/gestion/statistiques') || path.startsWith('/gestion/qualite') ? (
          <>
            <p>
              <a href="/gestion/plus" onClick={(e) => (e.preventDefault(), navigate('/gestion/plus'))}>
                ← Plus
              </a>
            </p>
            {path.startsWith('/gestion/securite') ? (
              <SecurityPage />
            ) : path.startsWith('/gestion/sauvegarde') ? (
              <SauvegardePage />
            ) : path.startsWith('/gestion/ia') ? (
              <IaPage />
            ) : path.startsWith('/gestion/conseils') ? (
              <AdvicePage />
            ) : path.startsWith('/gestion/invites') ? (
              <GuestsPage />
            ) : path.startsWith('/gestion/avis') ? (
              <GuestReviewsPage />
            ) : path.startsWith('/gestion/statistiques') ? (
              <StatisticsPage />
            ) : path.startsWith('/gestion/qualite') ? (
              <QualityPage />
            ) : (
              <AccessPage />
            )}
          </>
        ) : section === 'plus' ? (
          <PlusPage />
        ) : (
          <CollectionPage />
        )}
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
