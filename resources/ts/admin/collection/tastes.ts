import { CHARLES } from '../../shared/charles';
import type { CategoryProfile, Profile } from '../conseils/ProfileView';

export interface HostTastes {
  profile: Profile;
  by_category: CategoryProfile[];
}

/** Appréciées et moins appréciées nécessaires pour suivre le profil du type, comme dans les conseils d'achat. */
const TYPE_MIN = 3;

/** Intensités que l'hôte connecté apprécie : celles du type de la bouteille s'il est assez évalué, sinon toutes, en le disant. */
export function targetsFor(t: HostTastes, category: string | null): { axes: Record<string, number>; basis: string } {
  const own = t.by_category.find((c) => c.scope.category === category);
  const typed = own !== undefined && own.basis >= TYPE_MIN;
  const p = typed ? own : t.profile;
  const fixed = [...p.axes, ...(typed ? [] : (own?.axes ?? []))].some((a) => typeof a.correction === 'number');
  return {
    // Une ou deux bouteilles jugées ne font pas un goût : rien n'est affirmé.
    // Un niveau fixé par l'hôte vaut toujours, celui du type avant le global (décision 0098).
    axes: {
      ...Object.fromEntries(p.axes.flatMap((a) => (a.target == null || (p.basis < TYPE_MIN && typeof a.correction !== 'number') ? [] : [[a.key, a.target]]))),
      ...(typed ? {} : Object.fromEntries((own?.axes ?? []).flatMap((a) => (typeof a.correction === 'number' && a.target != null ? [[a.key, a.target]] : [])))),
    },
    basis:
      (typed ? `D’après vos évaluations en ${own.scope.category_name}` : `D’après toutes vos évaluations${category === null ? '' : ', ce type en ayant trop peu'}`) +
      (p.axes.some((a) => a.refined != null) ? `, précisées par l’analyse gardée de ${CHARLES}.` : '.') +
      (fixed ? ' Vos réglages priment.' : ''),
  };
}
