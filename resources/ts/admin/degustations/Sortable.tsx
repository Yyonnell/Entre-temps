import { useRef, useState, type KeyboardEvent, type PointerEvent, type ReactNode } from 'react';

/** Place `from` à la position `to`. */
export function moved<T>(list: T[], from: number, to: number): T[] {
  const next = [...list];
  const [item] = next.splice(from, 1);
  next.splice(Math.max(0, Math.min(list.length - 1, to)), 0, item);
  return next;
}

/**
 * Liste ordonnée par glisser-déposer, au doigt ou à la souris, avec la même action au clavier (flèches sur la poignée)
 * et par les boutons Monter et Descendre. L'ordre n'est envoyé qu'au dépôt.
 */
export function Sortable<T extends { item: number; name: string }>({ items, disabled, onOrder, children }: {
  items: T[];
  disabled: boolean;
  onOrder: (order: number[]) => void;
  children: (item: T, index: number) => ReactNode;
}) {
  const list = useRef<HTMLOListElement>(null);
  const [drag, setDrag] = useState<{ id: number; order: T[] } | null>(null);
  const shown = drag?.order ?? items;

  const start = (e: PointerEvent<HTMLButtonElement>, id: number) => {
    if (disabled || e.button !== 0) return;
    e.currentTarget.setPointerCapture(e.pointerId);
    setDrag({ id, order: items });
  };
  const over = (e: PointerEvent) => {
    if (!drag || !list.current) return;
    const from = drag.order.findIndex((i) => i.item === drag.id);
    const rows = Array.from(list.current.children).map((row) => row.getBoundingClientRect());
    // Une ligne cède sa place quand le doigt dépasse son milieu.
    let to = from;
    while (to > 0 && e.clientY < rows[to - 1].top + rows[to - 1].height / 2) to -= 1;
    while (to < rows.length - 1 && e.clientY > rows[to + 1].top + rows[to + 1].height / 2) to += 1;
    if (to !== from) setDrag({ ...drag, order: moved(drag.order, from, to) });
  };
  const drop = () => {
    if (!drag) return;
    const order = drag.order.map((i) => i.item);
    setDrag(null);
    if (order.join() !== items.map((i) => i.item).join()) onOrder(order);
  };
  const step = (index: number, delta: number) => {
    if (disabled || index + delta < 0 || index + delta >= items.length) return;
    onOrder(moved(items, index, index + delta).map((i) => i.item));
  };
  const onKey = (e: KeyboardEvent, index: number) => {
    if (e.key !== 'ArrowUp' && e.key !== 'ArrowDown') return;
    e.preventDefault();
    step(index, e.key === 'ArrowUp' ? -1 : 1);
  };

  return (
    <ol className="sortable" ref={list}>
      {shown.map((i, index) => (
        <li key={i.item} className={drag?.id === i.item ? 'dragging' : undefined} data-testid="degustation-reference">
          <button
            type="button"
            className="sort-handle"
            aria-label={`Déplacer ${i.name}, position ${index + 1} sur ${shown.length}`}
            onPointerDown={(e) => start(e, i.item)}
            onPointerMove={over}
            onPointerUp={drop}
            onPointerCancel={() => setDrag(null)}
            onKeyDown={(e) => onKey(e, index)}
          >
            <span aria-hidden="true">⠿</span>
          </button>
          {children(i, index)}
          <span className="sort-steps">
            <button type="button" aria-label={`Monter ${i.name}`} disabled={disabled || index === 0} onClick={() => step(index, -1)}>
              ▲
            </button>
            <button type="button" aria-label={`Descendre ${i.name}`} disabled={disabled || index === shown.length - 1} onClick={() => step(index, 1)}>
              ▼
            </button>
          </span>
        </li>
      ))}
    </ol>
  );
}
