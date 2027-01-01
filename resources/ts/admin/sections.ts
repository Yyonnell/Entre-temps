/**
 * Navigation de la gestion en quatre rubriques (mandat du 26.12, lot 6b) : Ma carte, Dégustations,
 * Mon sommelier, Paramètres. « Gérer mes bouteilles » (ancienne Collection) s'ouvre depuis l'accueil et Paramètres. Les adresses des écrans existants ne changent pas ; « /gestion/plus »
 * et « /gestion/conseils » restent valables (anciens liens et favoris).
 */
export type Section = 'carte' | 'degustations' | 'sommelier' | 'parametres';

export const SECTIONS: { key: Section; label: string; home: string; paths: string[] }[] = [
  { key: 'carte', label: 'Ma carte', home: '/gestion/carte', paths: ['/gestion/carte', '/gestion/qualite', '/gestion/statistiques'] },
  // Lot 8a : la gestion des comptes invités (« /gestion/invites ») est regroupée dans Paramètres.
  { key: 'degustations', label: 'Dégustations', home: '/gestion/degustations', paths: ['/gestion/degustations', '/gestion/mes-degustations', '/gestion/avis'] },
  { key: 'sommelier', label: 'Mon sommelier', home: '/gestion/sommelier', paths: ['/gestion/sommelier', '/gestion/conseils'] },
  {
    key: 'parametres',
    label: 'Paramètres',
    home: '/gestion/parametres',
    paths: ['/gestion/parametres', '/gestion/plus', '/gestion/collection', '/gestion/acces', '/gestion/invites', '/gestion/securite', '/gestion/ia', '/gestion/sauvegarde', '/gestion/imports'],
  },
];

const starts = (path: string, p: string) => path === p || path.startsWith(`${p}/`);

export function sectionOf(path: string): (typeof SECTIONS)[number] {
  return SECTIONS.find((s) => s.paths.some((p) => starts(path, p))) ?? SECTIONS[0];
}

/**
 * Écrans ouverts depuis l'accueil de la gestion : leur lien de retour y ramène (mandat du 28.12), jamais à
 * Ma carte ni à une autre rubrique. Les écrans secondaires (comptes invités, sécurité…) reviennent à leur rubrique.
 */
const FROM_HOME = [
  '/gestion/collection',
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
  if (path.startsWith('/gestion/sommelier/envies/')) return { to: '/gestion/sommelier/envies', label: 'Ma liste d’envies' };
  if (path.startsWith('/gestion/degustations/')) return { to: '/gestion/degustations', label: 'Dégustations organisées' };
  // Rubrique 20 : les réglages avancés ont leur propre page ; leurs écrans y ramènent.
  if (/^\/gestion\/(parametres\/(types|mots-cles)|sauvegarde|imports)(\/|$)/.test(path)) return { to: '/gestion/parametres/avance', label: 'Paramètres avancés' };
  const section = sectionOf(path);
  return { to: section.home, label: section.label };
}

/** Écran sans lien de retour : l'accueil de la gestion et Ma carte. */
export function isHome(path: string): boolean {
  return ['/gestion', '/gestion/', '/gestion/accueil', '/gestion/carte'].includes(path);
}
