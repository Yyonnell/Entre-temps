/**
 * Navigation de la gestion en quatre rubriques (mandat du 26.12, lot 6b) : Collection, Dégustations,
 * Mon sommelier, Paramètres. Les adresses des écrans existants ne changent pas ; « /gestion/plus »
 * et « /gestion/conseils » restent valables (anciens liens et favoris).
 */
export type Section = 'collection' | 'degustations' | 'sommelier' | 'parametres';

export const SECTIONS: { key: Section; label: string; home: string; paths: string[] }[] = [
  { key: 'collection', label: 'Collection', home: '/gestion/collection', paths: ['/gestion/collection', '/gestion/qualite', '/gestion/statistiques'] },
  // Lot 8a : la gestion des comptes invités (« /gestion/invites ») est regroupée dans Paramètres.
  { key: 'degustations', label: 'Dégustations', home: '/gestion/degustations', paths: ['/gestion/degustations', '/gestion/mes-degustations', '/gestion/avis'] },
  { key: 'sommelier', label: 'Mon sommelier', home: '/gestion/sommelier', paths: ['/gestion/sommelier', '/gestion/conseils'] },
  {
    key: 'parametres',
    label: 'Paramètres',
    home: '/gestion/parametres',
    paths: ['/gestion/parametres', '/gestion/plus', '/gestion/acces', '/gestion/invites', '/gestion/securite', '/gestion/ia', '/gestion/sauvegarde', '/gestion/imports'],
  },
];

const starts = (path: string, p: string) => path === p || path.startsWith(`${p}/`);

export function sectionOf(path: string): (typeof SECTIONS)[number] {
  return SECTIONS.find((s) => s.paths.some((p) => starts(path, p))) ?? SECTIONS[0];
}

/**
 * Écrans ouverts depuis l'accueil de la gestion : leur lien de retour y ramène (mandat du 28.12), jamais à la
 * Collection ni à une autre rubrique. Les écrans secondaires (comptes invités, sécurité…) reviennent à leur rubrique.
 */
const FROM_HOME = [
  '/gestion/statistiques',
  '/gestion/degustations',
  '/gestion/mes-degustations',
  '/gestion/avis',
  '/gestion/acces',
  '/gestion/qualite',
  '/gestion/parametres',
  '/gestion/plus',
];

export function backLink(path: string): { to: string; label: string } {
  if (FROM_HOME.includes(path) || path === '/gestion/sommelier' || path === '/gestion/conseils') return { to: '/gestion', label: 'Espace de gestion' };
  const section = sectionOf(path);
  return { to: section.home, label: section.label };
}

/** Écran sans lien de retour : l'accueil de la gestion et la Collection. */
export function isHome(path: string): boolean {
  return ['/gestion', '/gestion/', '/gestion/accueil', '/gestion/collection'].includes(path);
}
