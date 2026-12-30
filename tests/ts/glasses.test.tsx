import { cleanup, fireEvent, render, screen, within } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { EventDetail, Glass } from '../../resources/ts/guest/events';
import { Glasses } from '../../resources/ts/guest/Glasses';
import { unfinished } from '../../resources/ts/guest/unfinished';
import type { GroupResults } from '../../resources/ts/shared/tasting';
import { TastingRecap } from '../../resources/ts/shared/TastingRecap';

const axes = [{ key: 'fume', label: 'Fumé' }];
const glass = (key: string, position: number, extra: Partial<Glass> = {}): Glass => ({ key, position, revealed: false, rating: null, comment: null, perceptions: {}, skipped: false, in_notebook: false, ...extra });
const event = (glasses: Glass[], extra: Partial<EventDetail> = {}): EventDetail => ({
  id: 'e', title: 'Soirée', held_on: null, theme: null, mode: 'aveugle', status: 'en_cours', account: false, participants: 3, current: null, name: null, axes, glasses, ...extra,
});
const results = (extra: Partial<GroupResults> = {}): GroupResults => ({ count: 0, unrated: 0, average: null, favourites: 0, skipped: 0, missing: 0, aromas: {}, ...extra });
const view = (e: EventDetail, onRate = vi.fn(), onAdd: ((g: Glass) => void) | null = null) => (
  <Glasses event={e} open={e.status === 'en_cours'} busy={false} onRate={onRate} onAdd={onAdd} onOpen={vi.fn()} />
);
const comment = () => screen.getByLabelText<HTMLInputElement>('Commentaire');

Element.prototype.scrollIntoView = vi.fn();
afterEach(() => {
  cleanup();
  unfinished.clear();
});

describe('verres dont l’ordre change', () => {
  it.each([
    ['avec une étape de l’hôte', 1, 2],
    ['sans étape de l’hôte', null, null],
  ])('garde le verre de l’avis commencé, %s', (_, before, after) => {
    const onRate = vi.fn();
    const { rerender } = render(view(event([glass('a', 1), glass('b', 2)], { current: before }), onRate));
    fireEvent.change(comment(), { target: { value: 'Miel' } });
    rerender(view(event([glass('b', 1), glass('a', 2)], { current: after }), onRate));
    expect(comment().value).toBe('Miel');
    expect(within(screen.getAllByTestId('verre')[1]).getByLabelText('Commentaire')).toBe(comment());
    fireEvent.click(screen.getByText('Enregistrer'));
    expect(onRate.mock.calls[0][0]).toMatchObject({ key: 'a', position: 2 });
  });

  it('ajoute au carnet le verre affiché, avec son repère', () => {
    const onAdd = vi.fn();
    const known = { revealed: true, can_add: true, name: 'A' };
    const { rerender } = render(view(event([glass('a', 1, known), glass('b', 2)], { current: 1 }), vi.fn(), onAdd));
    rerender(view(event([glass('b', 1), glass('a', 2, known)], { current: 2 }), vi.fn(), onAdd));
    fireEvent.click(screen.getByText('Ajouter à mon carnet'));
    expect(onAdd.mock.calls[0][0]).toMatchObject({ key: 'a', position: 2 });
  });

  it('ne propose aucun ajout au participant dont les verres entrent d’eux-mêmes au carnet', () => {
    render(view(event([glass('a', 1, { revealed: true, can_add: true, name: 'A', in_notebook: true })], { current: 1, account: true, auto_notebook: true })));
    expect(screen.queryByText('Ajouter à mon carnet')).toBeNull();
    expect(screen.getByText('Dans ton carnet.')).toBeTruthy();
  });

  it('suit l’étape de l’hôte quand rien n’est commencé, même après avoir tout replié', () => {
    const glasses = [glass('a', 1), glass('b', 2)];
    const { rerender } = render(view(event(glasses, { current: 1 })));
    fireEvent.click(screen.getByText('Verre 1'));
    expect(screen.queryByLabelText('Commentaire')).toBeNull();
    rerender(view(event(glasses, { current: 2 })));
    expect(within(screen.getAllByTestId('verre')[1]).getByLabelText('Commentaire')).toBeTruthy();
  });
});

describe('bilan sans note', () => {
  it('ne compte pas « pas goûté » comme évalué', () => {
    const glasses = [glass('a', 1, { skipped: true }), glass('b', 2, { perceptions: { fume: 3 } })];
    const { rerender } = render(view(event(glasses)));
    expect(screen.getByText(/1 sur 2 évalué/).textContent).toContain('1 pas goûté');
    rerender(view(event([glasses[0]], { status: 'terminee' })));
    expect(screen.getByTestId('bilan').textContent).toContain('Aucun avis donné. 1 pas goûté.');
  });

  it('garde les arômes et distingue les réponses, sans moyenne', () => {
    render(
      <TastingRecap
        axes={axes}
        rows={[
          { position: 1, name: 'A', results: results({ unrated: 3, skipped: 1, missing: 2, aromas: { fume: 3 } }), mine: { rating: null, perceptions: { fume: 1 } } },
          { position: 2, name: 'B', results: results({ missing: 6 }) },
        ]}
      />,
    );
    const [a, b] = screen.getAllByRole('listitem').map((li) => li.textContent);
    expect(a).toContain('3 avis sans note · 1 pas goûté · 2 sans avis');
    expect(a).toContain('Perçu par le groupe : Fumé moyen');
    expect(a).toContain('toi');
    expect(b).toContain('6 sans avis');
    expect(b).not.toContain('Perçu');
    expect(screen.getByText('Aucune bouteille notée.')).toBeTruthy();
  });
});
