import { describe, expect, it } from 'vitest';
import { sameBottle, summarize, timeline } from '../../resources/ts/guest/history';
import type { Tasting } from '../../resources/ts/guest/notebook';

const t = (id: string, tastedOn: string, extra: Partial<Tasting> = {}): Tasting => ({
  id, bottle: { id: null, key: 'k', name: 'Glen', state: 'available' }, tastedOn, rating: null, comment: null, flavors: [], perceptions: {}, ...extra,
});
const all = () => true;

describe('Mes évaluations d’une bouteille', () => {
  it('compte à part les dégustations, les avis et les notes, sans compter un verre prévu', () => {
    const s = summarize([t('a', '2026-12-24', { rating: 5 }), t('b', '2026-12-20', { rating: 2 }), t('c', '2026-12-21', { comment: 'Doux' }), t('d', '2026-12-22'), t('e', '2026-12-31', { planned: true })]);
    expect(s).toMatchObject({ tastings: 4, opinions: 3, ratings: 2, average: 3.5 });
    expect(s.points.map((p) => p.id)).toEqual(['b', 'a']);
    expect(summarize([t('d', '2026-12-22')])).toMatchObject({ ratings: 0, average: null, points: [] });
  });

  it('ne rapproche que par repère, jamais par nom', () => {
    const of = { id: null, key: 'k', name: 'Glen' };
    expect(sameBottle(of, { id: null, key: 'k', name: 'Glen (renommé)', state: 'finished' })).toBe(true);
    expect(sameBottle(of, { id: null, key: 'autre', name: 'Glen', state: 'finished' })).toBe(false);
    expect(sameBottle({ ...of, key: null }, { id: null, key: null, name: 'Glen', state: 'removed' })).toBe(false);
  });
});

describe('Mes dégustations', () => {
  const list = [
    t('a', '2026-12-24', { event: 'Noël', eventId: 'e1' }),
    t('b', '2026-12-24', { event: 'Noël', eventId: 'e1', rating: 5 }),
    t('c', '2026-12-24', { event: 'Noël', eventId: 'e2' }),
    t('d', '2026-12-30'),
    t('e', '2025-01-01', { event: 'Ancienne' }),
  ];

  it('réunit une soirée par son repère et garde les autres seules', () => {
    const entries = timeline(list, 'all', all);
    expect(entries.map((e) => (e.type === 'event' ? e.id : e.tasting.id))).toEqual(['d', 'e1', 'e2', 'e']);
    expect(entries[1]).toMatchObject({ title: 'Noël', items: [{ id: 'a' }, { id: 'b' }] });
  });

  it('filtre par type puis par état, sans perdre le total de la soirée', () => {
    expect(timeline(list, 'own', all).map((e) => e.type === 'one' && e.tasting.id)).toEqual(['d']);
    expect(timeline(list, 'organised', all)).toHaveLength(3);
    const [only] = timeline(list, 'organised', (x) => x.rating === 5);
    expect(only).toMatchObject({ id: 'e1', items: [{ id: 'b' }] });
    expect(only!.type === 'event' && only!.all).toHaveLength(2);
  });
});
