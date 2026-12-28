import { useEffect, useRef, useState } from 'react';

export interface MenuAction {
  label: string;
  onClick: () => void;
  disabled?: boolean;
}

/** Menu « … » des actions secondaires d'une barre compacte (mandat du 28.12) : s'ouvre vers le haut. */
export function ActionMenu({ actions, label = 'Autres actions' }: { actions: MenuAction[]; label?: string }) {
  const [open, setOpen] = useState(false);
  const box = useRef<HTMLDivElement>(null);
  const trigger = useRef<HTMLButtonElement>(null);

  useEffect(() => {
    if (!open) return;
    box.current?.querySelector<HTMLButtonElement>('.action-menu-list button:not(:disabled)')?.focus();
    const outside = (e: PointerEvent) => !box.current?.contains(e.target as Node) && setOpen(false);
    document.addEventListener('pointerdown', outside);
    return () => document.removeEventListener('pointerdown', outside);
  }, [open]);

  return (
    <div
      className="action-menu"
      ref={box}
      onKeyDown={(e) => {
        if (!open || e.key !== 'Escape') return;
        e.stopPropagation();
        setOpen(false);
        trigger.current?.focus();
      }}
    >
      <button ref={trigger} className="btn action-menu-trigger" type="button" aria-label={label} aria-expanded={open} onClick={() => setOpen(!open)}>
        …
      </button>
      {open && (
        <div className="action-menu-list" role="group" aria-label={label}>
          {actions.map((a) => (
            <button
              key={a.label}
              type="button"
              disabled={a.disabled}
              onClick={() => {
                setOpen(false);
                a.onClick();
              }}
            >
              {a.label}
            </button>
          ))}
        </div>
      )}
    </div>
  );
}
