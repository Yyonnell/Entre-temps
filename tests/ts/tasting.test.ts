import { describe, expect, it } from 'vitest';
import { differences, groupAromas, ranking, type RecapRow } from '../../resources/ts/shared/tasting';

const axes = [
  { key: 'smoky', label: 'Fumé' },
  { key: 'woody', label: 'Boisé' },
];
const row = (position: number, average: number | null, extra: Partial<RecapRow> = {}, aromas: Record<string, number> = {}): RecapRow => ({
  position,
  name: `B${position}`,
  results: { count: average === null ? 0 : 3, unrated: 0, average, favourites: 0, skipped: 0, missing: 0, aromas },
  ...extra,
});

describe('bilan d’une dégustation', () => {
  it('classe les seules bouteilles notées ; égalité au même rang', () => {
    const r = ranking([row(1, 3), row(2, null), row(3, 4.5), row(4, 3)]);
    expect(r.map((x) => [x.position, x.rank])).toEqual([[3, 1], [1, 2], [4, 2]]);
  });

  it('ne compare un arôme que s’il est renseigné des deux côtés, zéro compris', () => {
    const r = row(1, 4, { mine: { rating: 4, perceptions: { smoky: 0 } } }, { smoky: 3, woody: 4 });
    expect(differences(r, axes)).toEqual(['Fumé : toi absent, groupe moyen']);
    expect(differences(row(1, 4, {}, { smoky: 3 }), axes)).toEqual([]);
    expect(groupAromas(r, axes)).toBe('Fumé moyen · Boisé marqué');
    expect(differences(row(1, 4, { mine: { rating: null, perceptions: { smoky: 3 } } }, { smoky: 3.4 }), axes)).toEqual([]);
  });
});
