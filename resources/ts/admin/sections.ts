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

/** Écran d'accueil d'une rubrique (pas de lien retour) ou écran secondaire (retour vers la rubrique). */
export function isHome(path: string): boolean {
  return ['/gestion', '/gestion/', '/gestion/accueil', '/gestion/plus', '/gestion/conseils', ...SECTIONS.map((s) => s.home)].includes(path);
}
