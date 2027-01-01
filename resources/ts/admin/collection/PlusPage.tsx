import { Icon, type IconName } from '../../shared/Icon';
import { InstallPage } from './InstallBlock';
import { HostProfilePage } from '../hotes/HostsBlock';
import { CategoriesPage, TagsPage } from '../parametres/ReferencePages';
import { navigate, usePath } from '../router';

type Link = [href: string, icon: IconName, title: string, hint: string];

/** Direction artistique du 01.01 (rubrique 20) : un menu court, chaque réglage sur sa propre page. */
const SPACE: Link[] = [
  ['/gestion/parametres/profil', 'user', 'Mon profil d’hôte', 'Nom affiché et autre hôte'],
  ['/gestion/parametres/visibilite', 'eye', 'Visibilité sur la carte', 'Mes notes, commentaires et favoris'],
  ['/gestion/collection', 'bottle', 'Gérer mes bouteilles', 'Ajouter, modifier, archiver'],
];
const SECURITY: Link[] = [
  ['/gestion/invites', 'guests', 'Comptes invités', 'Comptes, réinitialisation, effacement'],
  ['/gestion/securite', 'lock', 'Sécurité', 'Clés d’accès et sessions'],
  ['/gestion/ia', 'bow', 'Charles · IA et budget', 'Moteur, plafonds et dépenses'],
];
const APPLICATION: Link[] = [['/gestion/parametres/application', 'phone', 'Installer l’application', 'Ajouter à l’écran d’accueil']];
const ADVANCED: Link[] = [['/gestion/parametres/avance', 'list', 'Paramètres avancés', 'Référentiel, imports et sauvegardes']];
const REFERENCE: Link[] = [
  ['/gestion/parametres/types', 'list', 'Types d’alcool et sous-catégories', 'Ajouter, renommer et gérer'],
  ['/gestion/parametres/mots-cles', 'tag', 'Mots-clés et synonymes', 'Familles, synonymes et associations'],
];
const DATA: Link[] = [
  ['/gestion/sauvegarde', 'backup', 'Sauvegarde et restauration', 'Exporter ou restaurer la collection'],
  ['/gestion/imports', 'import', 'Imports (ETIF)', 'Ajouter des fiches préparées'],
];

/** Page servie hors production seulement (décision 0058). */
const MAIL_PREVIEWS = document.getElementById('gestion')?.dataset.apercusEmails;

function Links({ label, links, heading = true }: { label: string; links: Link[]; heading?: boolean }) {
  return (
    <nav aria-label={label} className="settings-nav">
      {heading && <h2>{label}</h2>}
      <ul>
        {links.map(([href, icon, title, hint]) => (
          <li key={href}>
            <a href={href} onClick={(e) => (e.preventDefault(), navigate(href))}>
              <Icon name={icon} className="settings-icon" />
              <span>
                <strong>{title}</strong>
                <span className="muted small">{hint}</span>
              </span>
              <span className="chevron" aria-hidden="true">
                ›
              </span>
            </a>
          </li>
        ))}
      </ul>
    </nav>
  );
}

function AdvancedPage() {
  return (
    <section aria-labelledby="avance-titre" className="settings" data-testid="parametres-avances">
      <h1 id="avance-titre" className="card-title">
        Paramètres <span>avancés</span>
      </h1>
      <Links label="Référentiel" links={REFERENCE} />
      <Links label="Données" links={DATA} />
      <p className="muted">Une restauration remplace la collection ; un import ajoute des fiches après validation. Les confirmations restent obligatoires.</p>
      {MAIL_PREVIEWS && (
        <p>
          <a href={MAIL_PREVIEWS}>Aperçus des e-mails</a> <span className="muted small">(site de test seulement, exemples fictifs)</span>
        </p>
      )}
    </section>
  );
}

/** « Paramètres » : « /gestion/plus » et « /gestion/parametres » ouvrent le menu. */
export function PlusPage({ logoutUrl, csrf }: { logoutUrl?: string; csrf?: string } = {}) {
  const view = usePath().split('/')[3] ?? '';
  if (view === 'profil' || view === 'visibilite') return <HostProfilePage visibility={view === 'visibilite'} />;
  if (view === 'application') return <InstallPage />;
  if (view === 'avance') return <AdvancedPage />;
  if (view === 'types') return <CategoriesPage />;
  if (view === 'mots-cles') return <TagsPage />;

  return (
    <section aria-labelledby="plus-titre" className="settings">
      <h1 id="plus-titre" className="card-title">
        <span>Paramètres</span>
      </h1>
      <Links label="Mon espace" links={SPACE} />
      <Links label="Gestion et sécurité" links={SECURITY} />
      <Links label="Application" links={APPLICATION} />
      <Links label="Paramètres avancés" links={ADVANCED} heading={false} />
      {logoutUrl && (
        <form className="plus-logout" method="POST" action={logoutUrl}>
          <input type="hidden" name="_token" value={csrf ?? ''} />
          <button className="btn ia-wide" type="submit">
            Se déconnecter
          </button>
        </form>
      )}
    </section>
  );
}
