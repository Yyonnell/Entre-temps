import { describe, expect, it } from 'vitest';
import { axisRows, MAX_COMPARE, sameTags, sameValues, suggestions, summary, toggleSelected } from '../../resources/ts/guest/compare';
import type { PublicBottle } from '../../resources/ts/guest/types';

function bottle(id: string, over: Partial<PublicBottle> = {}): PublicBottle {
  return {
    id, name: id, brand: null, expression: null, producer: null, distillery: null, bottler: null,
    bottlerType: null, category: null, categoryKey: null, subcategory: null, country: null, region: null, abv: null,
    age: null, ageYears: null, vintage: null, bottledYear: null, edition: null, batch: null, cask: null, volumeMl: null,
    character: null, description: null, nose: null, palate: null, finish: null, story: null, storyTitle: null,
    typeDetails: [], tags: [], aromaFamilies: [], signature: [], axes: {}, certainty: {}, sources: [], externalRatings: [],
    addedAt: null, photo: { thumb: null, detail: null, transparent: false }, ...over,
  };
}
const v = (value: number) => ({ value, certainty: 'sourced' as const });
const AXES = [
  { key: 'fume', label: 'Fumé' },
  { key: 'boise', label: 'Boisé' },
  { key: 'douceur', label: 'Douceur perçue' },
  { key: 'epices', label: 'Épices' },
];

describe('comparateur', () => {
  const a = bottle('A', { axes: { fume: v(0), boise: v(4), douceur: v(3) }, tags: ['Vanille', 'Boisé'] });
  const b = bottle('B', { axes: { fume: v(5), boise: v(4) }, tags: ['vanille', 'Tourbe'] });

  it('distingue inconnu et absent, et repère les différences', () => {
    const rows = axisRows([a, b], AXES);
    expect(rows.map((r) => r.key)).toEqual(['fume', 'boise', 'douceur']);
    expect(rows[0]).toMatchObject({ values: [0, 5], differs: true, spread: 5 });
    expect(rows[1]).toMatchObject({ values: [4, 4], differs: false });
    // Douceur connue d'un seul côté : pas une différence documentée.
    expect(rows[2]).toMatchObject({ values: [3, null], differs: false });
  });

  it('résume les écarts nets et les arômes communs', () => {
    const s = summary([a, b], axisRows([a, b], AXES));
    expect(s.differences).toEqual(['Fumé : plus marqué pour B']);
    expect(s.common).toEqual(['Vanille']);
  });

  it('propose des références au profil proche, jamais déjà sélectionnées', () => {
    const near = bottle('C', { axes: { fume: v(1), boise: v(4), douceur: v(3) } });
    const far = bottle('D', { axes: { fume: v(5), boise: v(0), douceur: v(0) } });
    const unknown = bottle('E');
    expect(suggestions([a], [a, near, far, unknown], AXES).map((x) => x.id)).toEqual(['C']);
  });

  it('limite la sélection à quatre références', () => {
    let list: string[] = [];
    for (const id of ['1', '2', '3', '4']) list = toggleSelected(list, id).list;
    expect(list).toHaveLength(MAX_COMPARE);
    expect(toggleSelected(list, '5')).toEqual({ list, full: true });
    expect(toggleSelected(list, '2').list).toEqual(['1', '3', '4']);
  });

  it('signale les intensités estimées par référence', () => {
    const c = bottle('C', { axes: { fume: { value: 2, certainty: 'estimated' }, boise: v(4) } });
    const rows = axisRows([a, c], AXES);
    expect(rows[0]).toMatchObject({ key: 'fume', estimated: [false, true] });
    expect(rows[1]).toMatchObject({ key: 'boise', estimated: [false, false] });
  });

  it('« Différences seulement » : textes identiques (casse, accents, espaces) et mots-clés dans le désordre', () => {
    expect(sameValues(['Vanille,  poire mûre', 'vanille, poire mure '])).toBe(true);
    expect(sameValues([null, '', undefined])).toBe(true);
    expect(sameValues(['Vanille', null])).toBe(false);
    expect(sameValues(['Vanille', 'Vanille', 'Tourbe'])).toBe(false);
    expect(sameTags([['Vanille', 'Tourbe'], ['tourbe', 'vanille']])).toBe(true);
    expect(sameTags([['Vanille'], ['Vanille', 'Tourbe']])).toBe(false);
  });
});
