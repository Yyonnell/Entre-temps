import { describe, expect, it } from 'vitest';
import type { HistoryRating } from '../../resources/ts/admin/collection/api';
import { arrange } from '../../resources/ts/admin/degustations/events';
import type { EventSummary } from '../../resources/ts/admin/degustations/types';
import { filterHistory, groupHistory, NO_FILTER } from '../../resources/ts/admin/mes-degustations/history';

const rating = (id: number, bottle: string, ratedOn: string, score100: number | null, category = 'Whisky'): HistoryRating => ({
  id, bottle: { id: bottle, name: bottle === 'b' ? 'Élixir' : 'Glen d’Or', category, status: 'available' }, ratedOn, score100,
  detail20: null, valueForMoney10: null, likedSignals: [], dislikedSignals: [], perceptions: {}, comment: null,
});
const list = [rating(1, 'a', '2026-12-30', 92), rating(2, 'a', '2026-12-30', 85), rating(3, 'b', '2025-06-01', null, 'Rhum')];
const ids = (l: HistoryRating[]) => l.map((r) => r.id);

describe('Mes dégustations (gestion)', () => {
  it('cherche sans accents, y compris par marque, et filtre par catégorie, période et note', () => {
    const f = (patch: object) => ids(filterHistory(list, { ...NO_FILTER, ...patch }, '2026-12-31', (id) => (id === 'b' ? 'Maison Fictive' : null)));
    expect(f({})).toEqual([1, 2, 3]);
    expect(f({ query: 'elixir' })).toEqual([3]);
    expect(f({ query: 'fictive' })).toEqual([3]);
    expect(f({ category: 'Rhum' })).toEqual([3]);
    expect(f({ period: '30' })).toEqual([1, 2]);
    expect(f({ period: 'a2025' })).toEqual([3]);
    expect(f({ score: '80' })).toEqual([2]);
    expect(f({ score: 'aucune' })).toEqual([3]);
  });

  it('garde deux évaluations du même jour, par date comme par bouteille', () => {
    expect(groupHistory(list, 'date').map((g) => [g.key, ids(g.items)])).toEqual([['2026-12-30', [1, 2]], ['2025-06-01', [3]]]);
    expect(groupHistory(list, 'bouteille').map((g) => [g.key, ids(g.items)])).toEqual([['a', [1, 2]], ['b', [3]]]);
  });
});

describe('Dégustations organisées (gestion)', () => {
  const e = (id: string, status: EventSummary['status'], held_on: string | null): EventSummary => ({ id, title: `Soirée ${id}`, held_on, theme: null, level: null, mode: 'classique', status, notes: null });
  const events = [e('fin1', 'terminee', '2026-01-01'), e('fin2', 'terminee', '2026-11-01'), e('sansdate', 'brouillon', null), e('loin', 'brouillon', '2027-03-01'), e('ce-soir', 'brouillon', '2026-12-31'), e('passe', 'brouillon', '2026-12-01'), e('live', 'en_cours', '2026-12-31')];
  it('range : en cours, à venir, brouillons, terminées récentes d’abord', () => {
    expect(arrange(events, '2026-12-31', 'toutes', '').map((x) => x.id)).toEqual(['live', 'ce-soir', 'loin', 'passe', 'sansdate', 'fin2', 'fin1']);
    expect(arrange(events, '2026-12-31', 'a_venir', '').map((x) => x.id)).toEqual(['ce-soir', 'loin']);
    expect(arrange(events, '2026-12-31', 'toutes', 'soiree FIN1').map((x) => x.id)).toEqual(['fin1']);
  });
});
