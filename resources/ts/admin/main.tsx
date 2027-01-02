import { StrictMode, type MouseEvent } from 'react';
import { createRoot } from 'react-dom/client';
import logo from '../../images/marque/logo-horizontal-C.svg';
import { ConfirmIdentity } from './ConfirmIdentity';
import { AccessPage } from './AccessPage';
import { SecurityPage } from './SecurityPage';
import { CollectionPage } from './collection/CollectionPage';
import { PlusPage } from './collection/PlusPage';
import { QualityPage } from './qualite/QualityPage';
import { StatisticsPage } from './statistiques/StatisticsPage';
import { SommelierHome } from './conseils/SommelierHome';
import { TastesPage } from './conseils/TastesPage';
import { WishesPage } from './conseils/WishesPage';
import { AdvicePage } from './conseils/AdvicePage';
import { GuestReviewsPage } from './invites/GuestReviewsPage';
import { GuestsPage } from './invites/GuestsPage';
import { ImportsPage } from './imports/ImportsPage';
import { SauvegardePage } from './sauvegarde/SauvegardePage';
import { IaPage } from './ia/IaPage';
import { DegustationsPage } from './DegustationsPage';
import { HomePage } from './accueil/HomePage';
import { BrandBar } from '../shared/BrandBar';
import { Icon, type IconName } from '../shared/Icon';
import { MyTastingsPage } from './mes-degustations/MyTastingsPage';
import { captureInstallPrompt } from '../shared/install';
import { forgetLegacyRecent } from './recent';
import { navigate, openFicheLink, originOf, usePath } from './router';
import { backLink, isHome, SECTIONS, sectionOf } from './sections';

const UUID = /^\/gestion\/imports\/([0-9a-f-]{36})$/i;
const importLot = (path: string) => UUID.exec(path)?.[1] ?? null;

/**
 * Barre fixe du smartphone (mandat du 27.12, lot 8a), à la place du menu horizontal défilant. « Plus » mène
 * aux Paramètres (fonctions secondaires et déconnexion). Le menu de l'ordinateur ne change pas.
 */
const TABS: { key: string; label: string; to: string; icon: IconName }[] = [
  { key: 'accueil', label: 'Accueil', to: '/gestion', icon: 'home' },
  { key: 'carte', label: 'Ma carte', to: '/gestion/carte', icon: 'bottle' },
  { key: 'degustations', label: 'Dégustations', to: '/gestion/degustations', icon: 'glass' },
  { key: 'sommelier', label: 'Sommelier', to: '/gestion/sommelier', icon: 'bow' },
  { key: 'parametres', label: 'Plus', to: '/gestion/parametres', icon: 'more' },
];

const csrfToken = () => document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '';
const within = (path: string, p: string) => path === p || path.startsWith(`${p}/`);
// Accueil en tuiles (mandat du 27.12, lot 7b) : « /gestion », écran d'arrivée après connexion.
// Les anciens liens « /gestion?fiche=<id> » ouvrent toujours la fiche dans la collection.
const isHomePage = (path: string) =>
  ((path === '/gestion' || path === '/gestion/') && !new URLSearchParams(location.search).has('fiche')) || within(path, '/gestion/accueil');

function pageFor(path: string, logoutUrl: string) {
  const at = (p: string) => within(path, p);
  const home = isHomePage(path);
  return home ? (
    <HomePage />
  ) : at('/gestion/carte') ? (
    <CollectionPage consult />
  ) : at('/gestion/mes-degustations') ? (
    <MyTastingsPage />
  ) : at('/gestion/imports') ? (
    <ImportsPage lot={importLot(path)} />
  ) : at('/gestion/securite') ? (
    <SecurityPage />
  ) : at('/gestion/sauvegarde') ? (
    <SauvegardePage />
  ) : at('/gestion/ia') ? (
    <IaPage />
  ) : at('/gestion/sommelier/gouts') ? (
    <TastesPage />
  ) : at('/gestion/sommelier/conseils') ? (
    <AdvicePage />
  ) : at('/gestion/sommelier/envies') ? (
    <WishesPage />
  ) : at('/gestion/sommelier') || at('/gestion/conseils') ? (
    <SommelierHome />
  ) : at('/gestion/invites') ? (
    <GuestsPage />
  ) : at('/gestion/avis') ? (
    <GuestReviewsPage />
  ) : at('/gestion/statistiques') ? (
    <StatisticsPage />
  ) : at('/gestion/qualite') ? (
    <QualityPage />
  ) : at('/gestion/acces') ? (
    <AccessPage />
  ) : at('/gestion/degustations') ? (
    <DegustationsPage />
  ) : at('/gestion/parametres') || at('/gestion/plus') ? (
    <PlusPage logoutUrl={logoutUrl} csrf={csrfToken()} />
  ) : (
    <CollectionPage />
  );
}

/** Navigation en quatre rubriques (mandat du 26.12, lot 6b) : voir sections.ts. */
function App({ logoutUrl }: { logoutUrl: string }) {
  const csrf = csrfToken();
  const path = usePath();
  const section = sectionOf(path);
  const go = (to: string) => (e: MouseEvent) => {
    e.preventDefault();
    navigate(to);
  };
  const home = isHomePage(path);
  const at = (p: string) => within(path, p);
  // Fiche ouverte depuis une autre page : celle-ci reste en place, masquée, et on la retrouve telle quelle.
  const origin = originOf(path);

  const back = backLink(path);

  return (
    <>
      <BrandBar className="admin-top">
        {(img) => (
          <>
            {/* Le logo ramène à l'accueil en tuiles (mandat du 27.12 ; auparavant la collection, mandat du 26.12). */}
            <a className="admin-home" href="/gestion" onClick={go('/gestion')}>
              <img ref={img} src={logo} alt="L’Entre-Temps — Accueil" />
            </a>
            <nav className="admin-nav" aria-label="Gestion">
              {SECTIONS.map((s) => (
                <a key={s.key} href={s.home} aria-current={!home && section.key === s.key ? 'page' : undefined} onClick={go(s.home)}>
                  {s.label}
                </a>
              ))}
            </nav>
            <form method="POST" action={logoutUrl}>
              <input type="hidden" name="_token" value={csrf} />
              <button className="btn" type="submit">Se déconnecter</button>
            </form>
          </>
        )}
      </BrandBar>
      <nav className="admin-tabbar" aria-label="Navigation principale">
        {TABS.map((t) => {
          const current = t.key === 'accueil' ? home : !home && section.key === t.key;
          return (
            <a key={t.key} href={t.to} aria-current={current ? 'page' : undefined} onClick={go(t.to)}>
              <Icon name={t.icon} className="tabbar-icon" />
              <span>{t.label}</span>
            </a>
          );
        })}
      </nav>
      <main className="admin-wrap" onClick={openFicheLink}>
        {!isHome(path) && !home && !at('/gestion/imports') && (
          <p className="back-link">
            <a href={back.to} onClick={go(back.to)}>
              ‹ {back.label}
            </a>
          </p>
        )}
        {[...(origin ? [origin.path] : []), path].map((p) => (
          // Une clé par rubrique : la page masquée garde son état, et une sous-page ne la recrée pas.
          <div key={p.split('/')[2] ?? 'accueil'} hidden={p !== path}>
            {pageFor(p, logoutUrl)}
          </div>
        ))}
      </main>
      <ConfirmIdentity />
    </>
  );
}

forgetLegacyRecent();
captureInstallPrompt();

const root = document.getElementById('gestion')!;
createRoot(root).render(
  <StrictMode>
    <App logoutUrl={root.dataset.logout ?? '/gestion/logout'} />
  </StrictMode>,
);
