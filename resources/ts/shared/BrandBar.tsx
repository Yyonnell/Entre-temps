import { useLayoutEffect, useRef, type ReactNode, type RefObject } from 'react';

/** Distance de défilement sur laquelle le bandeau passe de l'état déployé à l'état compact. */
const RANGE = 120;
const still = () => window.matchMedia('(prefers-reduced-motion: reduce)').matches;

/**
 * Bandeau de marque commun aux invités et à la gestion : déployé en haut de page, il reste visible au défilement, se compacte
 * et son logo glisse à gauche. Il est fixe ; la place qu'il occupe déployé est réservée, le contenu ne saute donc jamais.
 * Animations réduites : deux états, sans glissement.
 */
function useBrandBar(linked: boolean) {
  const bar = useRef<HTMLElement>(null);
  const logo = useRef<HTMLImageElement>(null);
  const room = useRef<HTMLDivElement>(null);
  useLayoutEffect(() => {
    let frame = 0;
    const update = () => {
      frame = 0;
      const header = bar.current;
      const img = logo.current;
      if (!header || !img) return;
      const at = Math.min(1, Math.max(0, window.scrollY / RANGE));
      const p = still() ? Math.round(at) : at;
      header.style.setProperty('--p', p.toFixed(3));
      const style = getComputedStyle(header);
      const centred = style.getPropertyValue('--centred').trim() === '1';
      const pad = parseFloat(style.paddingLeft) || 0;
      const shift = centred ? Math.max(0, (header.clientWidth - 2 * pad - img.getBoundingClientRect().width) / 2) * (1 - p) : 0;
      img.style.transform = `translateX(${shift.toFixed(1)}px)`;
    };
    /** Hauteur déployée, mesurée : zone sûre et menu de l'ordinateur compris. */
    const measure = () => {
      if (!bar.current || !room.current) return;
      bar.current.style.setProperty('--p', '0');
      room.current.style.height = `${bar.current.offsetHeight}px`;
      update();
    };
    const schedule = () => {
      if (!frame) frame = requestAnimationFrame(update);
    };
    measure();
    const img = logo.current;
    img?.addEventListener('load', measure);
    window.addEventListener('scroll', schedule, { passive: true });
    window.addEventListener('resize', measure);
    return () => {
      cancelAnimationFrame(frame);
      img?.removeEventListener('load', measure);
      window.removeEventListener('scroll', schedule);
      window.removeEventListener('resize', measure);
    };
  }, [linked]); // le logo est recréé quand il devient un bouton
  return { bar, logo, room };
}

export function BrandBar({ className, linked = true, children }: { className: string; linked?: boolean; children: (logo: RefObject<HTMLImageElement | null>) => ReactNode }) {
  const { bar, logo, room } = useBrandBar(linked);
  return (
    <>
      <header className={`brand-bar ${className}`} ref={bar}>
        {children(logo)}
      </header>
      <div className={`${className}-spacer`} ref={room} aria-hidden="true" />
    </>
  );
}
