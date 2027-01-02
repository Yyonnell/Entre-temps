import { useEffect, useRef, type ReactNode } from 'react';

/**
 * Dégustation organisée ouverte par-dessus Mon carnet, comme une fiche : plein écran sur téléphone. La page en dessous
 * reste montée, avec sa position et ses soirées dépliées ; le focus lui est rendu à la fermeture.
 */
export function EveningWindow({ back, covered, onClose, children }: {
  /** Page du carnet retrouvée en fermant. */
  back: string;
  /** Une fiche est ouverte par-dessus : Échap la concerne. */
  covered: boolean;
  onClose: () => void;
  children: ReactNode;
}) {
  const dialog = useRef<HTMLDivElement>(null);
  useEffect(() => {
    const from = document.activeElement instanceof HTMLElement ? document.activeElement : null;
    const overflow = document.body.style.overflow;
    document.body.style.overflow = 'hidden';
    dialog.current?.focus({ preventScroll: true });
    return () => {
      document.body.style.overflow = overflow;
      window.setTimeout(() => from?.isConnected && from.focus({ preventScroll: true }), 0);
    };
  }, []);
  useEffect(() => {
    if (covered) return;
    const onKey = (e: KeyboardEvent) => e.key === 'Escape' && !e.defaultPrevented && onClose();
    window.addEventListener('keydown', onKey);
    return () => window.removeEventListener('keydown', onKey);
  }, [covered, onClose]);
  return (
    <div className="fiche-backdrop">
      <div className="fiche evening" role="dialog" aria-modal="true" aria-label="Dégustation organisée" tabIndex={-1} ref={dialog} data-testid="fenetre-degustation">
        <div className="fiche-bar">
          <button type="button" className="link back-link" onClick={onClose}>
            ‹ {back}
          </button>
          <button type="button" className="round" aria-label="Fermer la dégustation" onClick={onClose}>
            ×
          </button>
        </div>
        <div className="fiche-scroll carnet">{children}</div>
      </div>
    </div>
  );
}
