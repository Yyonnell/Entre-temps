import { describe, expect, it } from 'vitest';
import { affinity, similar } from '../../resources/ts/guest/affinity';
import type { PublicBottle } from '../../resources/ts/guest/types';

const axes = [['fruite', 'Fruité'], ['boise', 'Boisé'], ['fume', 'Fumé'], ['douceur', 'Douceur']].map(([key, label]) => ({ key, label }));
const families = [{ key: 'fruite', label: 'Fruité' }, { key: 'boise', label: 'Boisé' }];
const bottle = (id: string, values: Record<string, number>, aromaFamilies: string[] = [], categoryKey = 'whisky') =>
  ({ id, name: `Fictive ${id}`, category: categoryKey, categoryKey, aromaFamilies, axes: Object.fromEntries(Object.entries(values).map(([k, value]) => [k, { value, certainty: 'sourced' }])) }) as unknown as PublicBottle;

describe('Accord avec un profil', () => {
  it('dit ce qui concorde et ce qui s’écarte', () => {
    expect(affinity(bottle('a', { fruite: 4, boise: 3, fume: 0 }), { fruite: 4, boise: 3, fume: 1 }, axes)).toEqual({ verdict: 'close', close: ['Fruité', 'Boisé', 'Fumé'], apart: [] });
    expect(affinity(bottle('b', { fruite: 1, boise: 1, fume: 5 }), { fruite: 4, boise: 4, fume: 0.5 }, axes)).toMatchObject({ verdict: 'far', apart: ['Fruité moins marqué', 'Boisé moins marqué', 'Fumé plus marqué'] });
  });
  it('ne se prononce pas sous trois axes connus des deux côtés : une inconnue n’est pas un zéro', () => {
    expect(affinity(bottle('c', { fruite: 4, boise: 3 }), { fruite: 4, boise: 3, fume: 1 }, axes).verdict).toBe('unknown');
    expect(affinity(bottle('d', { fruite: 0, boise: 0, fume: 0 }), {}, axes).verdict).toBe('unknown');
  });
});

describe('Bouteilles similaires', () => {
  const me = bottle('moi', { fruite: 4, boise: 3, fume: 0 }, ['fruite', 'boise']);
  const twin = bottle('jumelle', { fruite: 4, boise: 3, fume: 1 }, ['fruite', 'boise']);
  const far = bottle('loin', { fruite: 0, boise: 0, fume: 5 }, ['fume']);
  const blank = bottle('vide', {});
  it('garde les profils voisins, jamais elle-même, une exclue ou une fiche sans donnée', () => {
    const list = similar(me, [me, twin, far, blank], families);
    expect(list.map((n) => n.bottle.id)).toEqual(['jumelle']);
    expect(list[0].why).toEqual(['whisky', 'profil proche', 'fruité et boisé']);
    expect(similar(me, [twin], families, ['jumelle'])).toEqual([]);
  });
});
