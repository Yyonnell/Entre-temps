import { describe, expect, it } from 'vitest';
import { axisRows, hostLines, MAX_COMPARE, sameTags, sameValues, suggestions, summary, toggleSelected } from '../../resources/ts/guest/compare';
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

  it('ne conclut pas sans données, et le dit quand elles sont partielles', () => {
    const empty = bottle('E');
    expect(summary([a, empty], axisRows([a, empty], AXES)).basis).toBe('none');
    const some = bottle('F', { axes: { fume: v(0), boise: v(4) } });
    expect(summary([a, some], axisRows([a, some], AXES)).basis).toBe('partial');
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

describe('comparateur : l’avis des hôtes par auteur (lot 8b-2)', () => {
  it('ne fusionne jamais deux auteurs au même nom et garde les publications partielles', () => {
    const a = bottle('a', { hosts: [{ key: 'h1', name: 'Hôte fictif', score: 90, comment: null, favorite: null }, { key: 'h2', name: 'Hôte fictif', score: 70, comment: 'B seul', favorite: null }] });
    const b = bottle('b', { hosts: [{ key: 'h2', name: 'Hôte fictif', score: 60, comment: null, favorite: null }] });
    const c = bottle('c');
    const lines = hostLines([a, b, c]);
    expect(lines.map((l) => [l.key, l.label])).toEqual([
      ['h1', 'Hôte fictif (1)'],
      ['h2', 'Hôte fictif (2)'],
    ]);
    expect(lines[0].scores).toEqual([90, null, null]);
    expect(lines[1].scores).toEqual([70, 60, null]);
    expect(lines[1].comments).toEqual(['B seul', null, null]);
  });
  it('garde le nom seul quand il est unique', () => {
    expect(hostLines([bottle('a', { hosts: [{ key: 'h1', name: 'ton hôte', score: 80, comment: null, favorite: null }] })])[0].label).toBe('ton hôte');
  });
});
