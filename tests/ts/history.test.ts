import { describe, expect, it } from 'vitest';
import { sameBottle, summarize, timeline } from '../../resources/ts/guest/history';
import { activeEvents, visitKey, type EventSummary } from '../../resources/ts/guest/events';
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

describe('Soirées terminées dans Mes dégustations', () => {
  const visit = (id: string, account: boolean, held_on: string | null = '2026-11-02'): EventSummary => ({ id, title: `Soirée ${id}`, held_on, theme: null, mode: 'classique', status: 'terminee', account });

  it('garde une carte à une soirée sans bouteille au carnet, une seule fois, et jamais parmi les individuelles', () => {
    const list = [t('a', '2026-12-24', { event: 'Noël', eventId: 'e1', eventOpen: true })];
    const visits = [visit('e1', true), visit('e1', false), visit('e9', false), visit('e8', false, null)];
    const all = timeline(list, 'organised', () => true, visits);
    expect(all.map((e) => (e.type === 'event' ? [e.id, e.all.length, e.visits.length] : e))).toEqual([['e1', 1, 2], ['e9', 0, 1], ['e8', 0, 1]]);
    expect(timeline(list, 'own', () => true, visits)).toEqual([]);
    expect(timeline(list, 'all', () => false, visits, (title) => title === 'Soirée e9').map((e) => (e.type === 'event' ? e.id : ''))).toEqual(['e9']);
  });

  it('propose de reprendre ce qui est actif, une fois par dégustation, en cours d’abord', () => {
    const events = [{ ...visit('b', true), status: 'brouillon' as const }, { ...visit('a', true), status: 'en_cours' as const }, { ...visit('a', false), status: 'en_cours' as const }, visit('z', true)];
    expect(activeEvents(events).map(visitKey)).toEqual(['a', 'b']);
    expect(activeEvents([{ ...visit('a', false), status: 'en_cours' }]).map(visitKey)).toEqual(['a:appareil']);
  });
});
