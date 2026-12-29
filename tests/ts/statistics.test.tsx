import { act, cleanup, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const requestJson = vi.fn();
vi.mock('../../resources/ts/shared/http', () => ({ requestJson: (...args: unknown[]) => requestJson(...args) }));

import { StatisticsPage } from '../../resources/ts/admin/statistiques/StatisticsPage';

const kpi = (count = 0, ids: string[] = []) => ({ count, ids });
const bar = (label: string, count: number, ids: string[], unknown = false) => ({ label, count, ids, ...(unknown ? { unknown } : {}) });

function stats(over: { scope?: 'moi' | 'couple'; mean?: number | null; purchases?: object; byCountry?: object[]; byCategory?: object[] } = {}) {
  return {
    bottles: { b1: { name: 'Référence fictive', active: true, onCard: true } },
    overview: { mean: null, scored: 0, rated: kpi(), favorites: kpi() },
    collection: {
      kpis: { active: kpi(1, ['b1']), finished: kpi(), onCard: kpi(1, ['b1']), unpublished: kpi() },
      byCategory: [bar('Whisky', 1, ['b1'])],
      byCountry: over.byCountry ?? [bar('Non renseigné', 1, ['b1'], true)],
      byAge: [],
      byFamily: [],
      byYear: [],
    },
    tastes: {
      scope: over.scope ?? 'moi',
      coupleAvailable: true,
      hosts: ['Hôte A', 'Hôte B'],
      kpis: { rated: kpi(1, ['b1']), favorites: kpi(), repurchaseYes: kpi(), repurchaseMaybe: kpi(), repurchaseNo: kpi() },
      mean: over.mean ?? 0,
      scored: 1,
      buckets: [],
      liked: [],
      disliked: [],
      byCategory: over.byCategory ?? [{ label: 'Whisky', rated: 1, mean: 0, ids: ['b1'] }],
      topRated: [],
      bestValue: [],
    },
    purchases: {
      activeTotalChf: null,
      activePricedBottles: 0,
      activeUnpricedBottles: 1,
      activeUnpricedPurchases: 1,
      allTotalChf: null,
      unpricedCount: 1,
      count: 1,
      pricedCount: 0,
      undated: 0,
      meanPriceChf: null,
      byYear: [],
      byMonth: [],
      history: [],
      historyLimit: 50,
      ...over.purchases,
    },
    guests: { notebookEnabled: false, kpis: { tastings: kpi(), guests: kpi(), favorites: kpi(), events: kpi() }, ratings: [], unrated: 0, mostTasted: [], mostLiked: [], comparison: [] },
  };
}

function deferred<T>() {
  let resolve!: (v: T) => void;
  const promise = new Promise<T>((r) => (resolve = r));
  return { promise, resolve };
}

describe('Statistiques (lot 8c)', () => {
  beforeEach(() => {
    requestJson.mockReset();
    window.history.replaceState(null, '', '/gestion/statistiques');
  });
  afterEach(cleanup);

  it('montre « Non renseigné » avec ses références même quand rien d’autre n’est connu', async () => {
    requestJson.mockResolvedValue(stats());
    render(<StatisticsPage />);
    const figure = await screen.findByRole('figure', { name: 'Par origine (disponibles)' });
    expect(figure.textContent).toContain('Aucune origine renseignée.');
    fireEvent.click(figure.querySelector('button')!);
    expect(screen.getByTestId('stats-selection').textContent).toContain('Référence fictive');
  });

  it('affiche une moyenne réellement égale à 0 et une somme inconnue sans prix', async () => {
    requestJson.mockResolvedValue(stats());
    window.history.replaceState(null, '', '/gestion/statistiques?onglet=gouts');
    render(<StatisticsPage />);
    const figure = await screen.findByRole('figure', { name: 'Catégories préférées (note moyenne)' });
    expect(figure.textContent).toContain('0/100');
    expect(figure.textContent).not.toContain('Aucune note');

    fireEvent.click(screen.getByRole('tab', { name: 'Achats' }));
    expect(screen.queryByText(/CHF\s*0/)).toBeNull();
    expect(screen.getByTestId('stats-active-total-hint').textContent).toBe('Aucun prix saisi');
  });

  it('signale une somme partielle quand des achats n’ont pas de prix', async () => {
    requestJson.mockResolvedValue(stats({ purchases: { activeTotalChf: 0, activePricedBottles: 1, activeUnpricedBottles: 0, allTotalChf: 0, pricedCount: 1, count: 2 } }));
    window.history.replaceState(null, '', '/gestion/statistiques?onglet=achats');
    render(<StatisticsPage />);
    const hint = await screen.findByTestId('stats-active-total-hint');
    expect(hint.textContent).toContain('somme partielle : 1 achat(s) sans prix');
    expect(screen.getByText(/partiel : 1 achat\(s\) sans prix/)).toBeTruthy();
  });

  it('une réponse obsolète n’écrase jamais la vue demandée, et le détail de l’ancien périmètre se ferme', async () => {
    const first = deferred<unknown>();
    const couple = deferred<unknown>();
    const back = deferred<unknown>();
    requestJson.mockReturnValueOnce(first.promise).mockReturnValueOnce(couple.promise).mockReturnValueOnce(back.promise);
    window.history.replaceState(null, '', '/gestion/statistiques?onglet=gouts');
    render(<StatisticsPage />);
    await act(async () => first.resolve(stats({ scope: 'moi', mean: 81 })));
    fireEvent.click(screen.getByRole('button', { name: /Références évaluées/ }));
    expect(screen.getByTestId('stats-selection')).toBeTruthy();

    // Vue couple puis retour immédiat à « Mes chiffres » : la réponse couple arrive en dernier.
    fireEvent.click(screen.getByRole('button', { name: 'Vue couple' }));
    expect(screen.queryByTestId('stats-selection')).toBeNull();
    expect(screen.getByText('Chargement…')).toBeTruthy();
    fireEvent.click(screen.getByRole('button', { name: 'Mes chiffres' }));
    await act(async () => back.resolve(stats({ scope: 'moi', mean: 82 })));
    await act(async () => couple.resolve(stats({ scope: 'couple', mean: 99 })));

    expect(requestJson.mock.calls.map((c) => c[1])).toEqual(['/gestion/api/statistiques', '/gestion/api/statistiques?vue=couple', '/gestion/api/statistiques']);
    expect(screen.getByText('82')).toBeTruthy();
    expect(screen.queryByText('99')).toBeNull();
    expect(screen.queryByText(/Vue couple :/)).toBeNull();
    expect(screen.queryByText('Chargement…')).toBeNull();
  });
});
