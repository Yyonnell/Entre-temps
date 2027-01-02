import type { Page } from '@playwright/test';

/** Texte agrandi de 30 %, comme le réglage d'un téléphone : chaque taille de police calculée grandit, les boîtes restent. */
export const enlarge = (page: Page) =>
  page.evaluate(() => {
    const all = [...document.querySelectorAll<HTMLElement>('body *')].filter((e) => !(e instanceof SVGElement));
    const sizes = all.map((e) => parseFloat(getComputedStyle(e).fontSize));
    all.forEach((e, i) => {
      const line = getComputedStyle(e).lineHeight;
      if (line.endsWith('px')) e.style.lineHeight = String(parseFloat(line) / sizes[i]!);
    });
    all.forEach((e, i) => e.style.setProperty('font-size', `${sizes[i]! * 1.3}px`, 'important'));
  });

/**
 * Défauts de mise en page visibles à l'écran : débordement horizontal, texte coupé, commandes qui se chevauchent, boutons d'une
 * même rangée de hauteurs différentes, photo coupée ou déformée. Rend une liste lisible, vide si tout va bien.
 */
export const defects = (page: Page): Promise<string[]> =>
  page.evaluate(() => {
    const out: string[] = [];
    const name = (e: Element) => `${e.tagName.toLowerCase()}.${[...e.classList].join('.')} « ${(e.getAttribute('aria-label') ?? e.textContent ?? '').trim().slice(0, 40)} »`;
    // Sur téléphone, innerWidth s'élargit avec ce qui dépasse : la largeur de mise en page fait foi.
    const width = document.documentElement.clientWidth;
    const over = document.documentElement.scrollWidth - width;
    if (over > 1) out.push(`débordement horizontal de ${over} px`);
    // Une fenêtre ouverte masque la page : seul ce qu'elle contient compte.
    const top = [...document.querySelectorAll('[aria-modal="true"], .evening')].filter((e) => e.getClientRects().length > 0).pop();
    const root = top ?? document.body;
    const shown = (e: Element) => {
      const r = e.getBoundingClientRect();
      return r.width > 2 && r.height > 2 && getComputedStyle(e).visibility !== 'hidden' && !e.closest('.sr-only, [aria-hidden="true"], [inert], details:not([open]) > :not(summary)') && Number(getComputedStyle(e).opacity) > 0;
    };
    /** Zone qui défile d'elle-même en largeur : ce qui dépasse y est attendu. */
    const slides = (e: Element) => {
      for (let p = e.parentElement; p && p !== document.body; p = p.parentElement) if (['auto', 'scroll'].includes(getComputedStyle(p).overflowX) && p.scrollWidth > p.clientWidth + 1) return true;
      return false;
    };
    /** Zone qui défile en hauteur : ce qui en sort est caché, pas superposé. */
    const scroller = (e: Element) => {
      for (let p = e.parentElement; p; p = p.parentElement) if (['auto', 'scroll'].includes(getComputedStyle(p).overflowY)) return p;
      return null;
    };
    const controls = [...root.querySelectorAll('button, a.btn, a.entry, select, input:not([type="hidden"]), [role="button"]')].filter(shown);
    for (const e of controls) {
      const r = e.getBoundingClientRect();
      if (!slides(e) && (r.right > width + 1 || r.left < -1)) out.push(`hors de l'écran : ${name(e)}`);
    }
    // Texte coupé : plus large ou plus haut que sa boîte, sans points de suspension ni défilement voulus.
    for (const e of root.querySelectorAll<HTMLElement>('button, a, h1, h2, h3, h4, p, strong, span, label, dt, dd, th, td, summary, legend, select')) {
      if (!shown(e) || !e.textContent?.trim()) continue;
      const s = getComputedStyle(e);
      if (s.overflowX !== 'visible' && s.textOverflow !== 'ellipsis' && !['auto', 'scroll'].includes(s.overflowX) && s.webkitLineClamp === 'none' && e.scrollWidth > e.clientWidth + 1 && e.clientWidth > 0 && e.tagName !== 'SELECT') out.push(`texte coupé en largeur : ${name(e)}`);
      if (['hidden', 'clip'].includes(s.overflowY) && s.webkitLineClamp === 'none' && e.scrollHeight > e.clientHeight + 3 && e.clientHeight > 0) out.push(`texte coupé en hauteur : ${name(e)}`);
      // Un bouton plus étroit que son texte : les mots en sortent.
      if (['BUTTON', 'A'].includes(e.tagName) && s.display !== 'inline') {
        const range = document.createRange();
        range.selectNodeContents(e);
        const [t, b] = [range.getBoundingClientRect(), e.getBoundingClientRect()];
        if (t.width > 0 && (t.left < b.left - 2 || t.right > b.right + 2 || t.top < b.top - 3 || t.bottom > b.bottom + 3) && s.overflow === 'visible' && !e.querySelector('.sr-only, img, svg')) out.push(`texte hors du bouton : ${name(e)}`);
      }
    }
    // Commandes qui se recouvrent dans le même flux.
    const flat = controls.filter((e) => !['INPUT'].includes(e.tagName) && !['fixed', 'sticky', 'absolute'].includes(getComputedStyle(e).position) && ![...root.querySelectorAll('*')].some((p) => p !== e && p.contains(e) && ['fixed', 'sticky', 'absolute'].includes(getComputedStyle(p).position) && p !== root));
    for (let i = 0; i < flat.length; i++)
      for (let j = i + 1; j < Math.min(flat.length, i + 12); j++) {
        const [a, b] = [flat[i]!, flat[j]!];
        if (a.contains(b) || b.contains(a) || scroller(a) !== scroller(b)) continue;
        const [x, y] = [a.getBoundingClientRect(), b.getBoundingClientRect()];
        if (Math.min(x.right, y.right) - Math.max(x.left, y.left) > 3 && Math.min(x.bottom, y.bottom) - Math.max(x.top, y.top) > 3) out.push(`chevauchement : ${name(a)} / ${name(b)}`);
      }
    // Boutons voisins d'une même rangée : même hauteur.
    for (const e of controls.filter((c) => c.classList.contains('btn'))) {
      const next = e.nextElementSibling;
      if (!next?.classList.contains('btn') || !shown(next)) continue;
      const [a, b] = [e.getBoundingClientRect(), next.getBoundingClientRect()];
      if (Math.min(a.bottom, b.bottom) - Math.max(a.top, b.top) > 8 && Math.abs(a.height - b.height) > 2) out.push(`hauteurs différentes : ${name(e)} ${Math.round(a.height)} / ${name(next)} ${Math.round(b.height)}`);
    }
    for (const i of root.querySelectorAll('img')) {
      if (!shown(i) || !i.complete || i.naturalWidth === 0) continue;
      const r = i.getBoundingClientRect();
      const fit = getComputedStyle(i).objectFit;
      if (fit === 'cover') out.push(`photo rognée : ${i.alt || i.className}`);
      if (fit === 'fill' && !i.currentSrc.includes('.svg') && Math.abs(r.width / r.height - i.naturalWidth / i.naturalHeight) > 0.03) out.push(`photo déformée : ${i.alt || i.className}`);
    }
    return [...new Set(out)];
  });

/** Dernière commande de la page, une fois tout en bas : aucune barre fixe ne la recouvre. */
export const coveredAtEnd = (page: Page): Promise<string | null> =>
  page.evaluate(async () => {
    if (document.querySelector('[aria-modal="true"], .evening')) return null;
    window.scrollTo(0, document.documentElement.scrollHeight);
    await new Promise((done) => setTimeout(done, 250));
    window.scrollTo(0, document.documentElement.scrollHeight);
    await new Promise((done) => setTimeout(done, 60));
    const inBar = (e: Element | null) => {
      for (let p = e; p && p !== document.body; p = p.parentElement) if (['fixed', 'sticky'].includes(getComputedStyle(p).position)) return true;
      return false;
    };
    const last = [...document.querySelectorAll('main button, main a, main input, main select')].filter((e) => e.checkVisibility() && !inBar(e) && !e.closest('.sr-only')).pop();
    if (!last) return null;
    const r = last.getBoundingClientRect();
    if (r.bottom > window.innerHeight || r.top < 0) return null;
    const hit = document.elementFromPoint(r.left + r.width / 2, r.bottom - 3);
    return hit && inBar(hit) && !hit.contains(last) ? (last.textContent ?? '').trim().slice(0, 40) || last.className : null;
  });
