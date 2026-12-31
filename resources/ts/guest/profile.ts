import type { EnabledProfile } from './notebook';

/** Avis marqués nécessaires pour parler d'un profil, comme pour un type de spiritueux côté serveur. */
const MIN = 3;

/**
 * Synthèse tirée des seuls axes étayés : au moins deux bouteilles appréciées, ou une correction de l'invité. Un axe aussi présent
 * dans ce qu'il apprécie moins ne le distingue pas : il est dit partagé, jamais présenté comme un goût. Aucun texte n'est inventé.
 */
export function tasteSummary(p: EnabledProfile) {
  const judged = p.basis.liked + p.basis.disliked;
  const own = (a: EnabledProfile['axes'][number]) => typeof a.correction === 'number';
  const mixed = p.axes.filter((a) => !own(a) && a.effective !== null && a.trend === null && a.liked.length > 0 && a.disliked.length > 0);
  const solid = p.axes.filter((a) => a.effective !== null && !mixed.includes(a) && (own(a) || a.liked.length >= 2));
  const names = (list: typeof solid) => list.map((a) => a.label.toLowerCase());
  const high = names([...solid].filter((a) => a.effective! >= 4).sort((a, b) => b.effective! - a.effective!)).slice(0, 3);
  const low = names([...solid].filter((a) => a.effective! <= 2).sort((a, b) => a.effective! - b.effective!)).slice(0, 2);
  const min = p.type?.min ?? MIN;
  return {
    judged,
    high,
    low,
    mixed: judged < min ? [] : names(mixed).slice(0, 2),
    building: judged < min || solid.length + mixed.length === 0,
    /** Un type trop peu évalué ne montre aucune échelle : ce serait un profil par trop fragile. */
    hidden: p.axes.length === 0 || (p.type !== undefined && judged < p.type.min),
  };
}
