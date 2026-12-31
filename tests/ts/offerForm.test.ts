import { describe, expect, it } from 'vitest';
import { EMPTY, type Form, fill, hasOwn, otherBottle, readItem, sameBottle, takeBack, withoutEstimate } from '../../resources/ts/admin/conseils/offerForm';

const first: Form = {
  ...EMPTY,
  offer: 'Rhum A',
  category: 'rhum',
  abv: '40',
  price: '80',
  volume: '70',
  axes: { fruite: 4 },
  origin: { category: 'nom', abv: 'estime', price: 'saisi', volume: 'offre', profile: 'saisi' },
};
const item = { price_chf: 300, volume_cl: 70, abv: 42, bundle: true };

describe('offre : les valeurs d’une bouteille ne passent jamais à une autre', () => {
  it('efface tout, même la saisie, quand la bouteille décrite change', () => {
    expect(otherBottle(first, true)).toEqual({ ...EMPTY, offer: 'Rhum A' });
  });
  it('garde la saisie faite avant toute analyse', () => {
    const f = otherBottle(first, false);
    expect([f.price, f.volume, f.category, f.axes]).toEqual(['80', '', '', { fruite: 4 }]);
  });
  it('garde la saisie et l’offre quand le nom de la même bouteille est corrigé', () => {
    const f = sameBottle(first);
    expect([f.price, f.volume, f.category, f.abv]).toEqual(['80', '70', '', '']);
  });
  it('reprend à la demande, sans écraser ce qui a été saisi depuis', () => {
    const f = takeBack({ ...EMPTY, offer: 'Rhum B', price: '55', origin: { price: 'saisi' } }, first);
    expect([f.offer, f.price, f.volume, f.abv, f.axes]).toEqual(['Rhum B', '55', '70', '', { fruite: 4 }]);
    expect(hasOwn(first)).toBe(true);
    expect(hasOwn(EMPTY)).toBe(false);
  });
  it('ne mélange pas deux estimations', () => {
    expect(fill(withoutEstimate(first), { abv: null }, 'estime').abv).toBe('');
  });
});

describe('offre : lot', () => {
  it('laisse le prix et le format d’une bouteille inconnus, montant du lot à part', () => {
    const f = readItem(EMPTY, item, 'offre');
    expect([f.price, f.volume, f.abv, f.lot]).toEqual(['', '', '42', { price: 300 }]);
  });
  it('compare d’emblée au prix d’une bouteille quand un lot attesté donne prix et format', () => {
    const pack = { ...item, price_chf: 210, packs: [{ quantity: 3, price_chf: 210, unit_chf: 70 }] };
    const f = readItem({ ...EMPTY, price: '210', origin: { price: 'saisi' } }, pack, 'offre');
    expect([f.price, f.volume, f.lot]).toEqual(['70', '70', { price: 210, quantity: 3, unit: 70, used: true }]);
    // Format d'une bouteille incertain, ou contenu mêlé : rien n'est repris.
    expect([readItem(EMPTY, { ...pack, volume_cl: null }, 'offre').price, readItem(EMPTY, { ...pack, packs: [{ quantity: 2, price_chf: 210, unit_chf: null }] }, 'offre').price]).toEqual(['', '']);
    // Un prix saisi reste.
    expect(readItem({ ...EMPTY, price: '65', origin: { price: 'saisi' } }, pack, 'offre')).toMatchObject({ price: '65', lot: { price: 210, unit: 70 } });
  });
  it('retire un prix saisi égal à celui du lot, garde celui d’une seule bouteille', () => {
    const typed = (price: string): Form => ({ ...EMPTY, price, origin: { price: 'saisi' } });
    expect(readItem(typed('300'), item, 'capture').price).toBe('');
    expect(readItem(typed('55'), item, 'capture').price).toBe('55');
  });
});
