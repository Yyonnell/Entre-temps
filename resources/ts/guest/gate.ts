/**
 * Arbitrage entre les deux sources de l'état de pause de « Me conseiller » (revues ChatGPT des PR 59 et 60) :
 * la vérification légère `GET /api/card/conseil` et le catalogue complet. Chaque vérification légère reçoit un
 * numéro croissant ; un catalogue retient le dernier numéro attribué à son départ (`startedAt`).
 *
 * - `light` : une vérification légère au moins aussi récente que le départ du catalogue a déjà été appliquée
 *   (numéro égal ou supérieur, même si elle était en vol au départ) : elle garde la pause et les exclusions.
 * - `pending` : une vérification légère demandée après le départ du catalogue est encore en vol : elle décidera.
 * - `catalog` : rien de plus récent que le catalogue ; il fait foi, et les vérifications plus anciennes encore
 *   en vol doivent être ignorées.
 */
export type GateSource = 'light' | 'pending' | 'catalog';

export function arbitrate(startedAt: number, currentSeq: number, lastAppliedSeq: number | null): GateSource {
  if (lastAppliedSeq !== null && lastAppliedSeq >= startedAt) return 'light';
  if (currentSeq > startedAt) return 'pending';
  return 'catalog';
}
