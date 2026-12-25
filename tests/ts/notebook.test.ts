import { describe, expect, it } from 'vitest';
import { filterTastings, groupByDate, todayInZurich, type Tasting } from '../../resources/ts/guest/notebook';

const t = (id: string, name: string, tastedOn: string, rating: number | null = null): Tasting => ({
  id,
  bottle: { id: null, name, state: 'available' },
  tastedOn,
  rating,
  comment: null,
  flavors: [],
});

describe('Mon carnet', () => {
  it('regroupe par date, de la plus récente à la plus ancienne', () => {
    const groups = groupByDate([t('a', 'Glen', '2025-12-20'), t('b', 'Kumo', '2026-12-24'), t('c', 'Rhum', '2025-12-20')]);
    expect(groups.map((g) => g.date)).toEqual(['2026-12-24', '2025-12-20']);
    expect(groups[1].items.map((i) => i.id)).toEqual(['a', 'c']);
  });

  it('recherche sans accents ni casse et filtre les coups de cœur', () => {
    const list = [t('a', 'Glen d’Or', '2025-12-20', 5), t('b', 'Élixir', '2025-12-21', 3), t('c', 'Kumo', '2025-12-22')];
    expect(filterTastings(list, 'elix', false, new Set()).map((x) => x.id)).toEqual(['b']);
    expect(filterTastings(list, '', true, new Set()).map((x) => x.id)).toEqual(['a']);
    expect(filterTastings(list, '', true, new Set(['Kumo'])).map((x) => x.id)).toEqual(['a', 'c']);
  });

  it('donne la date du jour à Zurich', () => {
    // 31.12 23h30 UTC = 1er janvier à Zurich.
    expect(todayInZurich(new Date('2026-12-31T23:30:00Z'))).toBe('2027-01-01');
  });
});
